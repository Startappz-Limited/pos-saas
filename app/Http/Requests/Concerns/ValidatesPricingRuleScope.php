<?php

namespace App\Http\Requests\Concerns;

use App\Models\PricingRule;
use App\Models\ProductUnit;
use App\Models\ProductVariation;
use Illuminate\Validation\Validator;

/**
 * A pricing rule's variation and unit narrow it within its own product (stage 11b, step 2): each must belong to that
 * product, and a unit to the variation when the rule names one. `exists:` alone accepts any of the business's.
 */
trait ValidatesPricingRuleScope
{
    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $rule = $this->route('pricing_rule') ?? $this->route('pricingRule');
            $productId = $this->input('product_id', $rule instanceof PricingRule ? $rule->product_id : null);
            $variationId = $this->has('variation_id') ? $this->input('variation_id') : ($rule instanceof PricingRule ? $rule->variation_id : null);
            $unitId = $this->has('unit_id') ? $this->input('unit_id') : ($rule instanceof PricingRule ? $rule->unit_id : null);

            if (filled($variationId)) {
                $belongs = ProductVariation::query()->withoutGlobalScope(ProductVariation::HIDE_DEFAULT)
                    ->whereKey($variationId)->where('product_id', $productId)->exists();
                if (! $belongs) {
                    $validator->errors()->add('variation_id', __('The variation must be one of the product\'s.'));
                }
            }

            if (filled($unitId)) {
                $unit = ProductUnit::query()->whereKey($unitId)->first();
                $variation = $unit === null ? null : ProductVariation::query()->withoutGlobalScope(ProductVariation::HIDE_DEFAULT)->find($unit->variation_id);

                if ($variation === null || (int) $variation->product_id !== (int) $productId) {
                    $validator->errors()->add('unit_id', __('The unit must be one of the product\'s.'));
                } elseif (filled($variationId) && (int) $unit->variation_id !== (int) $variationId) {
                    $validator->errors()->add('unit_id', __('The unit must be one of the chosen variation\'s.'));
                }
            }
        }];
    }
}
