<?php

namespace App\Support\Pricing;

use App\Casts\Quantity;
use App\Enums\PricingType;
use App\Models\PricingRule;
use App\Models\ProductUnit;
use App\Models\ProductVariation;
use App\Models\Shop;

/**
 * What a pricing rule does to the till's prices at a shop (stage 11b, step 1): for each unit the rule covers, the
 * quote PriceResolver gives at the rule's threshold, beside the unit's own price. It asks the same resolver the till
 * and the server's price check use, so other rules that apply show up too, and a rule that would raise a price is
 * shown not to apply.
 */
final class RulePreview
{
    /** At most this many units are previewed, so a product with many variations stays a short table. */
    private const MAX_ROWS = 20;

    public function __construct(private readonly PriceResolver $resolver) {}

    /**
     * @return list<array{variation: ?string, unit: string, quantity: string, regular: ?string, quoted: ?string, applies: bool}>
     */
    public function rows(PricingRule $rule, Shop $shop): array
    {
        $customer = $rule->type === PricingType::CUSTOMER_SPECIFIC ? $rule->customer : null;
        $at = $rule->start_date !== null && $rule->start_date->isFuture() ? $rule->start_date : now();

        $rows = [];
        foreach ($this->units($rule) as $unit) {
            $variation = $unit->variation;
            $factor = Quantity::normalize($unit->factor);
            $quantity = $this->quantityToReach($rule, $factor);

            $quote = $this->resolver->quote($shop, $customer, [[
                'product_id' => $rule->product_id,
                'variation_id' => $unit->variation_id,
                'unit' => $unit,
                'base_quantity' => bcmul($quantity, $factor, 3),
            ]], $at)[0];

            $rows[] = [
                'variation' => $variation !== null && ! $variation->is_default ? $variation->name : null,
                'unit' => $unit->name,
                'quantity' => $quantity,
                'regular' => $quote['base_price'],
                'quoted' => $quote['unit_price'],
                'applies' => $quote['rule_id'] === $rule->id,
            ];
        }

        return $rows;
    }

    /**
     * The units the rule covers: its own unit, else its variation's, else every sellable unit of the product.
     *
     * @return iterable<int, ProductUnit>
     */
    private function units(PricingRule $rule): iterable
    {
        if ($rule->unit_id !== null) {
            return ProductUnit::query()->with('variation')->whereKey($rule->unit_id)->get();
        }

        $variationIds = $rule->variation_id !== null
            ? [$rule->variation_id]
            : ProductVariation::query()->withoutGlobalScope(ProductVariation::HIDE_DEFAULT)->where('product_id', $rule->product_id)->pluck('id')->all();

        return ProductUnit::query()->with('variation')->whereIn('variation_id', $variationIds)->where('can_sell', true)
            ->orderBy('variation_id')->orderByDesc('is_base')->orderBy('sort_order')->orderBy('id')
            ->limit(self::MAX_ROWS)->get();
    }

    /**
     * Whole units of a unit of $factor base units that reach the rule's minimum (at least one).
     */
    private function quantityToReach(PricingRule $rule, string $factor): string
    {
        if ($rule->min_quantity === null || $rule->min_quantity <= 0 || bccomp($factor, '0', 3) <= 0) {
            return '1';
        }

        $units = bcdiv((string) $rule->min_quantity, $factor, 0);
        if (bccomp(bcmul($units, $factor, 3), (string) $rule->min_quantity, 3) < 0) {
            $units = bcadd($units, '1', 0);
        }

        return bccomp($units, '1', 0) < 0 ? '1' : $units;
    }
}
