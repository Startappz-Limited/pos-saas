<?php

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ProductVariation;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;

/*
 * Stage 11b: `catalogue:sync-base-prices` brings base units back in step with their product's price. Before stage 11b
 * a product repriced on the product form left its base unit (which the till's quote reads) at the old price.
 */

beforeEach(function () {
    $this->shop = Shop::factory()->create();
});

/** Reproduces a reprice from before stage 11b: the product's price changed, nothing under it did. */
function repriceTheOldWay(Product $product, string $price): void
{
    DB::table('products')->where('id', $product->id)->update(['selling_price' => $price]);
}

it('lists the base units whose price differs, and changes nothing on a dry run', function () {
    $product = Product::factory()->create(['shop_id' => $this->shop->id, 'name' => 'Soda', 'selling_price' => 100, 'stock_quantity' => 0, 'has_variations' => false]);
    repriceTheOldWay($product, '120.00');

    $this->artisan('catalogue:sync-base-prices', ['--business' => testBusiness()->id])
        ->expectsOutputToContain('Would update 1 base unit(s).')
        ->expectsOutputToContain('Dry run')
        ->assertSuccessful();

    expect($product->defaultVariation()->first()->baseUnit->selling_price)->toBe('100.00');
});

it('copies a simple product\'s price to its variation and base unit, and a variation\'s to its base unit', function () {
    $simple = Product::factory()->create(['shop_id' => $this->shop->id, 'selling_price' => 100, 'stock_quantity' => 0, 'has_variations' => false]);
    repriceTheOldWay($simple, '120.00');

    $shirt = Product::factory()->create(['shop_id' => $this->shop->id, 'stock_quantity' => 0, 'has_variations' => true]);
    $red = $shirt->variations()->create(['business_id' => $shirt->business_id, 'name' => 'Red', 'sku' => 'SYNC-RED', 'selling_price' => 50]);
    ProductUnit::query()->where('variation_id', $red->id)->where('is_base', true)->update(['selling_price' => 45]);

    $this->artisan('catalogue:sync-base-prices', ['--business' => testBusiness()->id, '--apply' => true])
        ->expectsOutputToContain('Updated 2 base unit(s).')
        ->assertSuccessful();

    $default = $simple->defaultVariation()->first();
    expect($default->selling_price)->toBe('120.00')
        ->and($default->baseUnit->selling_price)->toBe('120.00')
        ->and(ProductVariation::query()->find($red->id)->baseUnit->selling_price)->toBe('50.00');

    // A second run changes nothing.
    $this->artisan('catalogue:sync-base-prices', ['--business' => testBusiness()->id, '--apply' => true])
        ->expectsOutputToContain('Every base unit already carries its product\'s price.')
        ->assertSuccessful();
});
