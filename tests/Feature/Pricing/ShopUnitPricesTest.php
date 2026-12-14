<?php

use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopUnitPrice;
use App\Models\User;
use App\Services\Integration\ShopifyProductSyncService;
use App\Services\Integration\WooCommerceProductSyncService;
use App\Services\ProductService;
use App\Support\Pricing\UnitPrice;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/*
 * Stage 11b, step 1: a shop's price for every unit is edited on the product's units page, and the prices the server
 * sends out (the flat API's product responses, the online stores) come from the same resolver the till uses. A
 * product's price edited on the product form moves its base unit, so the quote never keeps a price the product
 * no longer shows.
 */

beforeEach(function () {
    seedRolesAndPermissions();
    Bus::fake();
    $this->shop = Shop::factory()->create();
    $this->user = assignToNewShops(User::factory()->create());
    $this->user->assignRole(ownerRole());
    $this->actingAs($this->user);
    $this->product = Product::factory()->create(['shop_id' => $this->shop->id, 'stock_quantity' => 0, 'has_variations' => false, 'unit' => 'bottle', 'selling_price' => 100]);
    $this->base = $this->product->defaultVariation->baseUnit;
    $this->crate = $this->product->defaultVariation->units()->create([
        'business_id' => $this->product->business_id, 'name' => 'crate', 'factor' => 24, 'precision' => 0, 'selling_price' => 2280, 'is_base' => false,
    ]);
});

it('shows each unit\'s shop price on the units page', function () {
    ShopUnitPrice::create(['shop_id' => $this->shop->id, 'unit_id' => $this->crate->id, 'selling_price' => 2150]);

    $this->get(route('products.units.index', [$this->product, 'shop' => $this->shop->id]))
        ->assertOk()
        ->assertSee('Price at '.$this->shop->name)
        ->assertSee('2150.00');
});

it('saves a shop price for a unit other than the base unit, and the quote uses it', function () {
    $this->put(route('products.units.shop-price', [$this->product, $this->crate]), [
        'shop_id' => $this->shop->id, 'selling_price' => 2200, 'wholesale_price' => 2100,
    ])->assertSessionHas('success');

    $price = ShopUnitPrice::query()->where('shop_id', $this->shop->id)->where('unit_id', $this->crate->id)->firstOrFail();
    expect($price->selling_price)->toBe('2200.00')
        ->and($price->wholesale_price)->toBe('2100.00')
        ->and(UnitPrice::exact($this->shop, $this->crate->fresh()))->toBe(['price' => '2200.00', 'source' => 'shop']);
});

it('clears a shop price when both prices are left blank, keeping the row for the till\'s pull', function () {
    ShopUnitPrice::create(['shop_id' => $this->shop->id, 'unit_id' => $this->crate->id, 'selling_price' => 2200]);

    $this->put(route('products.units.shop-price', [$this->product, $this->crate]), [
        'shop_id' => $this->shop->id, 'selling_price' => null, 'wholesale_price' => null,
    ])->assertSessionHas('success');

    // The row stays, with no prices, so the till's next pull carries the change.
    $row = ShopUnitPrice::query()->where('unit_id', $this->crate->id)->firstOrFail();
    expect($row->selling_price)->toBeNull()
        ->and($row->wholesale_price)->toBeNull()
        ->and(UnitPrice::exact($this->shop, $this->crate->fresh()))->toBe(['price' => '2280.00', 'source' => 'unit']);
});

it('refuses a shop price for a shop the person can\'t reach', function () {
    $other = Shop::factory()->create();
    // A manager of this shop only: the other shop is out of their reach.
    $clerk = User::factory()->create();
    $clerk->shops()->sync([$this->shop->id]);
    $clerk->givePermissionTo('products.update');
    $this->actingAs($clerk);

    $this->put(route('products.units.shop-price', [$this->product, $this->crate]), [
        'shop_id' => $other->id, 'selling_price' => 1,
    ])->assertSessionHasErrors('shop_id');

    expect(ShopUnitPrice::query()->where('unit_id', $this->crate->id)->exists())->toBeFalse();
});

