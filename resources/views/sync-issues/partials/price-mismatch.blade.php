{{-- A till charged below the expected price, or discounted above the seller's limit (stage 11b). --}}
@if (($details['kind'] ?? 'line') === 'discount')
    {{ __('Discount of KES :discount, above the seller\'s limit of :limit%.', [
        'discount' => number_format((float) ($details['discount'] ?? 0), 2),
        'limit' => (float) ($details['limit'] ?? 0),
    ]) }}
@else
    {{ __('Line :line: :item, charged KES :charged (expected KES :expected) per :unit.', [
        'line' => ($details['line'] ?? 0) + 1,
        'item' => $products->get($details['product_id'] ?? 0) ?? __('(removed)'),
        'charged' => number_format((float) ($details['charged_unit_price'] ?? 0), 2),
        'expected' => number_format((float) ($details['expected_unit_price'] ?? 0), 2),
        'unit' => $details['unit'] ?? __('unit'),
    ]) }}
    <div class="text-muted">
        {{ __('Line total KES :charged, expected KES :expected.', [
            'charged' => number_format((float) ($details['charged_total'] ?? 0), 2),
            'expected' => number_format((float) ($details['expected_total'] ?? 0), 2),
        ]) }}
    </div>
@endif
@if (! empty($details['seller']))
    <div class="text-muted">{{ __('Sold by :name.', ['name' => $details['seller']]) }}</div>
@endif
<div class="text-muted">
    @if (empty($details['person']))
        {{ __('Nobody was named as approving it.') }}
    @elseif ($details['held'] ?? false)
        {{ __(':name approved it and held the permission to override prices.', ['name' => $details['person']]) }}
    @else
        {{ __(':name was named as approving it, but didn\'t hold the permission to override prices.', ['name' => $details['person']]) }}
    @endif
</div>
@if ($sale = $sales->get($details['sale'] ?? ''))
    <div><a href="{{ route('sales.show', $sale) }}">{{ $sale->invoice_number }}</a></div>
@elseif (! empty($details['invoice_number']))
    <div>{{ $details['invoice_number'] }}</div>
@endif
