<?php

namespace App\Http\Controllers\Api;

use App\Actions\Sale\DeleteSale;
use App\Actions\Sale\RecordSale;
use App\Actions\Sale\RecordSalePayment;
use App\Actions\Sale\SaleContext;
use App\Actions\Sale\VoidSale;
use App\Actions\SendSaleNotifications;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSaleRequest;
use App\Jobs\SyncOrderStatusJob;
use App\Models\Sale;
use App\Models\Shop;
use App\Support\DayFilter;
use App\Support\PageSize;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SaleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $shopId = $request->integer('shop_id') ?: null;

        if ($shopId !== null && ! $user->canAccessShop($shopId)) {
            abort(403, __('This action is unauthorized.'));
        }

        $query = Sale::with(['customer', 'source', 'createdBy'])
            ->visibleTo($user)
            ->when($shopId, fn ($query): mixed => $query->where('shop_id', $shopId))
            ->latest('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }

        // The mobile client sends customer_id from the customer detail screen to
        // list that customer's unpaid sales. It was previously ignored, so every
        // customer was shown the whole shop's unpaid sales as if they owed them.
        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->integer('customer_id'));
        }

        if ($request->filled('date')) {
            DayFilter::within($query, 'created_at', $request->date);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('walk_in_customer_name', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $sales = $query->paginate(PageSize::from($request, 20));

        return response()->json([
            'success' => true,
            'data' => $sales,
        ]);
    }

    public function store(StoreSaleRequest $request): JsonResponse
    {
        $this->authorize('create', Sale::class);

        $validated = $request->validated();
        // Refuses a user with no shop, or one they can't act in, before anything is made. The sale
        // and every line take this shop's stock, never a product's first shop (stage 10, step 1a).
        $shopId = $this->resolveShopId($request);

        // sales.oversell (decided 5 November 2026, stage 11): a reason sent with no permission is
        // simply ignored, so a sale over stock is always refused unless the user actually holds it.
        $oversellReason = $request->user()->can('sales.oversell') ? ($validated['oversell_reason'] ?? null) : null;

        try {
            // Resolved here, not injected: the live-like dataset seeder calls store() directly.
            $recorded = app(RecordSale::class)->execute($validated, new SaleContext(shopId: $shopId, oversellReason: $oversellReason));
        } catch (\Exception $e) {
            return $this->failed($e, __('Failed to create sale:'));
        }

        $sale = $recorded->sale->load(['customer', 'items.product', 'items.variation', 'items.unit', 'source', 'createdBy']);

        return response()->json([
            'success' => true,
            'message' => $recorded->overCreditLimit
                ? 'Sale created successfully. Warning: this customer is now over their credit limit.'
                : 'Sale created successfully.',
            'over_credit_limit' => $recorded->overCreditLimit,
            'data' => $sale,
        ], 201);
    }

    public function show(Sale $sale): JsonResponse
    {
        abort_unless(auth()->user()->canAccessShop($sale->shop_id), 403, __('This action is unauthorized.'));

        $sale->load(['customer', 'shop', 'items.product', 'items.variation', 'items.unit', 'createdBy', 'source', 'deliveryCompany', 'payments.receiver']);

        return response()->json([
            'success' => true,
            'data' => $sale,
        ]);
    }

    public function update(Request $request, Sale $sale): JsonResponse
    {
        $this->authorize('update', $sale);

        abort_unless($request->user()->canAccessShop($sale->shop_id), 403, __('This action is unauthorized.'));

        $validated = $request->validate([
            'customer_id' => ['nullable', 'exists:customers,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $sale->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Sale updated successfully.',
            'data' => $sale,
        ]);
    }

    public function destroy(Sale $sale): JsonResponse
    {
        $this->authorize('delete', $sale);

        abort_unless(auth()->user()->canAccessShop($sale->shop_id), 403, __('This action is unauthorized.'));

        // Only a draft or pending sale with no payments (stage 10, step 5); 422 with `code` otherwise.
        app(DeleteSale::class)->execute($sale, auth()->user());

        return response()->json([
            'success' => true,
            'message' => 'Sale deleted successfully.',
        ]);
    }

    public function complete(Sale $sale): JsonResponse
    {
        $this->authorize('complete', $sale);

        abort_unless(auth()->user()->canAccessShop($sale->shop_id), 403, __('This action is unauthorized.'));

        $sale->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        if ($sale->register_id) {
            $sale->register?->updateSalesTotals();
        }

        app(SendSaleNotifications::class)->execute($sale);

        $ecommerceOrder = $sale->ecommerceOrder;
        if ($ecommerceOrder && $ecommerceOrder->status->canChangeStatus()) {
            try {
                SyncOrderStatusJob::dispatchSync($ecommerceOrder, 'completed', 'Sale completed');
                $ecommerceOrder->update(['status' => 'completed']);
            } catch (\Exception $e) {
                return response()->json([
                    'success' => true,
                    'message' => 'Sale completed but failed to sync order to website: '.$e->getMessage(),
                    'data' => $sale,
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Sale completed successfully.',
            'data' => $sale,
        ]);
    }

    /**
     * Voids the sale (stage 10, step 2): 403 without `sales.void`, 422 with the
     * time-limit message past the void window.
     */
    public function void(Request $request, Sale $sale): JsonResponse
    {
        $decision = Gate::inspect('void', $sale);
        if ($decision->denied() && $decision->status() === 422) {
            return response()->json(['success' => false, 'message' => $decision->message(), 'code' => $decision->code()], 422);
        }
        $decision->authorize();

        abort_unless($request->user()->canAccessShop($sale->shop_id), 403, __('This action is unauthorized.'));

        $validated = $request->validate([
            'void_reason' => ['required', 'string', 'max:255'],
        ]);

        $result = app(VoidSale::class)->execute($sale, $validated['void_reason'], $request->user());

        return response()->json([
            'success' => true,
            'message' => VoidSale::summary($result),
            'data' => $sale,
            // What happened to the money (stage 10, step 4): paid out of the voider's session, or owed.
            'money' => VoidSale::money($result),
        ]);
    }

    public function collectPayment(Request $request, Sale $sale): JsonResponse
    {
        $this->authorize('collectPayment', $sale);

        abort_unless($request->user()->canAccessShop($sale->shop_id), 403, __('This action is unauthorized.'));

        if ($sale->payment_status === 'paid') {
            return response()->json([
                'success' => false,
                'message' => 'This sale is already fully paid.',
            ], 422);
        }

        $validated = $request->validate([
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01'],
            'payments.*.payment_method' => ['required', 'in:cash,card,bank_transfer,mobile_money,cheque'],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
            'payments.*.notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            // Resolved here, as store() does: the till's sync push uses the same action.
            $sale = app(RecordSalePayment::class)->execute($sale, $validated['payments']);

            $sale->load('payments.receiver');

            return response()->json([
                'success' => true,
                'message' => 'Payment collected successfully.',
                'data' => $sale,
            ]);
        } catch (\Exception $e) {
            return $this->failed($e, __('Failed to collect payment:'));
        }
    }

    public function payments(Sale $sale): JsonResponse
    {
        abort_unless(auth()->user()->canAccessShop($sale->shop_id), 403, __('This action is unauthorized.'));

        $payments = $sale->payments()->with('receiver')->latest('paid_at')->get();

        return response()->json([
            'success' => true,
            'data' => $payments,
        ]);
    }

    private function resolveShopId(Request $request): int
    {
        $user = $request->user();
        $shopId = $request->integer('shop_id') ?: ($user->shop_id ?? Shop::query()->visibleTo($user)->value('id'));

        abort_if($shopId === null, 422, 'No shop is available for this action.');
        abort_unless($user->canAccessShop((int) $shopId), 403, __('This action is unauthorized.'));

        return (int) $shopId;
    }
}
