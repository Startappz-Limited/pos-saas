{{-- The pricing rule form (stage 11b): shared by create and edit. A rule's price is per base unit, its thresholds are
     whole base units counted across the sale's lines of a variation, and it may be narrowed to one variation or one unit
     of its product. --}}
@php
    $selectedType = old('type', $pricingRule->type?->value);
    $selectedProduct = (int) old('product_id', $pricingRule->product_id);
    $selectedVariation = old('variation_id', $pricingRule->variation_id);
    $selectedUnit = old('unit_id', $pricingRule->unit_id);
    $selectedCustomer = old('customer_id', $pricingRule->customer_id);
    $choices = $catalogue[$selectedProduct] ?? ['variations' => [], 'units' => []];
@endphp

@if ($errors->any())
    <div class="alert alert-danger">
        @foreach ($errors->all() as $message)
            <div>{{ $message }}</div>
        @endforeach
    </div>
@endif

<div class="card mb-4">
    <div class="card-header">
        <h5 class="card-title mb-0">{{ __('Rule') }}</h5>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-8 mb-3">
                <label class="form-label" for="rule-name">{{ __('Name') }} <span class="text-danger">*</span></label>
                <input type="text" id="rule-name" name="name" maxlength="255" required
                    class="form-control @error('name') is-invalid @enderror" value="{{ old('name', $pricingRule->name) }}">
                @error('name')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-4 mb-3">
                <label class="form-label" for="rule-type">{{ __('Type') }} <span class="text-danger">*</span></label>
                <select id="rule-type" name="type" class="form-select @error('type') is-invalid @enderror" required>
                    <option value="">{{ __('Choose a type') }}</option>
                    @foreach ($pricingTypes as $type)
                        <option value="{{ $type->value }}" @selected($selectedType === $type->value)>{{ __($type->label()) }}</option>
                    @endforeach
                </select>
                @error('type')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label" for="rule-description">{{ __('Description') }}</label>
            <textarea id="rule-description" name="description" rows="2" class="form-control @error('description') is-invalid @enderror">{{ old('description', $pricingRule->description) }}</textarea>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header">
        <h5 class="card-title mb-0">{{ __('What it applies to') }}</h5>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6 mb-3">
                <label class="form-label" for="rule-product">{{ __('Product') }} <span class="text-danger">*</span></label>
                <select id="rule-product" name="product_id" class="form-select @error('product_id') is-invalid @enderror" required>
                    <option value="">{{ __('Choose a product') }}</option>
                    @foreach ($products as $product)
                        <option value="{{ $product->id }}" @selected($selectedProduct === $product->id)>{{ $product->name }}</option>
                    @endforeach
                </select>
                @error('product_id')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-3 mb-3">
                <label class="form-label" for="rule-variation">{{ __('Variation') }}</label>
                <select id="rule-variation" name="variation_id" class="form-select @error('variation_id') is-invalid @enderror">
                    <option value="">{{ __('Every variation') }}</option>
                    @foreach ($choices['variations'] as $variation)
                        <option value="{{ $variation['id'] }}" @selected((string) $selectedVariation === (string) $variation['id'])>{{ $variation['name'] }}</option>
                    @endforeach
                </select>
                @error('variation_id')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-3 mb-3">
                <label class="form-label" for="rule-unit">{{ __('Unit') }}</label>
                <select id="rule-unit" name="unit_id" class="form-select @error('unit_id') is-invalid @enderror">
                    <option value="">{{ __('Any unit') }}</option>
                    @foreach ($choices['units'] as $unit)
                        <option value="{{ $unit['id'] }}" data-variation="{{ $unit['variation_id'] }}" @selected((string) $selectedUnit === (string) $unit['id'])>{{ $unit['name'] }} ({{ __(':factor base units', ['factor' => $unit['factor']]) }})</option>
                    @endforeach
                </select>
                @error('unit_id')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
        </div>
        <p class="text-muted small mb-3">{{ __('A rule naming a unit applies only to lines sold in that unit, and counts only those lines towards its thresholds.') }}</p>

        <div class="row">
            <div class="col-md-6 mb-3">
                <label class="form-label" for="rule-customer">{{ __('Customer (customer-specific rules)') }}</label>
                <select id="rule-customer" name="customer_id" class="form-select @error('customer_id') is-invalid @enderror">
                    <option value="">{{ __('No customer') }}</option>
                    @foreach ($customers as $customer)
                        <option value="{{ $customer->id }}" @selected((string) $selectedCustomer === (string) $customer->id)>{{ $customer->name }}@if ($customer->phone) ({{ $customer->phone }})@endif</option>
                    @endforeach
                </select>
                @error('customer_id')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-3 mb-3">
                <label class="form-label" for="rule-min">{{ __('From (base units)') }}</label>
                <input type="number" id="rule-min" name="min_quantity" min="1" step="1" class="form-control @error('min_quantity') is-invalid @enderror" value="{{ old('min_quantity', $pricingRule->min_quantity) }}">
                @error('min_quantity')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-3 mb-3">
                <label class="form-label" for="rule-max">{{ __('Up to (base units)') }}</label>
                <input type="number" id="rule-max" name="max_quantity" min="1" step="1" class="form-control @error('max_quantity') is-invalid @enderror" value="{{ old('max_quantity', $pricingRule->max_quantity) }}">
                @error('max_quantity')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
        </div>
        <p class="text-muted small mb-0">{{ __('Thresholds count base units across all the sale\'s lines of a variation: a crate of 24 and 3 loose bottles are 27.') }}</p>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header">
        <h5 class="card-title mb-0">{{ __('Price and dates') }}</h5>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-4 mb-3">
                <label class="form-label" for="rule-price">{{ __('Price per base unit') }} <span class="text-danger">*</span></label>
                <input type="number" id="rule-price" name="price" min="0" step="0.01" required class="form-control @error('price') is-invalid @enderror" value="{{ old('price', $pricingRule->price) }}">
                @error('price')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-4 mb-3">
                <label class="form-label" for="rule-discount-percentage">{{ __('Less a percentage') }}</label>
                <input type="number" id="rule-discount-percentage" name="discount_percentage" min="0" max="100" step="0.01" class="form-control @error('discount_percentage') is-invalid @enderror" value="{{ old('discount_percentage', $pricingRule->discount_percentage) }}">
                @error('discount_percentage')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-4 mb-3">
                <label class="form-label" for="rule-discount-amount">{{ __('Less an amount') }}</label>
                <input type="number" id="rule-discount-amount" name="discount_amount" min="0" step="0.01" class="form-control @error('discount_amount') is-invalid @enderror" value="{{ old('discount_amount', $pricingRule->discount_amount) }}">
                @error('discount_amount')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
        </div>
        <p class="text-muted small mb-3">{{ __('A line in a larger unit is offered this price times the unit\'s base units. A rule never raises a price: the till charges the lower of the rule and the unit\'s own price.') }}</p>

        <div class="row">
            <div class="col-md-4 mb-3">
                <label class="form-label" for="rule-start">{{ __('Starts') }}</label>
                <input type="datetime-local" id="rule-start" name="start_date" class="form-control @error('start_date') is-invalid @enderror" value="{{ old('start_date', $pricingRule->start_date?->format('Y-m-d\TH:i')) }}">
                @error('start_date')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-4 mb-3">
                <label class="form-label" for="rule-end">{{ __('Ends') }}</label>
                <input type="datetime-local" id="rule-end" name="end_date" class="form-control @error('end_date') is-invalid @enderror" value="{{ old('end_date', $pricingRule->end_date?->format('Y-m-d\TH:i')) }}">
                @error('end_date')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-2 mb-3">
                <label class="form-label" for="rule-priority">{{ __('Priority') }}</label>
                <input type="number" id="rule-priority" name="priority" min="0" step="1" class="form-control @error('priority') is-invalid @enderror" value="{{ old('priority', $pricingRule->priority) }}">
            </div>
            <div class="col-md-2 mb-3 d-flex align-items-end">
                <div class="form-check">
                    <input type="hidden" name="is_active" value="0">
                    <input class="form-check-input" type="checkbox" id="rule-active" name="is_active" value="1" @checked(old('is_active', $pricingRule->is_active))>
                    <label class="form-check-label" for="rule-active">{{ __('Active') }}</label>
                </div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
    <script>
        // The variation and unit lists follow the chosen product, and the unit list the chosen variation (stage 11b).
        (function () {
            const catalogue = @json($catalogue);
            const product = document.getElementById('rule-product');
            const variation = document.getElementById('rule-variation');
            const unit = document.getElementById('rule-unit');
            const everyVariation = @json(__('Every variation'));
            const anyUnit = @json(__('Any unit'));
            const baseUnits = @json(__(':factor base units'));

            function option(value, label, extra) {
                const element = document.createElement('option');
                element.value = value;
                element.textContent = label;
                Object.assign(element.dataset, extra || {});
                return element;
            }

            function fillUnits() {
                const choices = catalogue[product.value] || { units: [] };
                const kept = unit.value;
                unit.replaceChildren(option('', anyUnit));
                choices.units
                    .filter((u) => !variation.value || String(u.variation_id) === variation.value)
                    .forEach((u) => unit.append(option(u.id, u.name + ' (' + baseUnits.replace(':factor', u.factor) + ')', { variation: u.variation_id })));
                unit.value = [...unit.options].some((o) => o.value === kept) ? kept : '';
            }

            function fillVariations() {
                const choices = catalogue[product.value] || { variations: [] };
                const kept = variation.value;
                variation.replaceChildren(option('', everyVariation));
                choices.variations.forEach((v) => variation.append(option(v.id, v.name)));
                variation.value = [...variation.options].some((o) => o.value === kept) ? kept : '';
                variation.disabled = choices.variations.length === 0;
                fillUnits();
            }

            product.addEventListener('change', fillVariations);
            variation.addEventListener('change', fillUnits);
            variation.disabled = variation.options.length <= 1;
        })();
    </script>
@endpush
