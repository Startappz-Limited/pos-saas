<?php

namespace App\Http\Controllers;

use App\Actions\CalculateSaleTotals;
use App\Actions\GenerateSaleInvoicePdf;
use App\Actions\RecordCreditSale;
use App\Actions\Sale\CheckSalePrices;
use App\Actions\Sale\DeleteSale;
use App\Actions\Sale\VoidSale;
use App\Actions\SendSaleNotifications;
use App\Actions\SettleCreditSalePayment;
use App\Enums\AuditEvent;
use App\Http\Requests\StoreSaleRequest;
use App\Jobs\SyncOrderStatusJob;
use App\Models\AuditLog;
use App\Models\CashRegister;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryCompany;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ProductVariation;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SaleSource;
use App\Models\Shop;
use App\Models\User;
use App\Rules\UniqueForTenant;
use App\Services\InvoiceNumberService;
use App\Services\Stock\StockLedger;
use App\Support\DayFilter;
use App\Support\Pricing\PriceResolver;
use App\Support\Sales\VoidButton;
use App\Support\Stock\SaleLineUnit;
use App\Support\Sync\SyncIssues;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SaleController extends Controller
{
    use AuthorizesRequests;

    /**
     * Display a listing of sales.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $shops = $this->availableShops($user);
        $selectedShopId = $this->selectedShopId($request, $shops);

        $query = Sale::with(['customer', 'shop'])
            ->visibleTo($user)
            ->when($selectedShopId, fn ($query): mixed => $query->where('shop_id', $selectedShopId))
            ->latest('created_at');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhereIn('customer_id', function ($sub) use ($search) {
                        $sub->select('id')
                            ->from('customers')
                            ->where('name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }

        // Kept in step with the API index, which the mobile client uses to list
        // one customer's unpaid sales.
        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->integer('customer_id'));
        }

        $sales = $query->paginate(20);

        $statisticsQuery = DB::table('sales')->whereNull('sales.deleted_at')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed")
            ->selectRaw("COUNT(CASE WHEN status = 'pending' THEN 1 END) as pending")
            ->selectRaw("COUNT(CASE WHEN status = 'voided' THEN 1 END) as voided");

        $statistics = (array) $this->applyShopFilter($statisticsQuery, $user, $selectedShopId)->first();

        return view('sales.index', compact('sales', 'statistics', 'shops', 'selectedShopId'));
    }

    /**
     * Show the form for creating a new sale.
     */
    public function create(Request $request): View
    {
        $this->authorize('create', Sale::class);

        $shops = $this->availableShops($request->user());
        $shopId = $this->selectedShopId($request, $shops) ?? $this->defaultShopId($request->user(), $shops);
        $activeRegister = CashRegister::getActiveRegister($shopId);

        // Auto-open register if none exists for today
        if (! $activeRegister) {
            $activeRegister = CashRegister::openRegister(
                shopId: $shopId,
                openingBalance: 0,
                notes: 'Auto-opened on first sale'
            );
        }

        $customers = Customer::select('id', 'name', 'phone', 'customer_type')
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        // Per-shop stock for each card in one query (stage 1b).
        $products = Product::with(['variations' => fn ($query) => $query->withStockOnHand(), 'defaultVariation:id,product_id'])
            ->withStockOnHand()
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        $saleUnits = $this->saleUnitsFor($products);

        $saleSources = SaleSource::active()
            ->ordered()
            ->get();

        $deliveryCompanies = DeliveryCompany::active()
            ->orderBy('name')
            ->get();

        // Drives whether the till offers a manual tax box: once a shop is VAT
        // registered the server computes the tax and ignores anything typed here,
        // so leaving the field editable would just mislead the cashier.
        $vatRegistered = (bool) Shop::whereKey($shopId)->value('vat_registered');

        return view('sales.create', compact('customers', 'products', 'saleUnits', 'activeRegister', 'saleSources', 'deliveryCompanies', 'shops', 'shopId', 'vatRegistered'));
    }

    /**
     * The units each variation can be sold in (stage 11, review follow-up), keyed by variation id, for the
     * sale form's unit selector: the base unit first, then packs. A disabled or deleted unit isn't offered
     * (StoreSaleRequest refuses it too). One query for every product on the form.
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, list<array{uuid: string, name: string, factor: string, precision: int, is_base: bool, selling_price: ?string, wholesale_price: ?string}>>
     */
    private function saleUnitsFor(Collection $products): array
    {
        $variationIds = $products->flatMap(fn (Product $product) => [
            $product->defaultVariation?->id,
            ...$product->variations->pluck('id'),
        ])->filter()->unique()->values();

        if ($variationIds->isEmpty()) {
            return [];
        }

        return ProductUnit::query()
            ->whereIn('variation_id', $variationIds)
            ->where('can_sell', true)
            ->orderByDesc('is_base')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->groupBy('variation_id')
            ->map(fn ($units) => $units->map(fn (ProductUnit $unit): array => [
                'uuid' => $unit->uuid,
                'name' => $unit->name,
                'factor' => (string) $unit->factor,
                'precision' => (int) $unit->precision,
                'is_base' => (bool) $unit->is_base,
                'selling_price' => $unit->selling_price,
                'wholesale_price' => $unit->wholesale_price,
            ])->values()->all())
            ->all();
    }

    /**
     * Show the fullscreen POS interface.
     */
    public function pos(Request $request): View
    {
        $this->authorize('create', Sale::class);

        $shops = $this->availableShops($request->user());
        $shopId = $this->selectedShopId($request, $shops) ?? $this->defaultShopId($request->user(), $shops);
        $activeRegister = CashRegister::getActiveRegister($shopId);

        // Auto-open register if none exists for today
        if (! $activeRegister) {
            $activeRegister = CashRegister::openRegister(
                shopId: $shopId,
                openingBalance: 0,
                notes: 'Auto-opened on first sale'
            );
        }

        $customers = Customer::select('id', 'name', 'phone', 'customer_type')
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        $products = Product::with('variations')
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        $categories = Category::where('status', 'active')
            ->orderBy('order')
            ->orderBy('name')
            ->get();

        $saleSources = SaleSource::active()
            ->ordered()
            ->get();

        $deliveryCompanies = DeliveryCompany::active()
            ->orderBy('name')
            ->get();

        $vatRegistered = (bool) Shop::whereKey($shopId)->value('vat_registered');

        return view('sales.pos', compact('customers', 'products', 'categories', 'activeRegister', 'saleSources', 'deliveryCompanies', 'shops', 'shopId', 'vatRegistered'));
    }

    /**
     * Store a newly created sale in storage.
     */
    public function store(StoreSaleRequest $request): RedirectResponse|JsonResponse
    {
        $this->authorize('create', Sale::class);

        $validated = $request->validated();
        // sales.oversell (decided 5 November 2026, stage 11): a reason sent with no permission is
        // simply ignored, so a sale over stock is always refused unless the user actually holds it.
        $oversellReason = $request->user()->can('sales.oversell') ? ($validated['oversell_reason'] ?? null) : null;

        // Stage 11b: the prices and the discount against what the server expects, before anything is written. A line
        // below its expected price, or a discount above the seller's limit, needs someone allowed to approve it.
        $priceCheck = app(CheckSalePrices::class)->execute(
            Shop::query()->findOrFail($this->resolveActionShopId($request)),
            isset($validated['customer_id']) ? Customer::query()->find($validated['customer_id']) : null,
            $validated['items'],
            $validated,
            $request->user(),
            now(),
            online: true,
        );
        if ($priceCheck->refused()) {
            throw ValidationException::withMessages($priceCheck->messages($validated['items']));
        }

        DB::beginTransaction();
        try {
            $shopId = $this->resolveActionShopId($request);
            $activeRegister = CashRegister::getActiveRegister($shopId);

            // Auto-open register if none exists for today
            if (! $activeRegister) {
                $activeRegister = CashRegister::openRegister(
                    shopId: $shopId,
                    openingBalance: 0,
                    notes: 'Auto-opened on first sale'
                );
            }

            // Pre-fetch all products and variations needed for this sale
            $productIds = collect($validated['items'])->pluck('product_id')->unique()->all();
            $variationIds = collect($validated['items'])->pluck('variation_id')->filter()->unique()->all();

            $productsById = Product::whereIn('id', $productIds)->get()->keyBy('id');
            $variationsById = ! empty($variationIds)
                ? ProductVariation::whereIn('id', $variationIds)->get()->keyBy('id')
                : collect();

            // Totals, VAT and profit are derived server-side by a single shared
            // action so the web POS and the API can never disagree about them.
            $shop = Shop::find($shopId);

            $totals = app(CalculateSaleTotals::class)->handle(
                items: $validated['items'],
                productsById: $productsById,
                variationsById: $variationsById,
                shop: $shop,
                options: $validated,
            );

            $totalAmount = $totals->totalAmount;

            // Determine payment status based on payment method and COD
            $isCod = $validated['is_cod'] ?? false;
            $isCredit = $validated['payment_method'] === 'credit';

            if ($isCod) {
                // COD: Sale is pending until payment is collected
                $paidAmount = 0;
                $balanceDue = $totalAmount;
                $paymentStatus = 'unpaid';
                $status = 'pending';
                $completedAt = null;
            } elseif ($isCredit) {
                // Credit: Full amount is due
                $paidAmount = 0;
                $balanceDue = $totalAmount;
                $paymentStatus = 'unpaid';
                $status = 'completed';
                $completedAt = now();
            } else {
                // Immediate payment (cash, card, etc.)
                $paidAmount = $totalAmount;
                $balanceDue = 0;
                $paymentStatus = 'paid';
                $status = 'completed';
                $completedAt = now();
            }

            // Create sale
            $sale = Sale::create([
                'uuid' => (string) Str::uuid(),
                'shop_id' => $shopId,
                'register_id' => $activeRegister->id,
                'customer_id' => $validated['customer_id'] ?? null,
                'source_id' => $validated['source_id'],
                'delivery_location' => $validated['delivery_location'],
                'walk_in_customer_name' => $validated['walk_in_customer_name'] ?? null,
                'walk_in_customer_email' => $validated['walk_in_customer_email'] ?? null,
                'walk_in_customer_phone' => $validated['walk_in_customer_phone'] ?? null,
                // Snapshotted so a reissued invoice keeps the PIN that was on the original.
                'customer_tax_pin' => $validated['customer_tax_pin']
                    ?? ($validated['customer_id'] ?? null ? Customer::find($validated['customer_id'])?->tax_pin : null),
                'delivery_company_id' => $validated['delivery_company_id'] ?? null,
                // The shop's web series (stage 10, step 5d): never a till's register series.
                'invoice_number' => app(InvoiceNumberService::class)->nextWeb($shop ?? $shopId),
                'sale_type' => 'regular',
                'subtotal' => $totals->subtotal,
                'discount_amount' => $totals->discountAmount,
                'tax_amount' => $totals->taxAmount,
                'tax_inclusive' => $totals->taxInclusive,
                'taxable_amount' => $totals->taxableAmount,
                'tax_breakdown' => $totals->breakdown ?: null,
                'delivery_fee' => $totals->deliveryFee,
                'packaging_fee' => $totals->packagingFee,
                'other_expenses' => $totals->otherExpenses,
                'expense_notes' => $validated['expense_notes'] ?? null,
                'total_amount' => $totals->totalAmount,
                'total_cost' => $totals->totalCost,
                'total_profit' => $totals->totalProfit,
                'paid_amount' => $paidAmount,
                'balance_due' => $balanceDue,
                'payment_status' => $paymentStatus,
                'payment_method' => $validated['payment_method'],
                'is_cod' => $isCod,
                'status' => $status,
                'notes' => $validated['notes'] ?? null,
                'completed_at' => $completedAt,
                'created_by' => auth()->id(),
                // Who approved a discount above the seller's limit, and when (stage 11b, step 4).
                'discount_approved_by' => $priceCheck->discountApproverId(),
                'override_approved_at' => $priceCheck->discountApproverId() === null ? null : $priceCheck->discountApprovedAt(),
            ]);

            // Create sale items
            foreach ($validated['items'] as $index => $item) {
                $product = $productsById[$item['product_id']];
                $variation = isset($item['variation_id']) ? $variationsById[$item['variation_id']] ?? null : null;
                $variation ??= $product->defaultVariation()->firstOrFail();
                $line = $totals->line($index);
                // The unit sold and its base quantity (stage 11, step 3).
                $lineUnit = SaleLineUnit::resolve($variation, $item);

                $saleItem = SaleItem::create([
                    'uuid' => (string) Str::uuid(),
                    'sale_id' => $sale->id,
                    'product_id' => $item['product_id'],
                    'shop_id' => $shopId,
                    'variation_id' => $item['variation_id'] ?? null,
                    'unit_id' => $lineUnit['unit']?->id,
                    'quantity' => $lineUnit['quantity'],
                    'base_quantity' => $lineUnit['base_quantity'],
                    'unit_price' => $item['price'],
                    // The expected price, and who allowed a lower one (stage 11b, step 3); NULL when none was short.
                    ...$priceCheck->lineFields($index),
                    'line_total' => $line['line_total'],
                    'tax_class' => $line['tax_class'],
                    'tax_rate' => $line['tax_rate'],
                    'tax_amount' => $line['tax_amount'],
                    'taxable_amount' => $line['taxable_amount'],
                    'unit_cost' => $line['unit_cost'],
                    'total_cost' => $line['total_cost'],
                    'profit' => $line['profit'],
                    'profit_margin' => $line['profit_margin'],
                    'status' => 'completed',
                ]);

                // Take the stock from the line's shop, costed oldest layers first. Refuses below the
                // shop's stock (sales.oversell above) unless $oversellReason overrides it.
                app(StockLedger::class)->sellItem($saleItem, $variation, [
                    'enforce_stock' => true,
                    'oversell_reason' => $oversellReason,
                ]);
            }
            // FIFO cost and profit onto the sale held in memory (a reload would
            // turn the response's money fields into strings on MySQL).
            $sale->forceFill(app(StockLedger::class)->recostSale($sale->id))->syncOriginal();

            // Post the debt to the customer's credit account. Inside the sale's
            // own transaction so the sale and the debt it creates can never
            // disagree, and before commit so a ledger failure rolls the sale back.
            $recordCreditSale = app(RecordCreditSale::class);
            $overLimit = $isCredit && $recordCreditSale->exceedsLimit($sale);
            $recordCreditSale->handle($sale);

            DB::commit();

            // Sold below zero: on the till sync review (stage 10, step 1a), with who pushed it
            // through and why when sales.oversell was used (stage 11 step 4 follow-up).
            app(SyncIssues::class)->recordNegativeStock($sale, override: $oversellReason !== null
                ? ['by' => $request->user()->name, 'reason' => $oversellReason] : null);
            // Short only because sellable stock was expired (stage 11, step 5).
            app(SyncIssues::class)->recordExpiredStock($sale);

            // Send WhatsApp notifications to customer
            $this->sendSaleNotifications($sale);

            $message = $overLimit
                ? 'Sale created successfully. Warning: this customer is now over their credit limit.'
                : 'Sale created successfully.';

            // Return JSON for AJAX requests (POS page)
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'data' => [
                        'uuid' => $sale->uuid,
                        'invoice_number' => $sale->invoice_number,
                        'total_amount' => $sale->total_amount,
                        'over_credit_limit' => $overLimit,
                        'receipt_url' => route('sales.receipt', $sale),
                        'show_url' => route('sales.show', $sale),
                    ],
                ]);
            }

            return redirect()
                ->route('sales.show', $sale)
                ->with($overLimit ? 'warning' : 'success', $message);
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->failed($e, __('Failed to create sale:'));
        }
    }

    /**
     * The expected price of each line of the cart, from PriceResolver (stage 11b, step 1): the till sends what is in the cart
     * and takes the server's prices back, so quantity breaks and the shop's own prices are what it charges. Lines are
     * answered in the order sent, as `lines`, each with its `unit_price` (null when the unit has no price) and `source`.
     */
    public function quote(Request $request): JsonResponse
    {
        $this->authorize('create', Sale::class);

        $validated = $request->validate([
            'customer_id' => ['nullable', 'exists:customers,id'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.variation_id' => ['nullable', 'exists:product_variations,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:10000'],
            'items.*.unit_id' => ['nullable', 'string'],
        ]);

        $shop = Shop::query()->findOrFail($this->resolveActionShopId($request));
        $customer = isset($validated['customer_id']) ? Customer::query()->find($validated['customer_id']) : null;

        $lines = [];
        foreach ($validated['items'] as $item) {
            $product = Product::query()->findOrFail($item['product_id']);
            $variation = isset($item['variation_id'])
                ? ProductVariation::query()->withoutGlobalScope(ProductVariation::HIDE_DEFAULT)->findOrFail($item['variation_id'])
                : $product->defaultVariation()->firstOrFail();
            $resolved = SaleLineUnit::resolve($variation, $item);

            $lines[] = [
                'product_id' => (int) $product->id,
                'variation_id' => (int) $variation->id,
                'unit' => $resolved['unit'] ?? $variation->baseUnit,
                'base_quantity' => $resolved['base_quantity'],
            ];
        }

        $quotes = app(PriceResolver::class)->quote($shop, $customer, $lines, now());

        return response()->json([
            'lines' => array_map(fn (array $quote): array => ['unit_price' => $quote['unit_price'], 'source' => $quote['source']], $quotes),
        ]);
    }

    /**
     * Display the specified sale.
     */
    public function show(Request $request, Sale $sale): View
    {
        // A deleted sale is kept (stage 10, step 5): it opens only for someone holding sales.view-all.
        abort_if($sale->trashed() && ! $request->user()->can('sales.view-all'), 404);
        $this->authorize('view', $sale);

        $sale->load(['customer', 'shop', 'items.product', 'items.variation', 'createdBy', 'source', 'deliveryCompany', 'payments.receiver', 'voider']);

        return view('sales.show', [
            'sale' => $sale,
            'deletion' => $sale->trashed() ? $this->deletion($sale) : null,
            // The Void button and its explanation (stage 10, step 5a).
            'voiding' => $sale->trashed() || $sale->status === 'voided' ? null : app(VoidButton::class)->for($sale, $request->user()),
        ]);
    }

    /**
     * Who deleted the sale, from the audit trail; unknown when it can't be read.
     *
     * @return array{by: ?string, at: ?Carbon}
     */
    private function deletion(Sale $sale): array
    {
        try {
            $row = AuditLog::query()->where('auditable_type', Sale::class)->where('auditable_id', $sale->id)
                ->where('event', AuditEvent::DELETED)->latest('id')->first();
        } catch (\Throwable) {
            $row = null;
        }

        return ['by' => $row?->user_name, 'at' => $sale->deleted_at];
    }

    /**
     * Display the receipt for printing.
     */
    public function receipt(Sale $sale): View
    {
        $this->authorize('view', $sale);

        $sale->load(['customer', 'shop', 'items.product', 'items.variation', 'items.unit', 'createdBy', 'source']);

        return view('sales.receipt', compact('sale'));
    }

    /**
     * Download the sale invoice as a PDF (public signed URL).
     *
     * Reached by customers from the link attached to their WhatsApp invoice, so
     * it is deliberately unauthenticated — the signature is the access control.
     */
    public function invoicePdf(Sale $sale, GenerateSaleInvoicePdf $invoicePdf): HttpResponse
    {
        return response($invoicePdf->execute($sale), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$invoicePdf->filename($sale).'"',
        ]);
    }

    /**
     * Show the form for editing the specified sale.
     */
    public function edit(Sale $sale): View
    {
        $this->authorize('update', $sale);

        $sale->load('items.product');
        $customers = Customer::select('id', 'name', 'phone', 'customer_type')
            ->where('status', 'active')
            ->orderBy('name')
            ->get();
        $products = Product::select('id', 'name', 'sku', 'selling_price', 'cost_price', 'status')
            ->withStockOnHand()
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        return view('sales.edit', compact('sale', 'customers', 'products'));
    }

    /**
     * Update the specified sale in storage.
     */
    public function update(Request $request, Sale $sale): RedirectResponse
    {
        $this->authorize('update', $sale);

        $validated = $request->validate([
            'customer_id' => 'nullable|exists:customers,id',
            'notes' => 'nullable|string|max:1000',
        ]);

        $sale->update($validated);

        return redirect()
            ->route('sales.show', $sale)
            ->with('success', 'Sale updated successfully.');
    }

    /**
     * Remove the specified sale from storage.
     */
    /**
     * Deletes a draft or pending sale with no payments (stage 10, step 5);
     * anything else is refused with the reason (BusinessRuleException).
     */
    public function destroy(Request $request, Sale $sale): RedirectResponse
    {
        $this->authorize('delete', $sale);

        $units = app(DeleteSale::class)->execute($sale, $request->user());

        return redirect()
            ->route('sales.index')
            ->with('success', trans_choice('{0} Sale deleted.|{1} Sale deleted. 1 item is back in stock.|[2,*] Sale deleted. :count items are back in stock.', $units, ['count' => $units]));
    }

    /**
     * Display pending sales.
     */
    public function pending(): View
    {
        $user = auth()->user();

        $sales = Sale::with(['customer', 'shop'])
            ->visibleTo($user)
            ->where('status', 'pending')
            ->latest('created_at')
            ->paginate(20);

        return view('sales.pending', compact('sales'));
    }

    /**
     * Display completed sales.
     */
    public function completed(): View
    {
        $user = auth()->user();

        $sales = Sale::with(['customer', 'shop'])
            ->visibleTo($user)
            ->where('status', 'completed')
            ->latest('completed_at')
            ->paginate(20);

        return view('sales.completed', compact('sales'));
    }

    /**
     * Complete a sale.
     */
    public function complete(Sale $sale): RedirectResponse
    {
        $this->authorize('complete', $sale);

        $sale->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        // Send WhatsApp notification to customer
        $this->sendSaleNotifications($sale);

        // Sync ecommerce order to completed on the platform
        $ecommerceOrder = $sale->ecommerceOrder;
        if ($ecommerceOrder && $ecommerceOrder->status->canChangeStatus()) {
            try {
                SyncOrderStatusJob::dispatchSync($ecommerceOrder, 'completed', 'Sale completed');
                $ecommerceOrder->update(['status' => 'completed']);
            } catch (\Exception $e) {
                return redirect()
                    ->back()
                    ->with('warning', 'Sale completed but failed to sync order to website: '.$e->getMessage());
            }
        }

        return redirect()
            ->back()
            ->with('success', 'Sale completed successfully.');
    }

    /**
     * Void a sale.
     */
    /**
     * Voids the sale (stage 10, step 2): 403 without `sales.void`; past the void
     * window, the time-limit message (422 to a JSON request, back to the form
     * otherwise).
     */
    public function void(Request $request, Sale $sale): RedirectResponse|JsonResponse
    {
        $decision = Gate::inspect('void', $sale);
        if ($decision->denied() && $decision->status() === 422) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $decision->message(), 'code' => $decision->code()], 422)
                : back()->with('error', $decision->message());
        }
        $decision->authorize();

        $validated = $request->validate([
            'void_reason' => 'required|string|max:255',
        ]);

        $result = app(VoidSale::class)->execute($sale, $validated['void_reason'], $request->user());
        $message = VoidSale::summary($result);

        return $request->expectsJson()
            ? response()->json(['success' => true, 'message' => $message, 'data' => $sale->fresh(), 'money' => VoidSale::money($result)])
            : redirect()->back()->with('success', $message);
    }

    /**
     * Display daily sales report.
     */
    public function dailyReport(): View
    {
        $user = auth()->user();
        $today = now()->startOfDay();

        $salesQuery = Sale::with(['customer', 'shop'])
            ->visibleTo($user)
            ->where('status', 'completed')
            ->tap(fn ($query) => DayFilter::within($query, 'completed_at', $today))
            ->latest('completed_at');

        $statisticsQuery = DB::table('sales')->whereNull('sales.deleted_at')
            ->where('status', 'completed')
            ->tap(fn ($query) => DayFilter::within($query, 'completed_at', $today))
            ->selectRaw('COALESCE(SUM(total_amount), 0) as total_sales')
            ->selectRaw('COALESCE(SUM(total_cost), 0) as total_cost')
            ->selectRaw('COALESCE(SUM(total_profit), 0) as total_profit')
            ->selectRaw('COUNT(*) as total_transactions');

        $statistics = (array) $this->applyShopFilter($statisticsQuery, $user)->first();

        $sales = $salesQuery->get();

        return view('sales.daily-report', compact('sales', 'statistics'));
    }

    /**
     * Display profit report.
     */
    public function profitReport(Request $request): View
    {
        $user = $request->user();
        $startDate = $request->input('start_date', now()->startOfMonth());
        $endDate = $request->input('end_date', now()->endOfMonth());

        $this->authorize('viewAny', Sale::class);

        $salesQuery = Sale::with(['customer', 'shop'])
            ->visibleTo($user)
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$startDate, $endDate])
            // Lines whose cost isn't fully known (stage 10, step 6).
            ->withExists(['items as cost_incomplete' => fn ($query) => $query->where('cost_known', false)])
            ->latest('completed_at');

        $statisticsQuery = DB::table('sales')->whereNull('sales.deleted_at')
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$startDate, $endDate])
            ->selectRaw('COALESCE(SUM(total_amount), 0) as total_sales')
            ->selectRaw('COALESCE(SUM(total_cost), 0) as total_cost')
            ->selectRaw('COALESCE(SUM(total_profit), 0) as total_profit')
            ->selectRaw('CASE WHEN SUM(total_amount) > 0 THEN (SUM(total_profit) / SUM(total_amount)) * 100 ELSE 0 END as profit_margin');

        $statistics = (array) $this->applyShopFilter($statisticsQuery, $user)->first();

        $sales = $salesQuery->get();

        return view('sales.profit-report', compact('sales', 'statistics', 'startDate', 'endDate'));
    }

    /**
     * Store a new sale source via AJAX.
     */
    public function storeSaleSource(Request $request)
    {
        abort_unless($request->user()->can('sales.create'), 403, __('This action is unauthorized.'));

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', new UniqueForTenant(SaleSource::class, 'name')],
            'description' => 'nullable|string|max:500',
        ]);

        $saleSource = SaleSource::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'is_active' => true,
            'sort_order' => SaleSource::max('sort_order') + 1,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Sale source created successfully.',
            'data' => [
                'id' => $saleSource->id,
                'name' => $saleSource->name,
            ],
        ]);
    }

    /**
     * Store a new delivery company via AJAX.
     */
    public function storeDeliveryCompany(Request $request)
    {
        abort_unless($request->user()->can('sales.create'), 403, __('This action is unauthorized.'));

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'contact_person' => 'nullable|string|max:255',
        ]);

        $deliveryCompany = DeliveryCompany::create([
            'name' => $validated['name'],
            'phone' => $validated['phone'],
            'contact_person' => $validated['contact_person'] ?? null,
            'is_active' => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Delivery company created successfully.',
            'data' => [
                'id' => $deliveryCompany->id,
                'name' => $deliveryCompany->name,
                'phone' => $deliveryCompany->phone,
            ],
        ]);
    }

    /**
     * Collect payment for a COD sale.
     */
    public function collectPayment(Request $request, Sale $sale)
    {
        $this->authorize('collectPayment', $sale);

        // Validate that sale can accept payments
        if ($sale->payment_status === 'paid') {
            return response()->json([
                'success' => false,
                'message' => 'This sale is already fully paid.',
            ], 422);
        }

        $validated = $request->validate([
            'payments' => 'required|array|min:1',
            'payments.*.amount' => 'required|numeric|min:0.01',
            'payments.*.payment_method' => 'required|in:cash,card,bank_transfer,mobile_money,cheque',
            'payments.*.reference' => 'nullable|string|max:255',
            'payments.*.notes' => 'nullable|string|max:500',
        ]);

        DB::beginTransaction();
        try {
            $totalPayment = 0;
            $settleCreditPayment = app(SettleCreditSalePayment::class);

            foreach ($validated['payments'] as $paymentData) {
                $payment = SalePayment::create([
                    'uuid' => (string) Str::uuid(),
                    'sale_id' => $sale->id,
                    'payment_number' => 'PAY-'.strtoupper(Str::random(8)),
                    'amount' => $paymentData['amount'],
                    'payment_method' => $paymentData['payment_method'],
                    'reference' => $paymentData['reference'] ?? null,
                    'notes' => $paymentData['notes'] ?? null,
                    'paid_at' => now(),
                    'received_by' => auth()->id(),
                ]);

                // Settle the matching debt on the credit account. No-op unless
                // this sale was sold on credit.
                $settleCreditPayment->handle($sale, $payment);

                $totalPayment += $paymentData['amount'];
            }

            // Update sale payment tracking
            $newPaidAmount = $sale->paid_amount + $totalPayment;
            $newBalanceDue = $sale->total_amount - $newPaidAmount;

            // Determine new payment status
            if ($newBalanceDue <= 0) {
                $paymentStatus = 'paid';
                $newBalanceDue = 0;
            } elseif ($newPaidAmount > 0) {
                $paymentStatus = 'partial';
            } else {
                $paymentStatus = 'unpaid';
            }

            // Update sale
            $sale->update([
                'paid_amount' => $newPaidAmount,
                'balance_due' => $newBalanceDue,
                'payment_status' => $paymentStatus,
                'status' => $paymentStatus === 'paid' ? 'completed' : $sale->status,
                'completed_at' => $paymentStatus === 'paid' && ! $sale->completed_at ? now() : $sale->completed_at,
            ]);

            DB::commit();

            // Send WhatsApp payment notification to customer, plus a PAID invoice
            // once the balance is cleared.
            app(SendSaleNotifications::class)->paymentReceived($sale->fresh(), (float) $totalPayment);

            // If fully paid, sync ecommerce order to completed on the platform
            if ($paymentStatus === 'paid') {
                $ecommerceOrder = $sale->ecommerceOrder;
                if ($ecommerceOrder && $ecommerceOrder->status->canChangeStatus()) {
                    try {
                        SyncOrderStatusJob::dispatchSync($ecommerceOrder, 'completed', 'Payment collected in full');
                        $ecommerceOrder->update(['status' => 'completed']);
                    } catch (\Exception $e) {
                        Log::warning('Failed to sync ecommerce order to completed after payment', [
                            'sale_id' => $sale->id,
                            'order_id' => $ecommerceOrder->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Payment collected successfully.',
                'data' => [
                    'paid_amount' => $newPaidAmount,
                    'balance_due' => $newBalanceDue,
                    'payment_status' => $paymentStatus,
                    'sale_status' => $sale->fresh()->status,
                ],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->failed($e, __('Failed to collect payment:'));
        }
    }

    /**
     * Get payment history for a sale.
     */
    public function getPayments(Sale $sale)
    {
        $this->authorize('view', $sale);

        $payments = $sale->payments()
            ->with('receiver:id,name')
            ->orderBy('paid_at', 'desc')
            ->get()
            ->map(fn ($payment) => [
                'id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'amount' => $payment->amount,
                'payment_method' => $payment->payment_method,
                'payment_method_label' => $payment->payment_method_label,
                'reference' => $payment->reference,
                'notes' => $payment->notes,
                'paid_at' => $payment->paid_at->format('M d, Y h:i A'),
                'received_by' => $payment->receiver?->name ?? 'N/A',
            ]);

        return response()->json([
            'success' => true,
            'data' => [
                'payments' => $payments,
                'total_paid' => $sale->paid_amount,
                'balance_due' => $sale->balance_due,
                'payment_status' => $sale->payment_status,
            ],
        ]);
    }

    /**
     * @return Collection<int, Shop>
     */
    private function availableShops(User $user): EloquentCollection
    {
        return Shop::query()
            ->visibleTo($user)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function selectedShopId(Request $request, EloquentCollection $shops): ?int
    {
        $shopId = $request->integer('shop_id') ?: null;

        if ($shopId !== null && ! $shops->contains('id', $shopId)) {
            abort(403);
        }

        return $shopId;
    }

    private function defaultShopId(User $user, EloquentCollection $shops): int
    {
        $shopId = $user->shop_id ?? $shops->first()?->id;

        abort_if($shopId === null, 422, 'No shop is available for this action.');

        return (int) $shopId;
    }

    private function resolveActionShopId(Request $request): int
    {
        $shops = $this->availableShops($request->user());

        return $this->selectedShopId($request, $shops) ?? $this->defaultShopId($request->user(), $shops);
    }

    private function applyShopFilter(QueryBuilder $query, User $user, ?int $shopId = null): QueryBuilder
    {
        // DB::table() reaches no model scope: limit it to the viewer's shops in
        // the current business (stage 1c); no assigned shop means none.
        app(TenantContext::class)->restrictToShops($query, 'shop_id');

        if ($shopId !== null) {
            return $query->where('shop_id', $shopId);
        }

        return $query;
    }

    /**
     * Send WhatsApp notifications for a completed sale.
     *
     * Delegates to the shared action so the API (Flutter client) behaves identically.
     */
    private function sendSaleNotifications(Sale $sale): void
    {
        app(SendSaleNotifications::class)->execute($sale);
    }
}
