@extends('layouts.app')

@section('title', $pricingRule->name)

@section('content')
    <div>
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
            <div>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-2">
                        <li class="breadcrumb-item"><a href="{{ route('pricing-rules.index') }}">{{ __('Pricing rules') }}</a></li>
                        <li class="breadcrumb-item active">{{ $pricingRule->name }}</li>
                    </ol>
                </nav>
                <h4 class="mb-0">
                    {{ $pricingRule->name }}
                    @if ($pricingRule->is_active)
                        <span class="badge bg-success-subtle text-success fs-12 align-middle">{{ __('Active') }}</span>
                    @else
                        <span class="badge bg-secondary-subtle text-secondary fs-12 align-middle">{{ __('Inactive') }}</span>
                    @endif
                </h4>
            </div>
            @can('update', $pricingRule)
                <a href="{{ route('pricing-rules.edit', $pricingRule) }}" class="btn btn-primary">{{ __('Edit') }}</a>
            @endcan
        </div>

        @if (session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif

        <div class="row">
            <div class="col-xl-5">
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="card-title mb-0">{{ __('Rule') }}</h5>
                    </div>
                    <div class="card-body">
                        <dl class="row mb-0">
                            <dt class="col-sm-5">{{ __('Type') }}</dt>
                            <dd class="col-sm-7">{{ __($pricingRule->type?->label() ?? '') }}</dd>
                            <dt class="col-sm-5">{{ __('Product') }}</dt>
                            <dd class="col-sm-7">{{ $pricingRule->product?->name ?? '—' }}</dd>
                            <dt class="col-sm-5">{{ __('Variation') }}</dt>
                            <dd class="col-sm-7">{{ $pricingRule->variation?->name ?? __('Every variation') }}</dd>
                            <dt class="col-sm-5">{{ __('Unit') }}</dt>
                            <dd class="col-sm-7">{{ $pricingRule->unit?->name ?? __('Any unit') }}</dd>
                            @if ($pricingRule->customer)
                                <dt class="col-sm-5">{{ __('Customer') }}</dt>
                                <dd class="col-sm-7">{{ $pricingRule->customer->name }}</dd>
                            @endif
                            <dt class="col-sm-5">{{ __('Price per base unit') }}</dt>
                            <dd class="col-sm-7">{{ format_currency($pricingRule->price) }}</dd>
                            @if ((float) $pricingRule->discount_percentage > 0)
                                <dt class="col-sm-5">{{ __('Less a percentage') }}</dt>
                                <dd class="col-sm-7">{{ $pricingRule->discount_percentage }}%</dd>
                            @endif
                            @if ((float) $pricingRule->discount_amount > 0)
                                <dt class="col-sm-5">{{ __('Less an amount') }}</dt>
                                <dd class="col-sm-7">{{ format_currency($pricingRule->discount_amount) }}</dd>
                            @endif
                            <dt class="col-sm-5">{{ __('Base units') }}</dt>
                            <dd class="col-sm-7">
                                @if ($pricingRule->min_quantity && $pricingRule->max_quantity)
                                    {{ __(':min to :max', ['min' => $pricingRule->min_quantity, 'max' => $pricingRule->max_quantity]) }}
                                @elseif ($pricingRule->min_quantity)
                                    {{ __(':min or more', ['min' => $pricingRule->min_quantity]) }}
                                @elseif ($pricingRule->max_quantity)
                                    {{ __('Up to :max', ['max' => $pricingRule->max_quantity]) }}
                                @else
                                    {{ __('Any quantity') }}
                                @endif
                            </dd>
                            <dt class="col-sm-5">{{ __('Dates') }}</dt>
                            <dd class="col-sm-7">
                                {{ $pricingRule->start_date?->format('d M Y H:i') ?? __('Any time') }}
                                @if ($pricingRule->end_date)
                                    – {{ $pricingRule->end_date->format('d M Y H:i') }}
                                @endif
                            </dd>
                            <dt class="col-sm-5">{{ __('Priority') }}</dt>
                            <dd class="col-sm-7">{{ $pricingRule->priority ?? 0 }}</dd>
                        </dl>
                        @if ($pricingRule->description)
                            <p class="text-muted mt-3 mb-0">{{ $pricingRule->description }}</p>
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-xl-7">
                <div class="card mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <h5 class="card-title mb-0">{{ __('What the till charges') }}</h5>
                        @if ($shops->count() > 1)
                            <form method="GET" action="{{ route('pricing-rules.show', $pricingRule) }}" class="d-flex gap-2">
                                <label class="visually-hidden" for="preview-shop">{{ __('Shop') }}</label>
                                <select class="form-select form-select-sm" id="preview-shop" name="shop">
                                    @foreach ($shops as $option)
                                        <option value="{{ $option->id }}" @selected($shop?->id === $option->id)>{{ $option->name }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="btn btn-sm btn-outline-primary">{{ __('Show') }}</button>
                            </form>
                        @endif
                    </div>
                    <div class="card-body">
                        @if ($shop === null || $preview === [])
                            <p class="text-muted mb-0">{{ __('Nothing to preview: the rule\'s product has no units to sell, or you have no shop.') }}</p>
                        @else
                            <p class="text-muted small">{{ __('At :shop, for the smallest quantity of each unit that reaches the rule, as the till would quote it now (or when the rule starts).', ['shop' => $shop->name]) }}</p>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>{{ __('Unit') }}</th>
                                            <th class="text-end">{{ __('Quantity') }}</th>
                                            <th class="text-end">{{ __('Own price') }}</th>
                                            <th class="text-end">{{ __('Till charges') }}</th>
                                            <th></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($preview as $row)
                                            <tr>
                                                <td>{{ $row['variation'] ? $row['variation'].' · ' : '' }}{{ $row['unit'] }}</td>
                                                <td class="text-end">{{ $row['quantity'] }}</td>
                                                <td class="text-end">{{ $row['regular'] !== null ? format_currency($row['regular']) : '—' }}</td>
                                                <td class="text-end">{{ $row['quoted'] !== null ? format_currency($row['quoted']) : '—' }}</td>
                                                <td>
                                                    @if ($row['applies'])
                                                        <span class="badge bg-success-subtle text-success">{{ __('This rule') }}</span>
                                                    @else
                                                        <span class="badge bg-secondary-subtle text-secondary">{{ __('Not this rule') }}</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