it('refuses a unit of another product', function () {
    $other = Product::factory()->create(['shop_id' => $this->shop->id, 'stock_quantity' => 0, 'has_variations' => false]);

    $this->put(route('products.units.shop-price', [$this->product, $other->defaultVariation->baseUnit]), [
        'shop_id' => $this->shop->id, 'selling_price' => 1,
    ])->assertNotFound();
});

it('moves the base unit\'s price when the product is repriced on the product form', function () {
    app(ProductService::class)->updateProduct($this->product, ['selling_price' => 150, 'wholesale_price' => 140]);

    $base = $this->base->fresh();
    expect($base->selling_price)->toBe('150.00')
        ->and($base->wholesale_price)->toBe('140.00')
        ->and($this->product->defaultVariation()->first()->selling_price)->toBe('150.00')
        ->and(UnitPrice::exact($this->shop, $base))->toBe(['price' => '150.00', 'source' => 'unit']);
});

it('moves a variation\'s base unit when the variation is repriced', function () {
    $product = Product::factory()->create(['shop_id' => $this->shop->id, 'stock_quantity' => 0, 'has_variations' => true]);
    $variation = $product->variations()->create(['business_id' => $product->business_id, 'name' => 'Red', 'sku' => 'RED-1', 'selling_price' => 50]);

    $variation->update(['selling_price' => 55]);

    expect($variation->baseUnit()->first()->selling_price)->toBe('55.00');
});

it('sends the shop\'s single-unit price as the product\'s selling price in the flat API', function () {
    ShopUnitPrice::create(['shop_id' => $this->shop->id, 'unit_id' => $this->base->id, 'selling_price' => 95]);
    Sanctum::actingAs($this->user);

    $this->getJson(route('api.products.show', $this->product).'?shop_id='.$this->shop->id)
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.selling_price', '95.00');

    $list = $this->getJson(route('api.products.index').'?shop_id='.$this->shop->id)->assertOk()->json('data.data');
    expect(collect($list)->firstWhere('id', $this->product->id)['selling_price'])->toBe('95.00');
});

it('keeps the product\'s price in the flat API when the shop has no price of its own', function () {
    Sanctum::actingAs($this->user);

    $this->getJson(route('api.products.show', $this->product).'?shop_id='.$this->shop->id)
        ->assertOk()
        ->assertJsonPath('data.selling_price', '100.00');
});

it('sends the shop\'s base-unit price to WooCommerce and Shopify', function () {
    ShopUnitPrice::create(['shop_id' => $this->shop->id, 'unit_id' => $this->base->id, 'selling_price' => 97.5]);
    $this->shop->update(['settings' => ['integrations' => [
        'woocommerce' => ['enabled' => true, 'store_url' => 'https://store.example.test', 'consumer_key' => Crypt::encrypt('ck'), 'consumer_secret' => Crypt::encrypt('cs')],
        'shopify' => ['enabled' => true, 'shop_domain' => 'shop.example.test', 'store_url' => 'https://shop.example.test', 'access_token' => Crypt::encrypt('tok')],
    ]]]);
    Http::fake(['*' => Http::response(['id' => 77, 'product' => ['id' => 88, 'variants' => [['id' => 99, 'inventory_item_id' => 1]]]], 201)]);

    app(WooCommerceProductSyncService::class)->syncToPlatform($this->shop->fresh(), $this->product->fresh());
    app(ShopifyProductSyncService::class)->syncToPlatform($this->shop->fresh(), $this->product->fresh());

    Http::assertSent(fn ($request) => ($request->data()['regular_price'] ?? null) === '97.50');
    Http::assertSent(fn ($request) => ($request->data()['product']['variants'][0]['price'] ?? null) === '97.50');
});
