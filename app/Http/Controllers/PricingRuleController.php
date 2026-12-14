<?php

namespace App\Http\Controllers;

use App\Enums\PricingType;
use App\Http\Requests\StorePricingRuleRequest;
use App\Http\Requests\UpdatePricingRuleRequest;
use App\Models\Customer;
use App\Models\PricingRule;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ProductVariation;
use App\Models\Shop;
use App\Services\PricingService;
use App\Support\PageSize;
use App\Support\Pricing\RulePreview;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class PricingRuleController extends Controller
{
    use AuthorizesRequests;

    public function __construct(protected PricingService $pricingService) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', PricingRule::class);

        $pricingRules = $this->pricingService->getAllPricingRules(
            perPage: PageSize::from($request, 15),
            search: $request->get('search'),
            type: $request->get('type') ? PricingType::from($request->get('type')) : null,
            productId: $request->get('product_id'),
            isActive: $request->has('is_active') ? (bool) $request->get('is_active') : null
        );

        $statistics = $this->pricingService->getStatistics();

        return view('pricing-rules.index', compact('pricingRules', 'statistics'));
    }

    public function create(Request $request): View
    {
        $this->authorize('create', PricingRule::class);

        $pricingRule = new PricingRule(['is_active' => true, 'priority' => 0, 'product_id' => $request->integer('product_id') ?: null]);

        return view('pricing-rules.create', ['pricingRule' => $pricingRule, ...$this->formChoices()]);
    }

    public function store(StorePricingRuleRequest $request): RedirectResponse
    {
        $this->authorize('create', PricingRule::class);

        $pricingRule = $this->pricingService->createPricingRule($request->validated());

        return redirect()->route('pricing-rules.show', $pricingRule)
            ->with('success', 'Pricing rule created successfully.');
    }

    public function show(Request $request, PricingRule $pricingRule): View
    {
        $this->authorize('view', $pricingRule);

        $pricingRule->load(['product', 'customer', 'variation', 'unit', 'creator', 'updater']);

        // The preview prices at one of the viewer's shops (stage 11b): the shop picked, else the first they can see.
        $shops = Shop::query()->visibleTo($request->user())->orderBy('name')->get();
        $shop = $shops->firstWhere('id', $request->integer('shop')) ?? $shops->first();
        $preview = $shop === null || $pricingRule->product === null ? [] : app(RulePreview::class)->rows($pricingRule, $shop);

        return view('pricing-rules.show', compact('pricingRule', 'shops', 'shop', 'preview'));
    }

    public function edit(PricingRule $pricingRule): View
    {
        $this->authorize('update', $pricingRule);

        $pricingRule->load(['product']);

        return view('pricing-rules.edit', ['pricingRule' => $pricingRule, ...$this->formChoices($pricingRule)]);
    }

    /**
     * What the rule form offers: the types, the active products (and the rule's own, if no longer active) with each one's
     * variations and units, so the form narrows a rule to a variation or a unit of its product (stage 11b), and the
     * customers a customer-specific rule may name.
     *
     * @return array{pricingTypes: list<PricingType>, products: Collection<int, Product>, catalogue: array<int, array{variations: list<array{id: int, name: string}>, units: list<array{id: int, variation_id: int, name: string, factor: string}>}>, customers: Collection<int, Customer>}
     */
    private function formChoices(?PricingRule $pricingRule = null): array
    {
        $products = Product::query()
            ->where(fn ($query) => $query->active()->when($pricingRule?->product_id, fn ($query, $id) => $query->orWhere('products.id', $id)))
            ->with(['sellableVariations' => fn ($variations) => $variations->orderBy('id'), 'sellableVariations.units' => fn ($units) => $units->orderByDesc('is_base')->orderBy('sort_order')->orderBy('id')])
            ->orderBy('name')
            ->get(['id', 'name', 'has_variations']);

        $catalogue = $products->mapWithKeys(fn (Product $product): array => [$product->id => [
            'variations' => $product->has_variations
                ? $product->sellableVariations->where('is_default', false)->map(fn (ProductVariation $variation): array => ['id' => $variation->id, 'name' => $variation->name])->values()->all()
                : [],
            'units' => $product->sellableVariations
                ->filter(fn (ProductVariation $variation): bool => $product->has_variations ? ! $variation->is_default : $variation->is_default)
                ->flatMap(fn (ProductVariation $variation) => $variation->units->map(fn (ProductUnit $unit): array => [
                    'id' => $unit->id,
                    'variation_id' => $variation->id,
                    'name' => $unit->name,
                    'factor' => Product::quantityLabel($unit->factor),
                ]))->values()->all(),
        ]])->all();

        return [
            'pricingTypes' => PricingType::cases(),
            'products' => $products,
            'catalogue' => $catalogue,
            'customers' => Customer::query()->orderBy('name')->get(['id', 'name', 'phone']),
        ];
    }

    public function update(UpdatePricingRuleRequest $request, PricingRule $pricingRule): RedirectResponse
    {
        $this->authorize('update', $pricingRule);

        $pricingRule = $this->pricingService->updatePricingRule($pricingRule, $request->validated());

        return redirect()->route('pricing-rules.show', $pricingRule)
            ->with('success', 'Pricing rule updated successfully.');
    }

    public function destroy(PricingRule $pricingRule): RedirectResponse
    {
        $this->authorize('delete', $pricingRule);

        $this->pricingService->deletePricingRule($pricingRule);

        return redirect()->route('pricing-rules.index')
            ->with('success', 'Pricing rule deleted successfully.');
    }

    public function activate(PricingRule $pricingRule): RedirectResponse
    {
        $this->authorize('update', $pricingRule);

        $this->pricingService->activatePricingRule($pricingRule);

        return back()->with('success', 'Pricing rule activated successfully.');
    }

    public function deactivate(PricingRule $pricingRule): RedirectResponse
    {
        $this->authorize('update', $pricingRule);

        $this->pricingService->deactivatePricingRule($pricingRule);

        return back()->with('success', 'Pricing rule deactivated successfully.');
    }

    public function expired(Request $request): View
    {
        $this->authorize('viewAny', PricingRule::class);

        $expiredRules = $this->pricingService->getExpiredPricingRules();

        return view('pricing-rules.expired', compact('expiredRules'));
    }

    public function upcoming(Request $request): View
    {
        $this->authorize('viewAny', PricingRule::class);

        $upcomingRules = $this->pricingService->getUpcomingPricingRules();

        return view('pricing-rules.upcoming', compact('upcomingRules'));
    }
}
