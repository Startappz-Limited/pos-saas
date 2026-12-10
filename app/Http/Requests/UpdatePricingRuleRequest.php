<?php

namespace App\Http\Requests;

use App\Enums\PricingType;
use App\Http\Requests\Concerns\ValidatesPricingRuleScope;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePricingRuleRequest extends FormRequest
{
    use ValidatesPricingRuleScope;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'type' => ['sometimes', 'required', Rule::enum(PricingType::class)],
            'product_id' => ['sometimes', 'required', 'exists:products,id'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'min_quantity' => ['nullable', 'integer', 'min:1'],
            'max_quantity' => ['nullable', 'integer', 'min:1', 'gte:min_quantity'],
            // A customer-specific rule names a customer (stage 11b, step 2); the variation and unit narrow the rule (NULL: all).
            'variation_id' => ['nullable', 'exists:product_variations,id'],
            'unit_id' => ['nullable', 'exists:product_units,id'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after:start_date'],
            'priority' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'The pricing rule name is required.',
            'type.required' => 'The pricing type is required.',
            'product_id.required' => 'A product must be selected.',
            'product_id.exists' => 'The selected product does not exist.',
            'price.required' => 'The price is required.',
            'price.min' => 'The price must be at least 0.',
            'discount_percentage.max' => 'The discount percentage cannot exceed 100%.',
            'max_quantity.gte' => 'The maximum quantity must be greater than or equal to the minimum quantity.',
            'end_date.after' => 'The end date must be after the start date.',
        ];
    }
}
