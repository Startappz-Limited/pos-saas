<?php

use App\Enums\PricingType;
use App\Models\PricingRule;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;

/*
 * Stage 11b, steps 1 and 2: the pricing-rule form names a variation and a unit of the rule's product, and the rule's page
 * previews what the till charges, from the same PriceResolver the till and the server's price check use.
 */

beforeEach(function () {
    seedRolesAndPermissions();
    $this->shop = Shop::factory()->create();
    $this->user = assignToNewShops(User::factory()->create());
    $this->user->assignRole(ownerRole());
    $this->actingAs($this->user);

    // A bottle at 100, a crate of 24 at its own 2,280.
    $this->soda = Product::factory()->create(['shop_id' => $this->shop->id, 'name' => 'Soda', 'unit' => 'bottle', 'selling_price' => 100, 'stock_quantity' => 0, 'has_variations' => false]);
    $this->bottle = $this->soda->defaultVariation->baseUnit;
    $this->crate = $this->soda->defaultVariation->units()->create([
        'business_id' => $this->soda->business_id, 'name' => 'crate', 'factor' => 24, 'precision' => 0, 'selling_price' => 2280, 'is_base' => false,
    ]);
});

it('offers the product\'s units on the new rule form', function () {
    $this->get(route('pricing-rules.create', ['product_id' => $this->soda->id]))
        ->assertOk()
        ->assertSee('Price per base unit')
        ->assertSee('name="unit_id"', false)
        ->assertSee('crate (24 base units)');
});

it('creates a rule narrowed to one unit', function () {
    $this->post(route('pricing-rules.store'), [
        'name' => 'Crate deal', 'type' => PricingType::BULK->value, 'product_id' => $this->soda->id, 'unit_id' => $this->crate->id,
        'price' => 92, 'min_quantity' => 24, 'is_active' => 1,
    ])->assertRedirect();

    $rule = PricingRule::query()->where('name', 'Crate deal')->firstOrFail();
    expect($rule->unit_id)->toBe($this->crate->id)
        ->and($rule->variation_id)->toBeNull();
});

it('refuses a unit or a variation of another product', function () {
    $other = Product::factory()->create(['shop_id' => $this->shop->id, 'stock_quantity' => 0, 'has_variations' => true]);
    $red = $other->variations()->create(['business_id' => $other->business_id, 'name' => 'Red', 'sku' => 'OTHER-RED', 'selling_price' => 10]);

    $this->post(route('pricing-rules.store'), [
        'name' => 'Wrong unit', 'type' => PricingType::BULK->value, 'product_id' => $this->soda->id,
        'unit_id' => $other->defaultVariation->baseUnit->id, 'price' => 92,
    ])->assertSessionHasErrors('unit_id');

    $this->post(route('pricing-rules.store'), [
        'name' => 'Wrong variation', 'type' => PricingType::BULK->value, 'product_id' => $this->soda->id,
        'variation_id' => $red->id, 'price' => 92,
    ])->assertSessionHasErrors('variation_id');

    expect(PricingRule::query()->whereIn('name', ['Wrong unit', 'Wrong variation'])->exists())->toBeFalse();
});

it('refuses a unit outside the chosen variation', function () {
    $shirt = Product::factory()->create(['shop_id' => $this->shop->id, 'stock_quantity' => 0, 'has_variations' => true]);
    $red = $shirt->variations()->create(['business_id' => $shirt->business_id, 'name' => 'Red', 'sku' => 'SHIRT-RED', 'selling_price' => 10]);
    $blue = $shirt->variations()->create(['business_id' => $shirt->business_id, 'name' => 'Blue', 'sku' => 'SHIRT-BLUE', 'selling_price' => 10]);

    $this->post(route('pricing-rules.store'), [
        'name' => 'Mixed', 'type' => PricingType::BULK->value, 'product_id' => $shirt->id,
        'variation_id' => $red->id, 'unit_id' => $blue->baseUnit->id, 'price' => 9,
    ])->assertSessionHasErrors('unit_id');
});

it('edits a rule\'s unit on its form', function () {
    $rule = PricingRule::create(['name' => 'Any', 'type' => PricingType::BULK, 'product_id' => $this->soda->id, 'price' => 95, 'is_active' => true, 'priority' => 0]);

    $this->get(route('pricing-rules.edit', $rule))->assertOk()->assertSee('Any unit');

    $this->put(route('pricing-rules.update', $rule), ['unit_id' => $this->bottle->id])->assertRedirect();

    expect($rule->fresh()->unit_id)->toBe($this->bottle->id);
});

it('previews what the till charges for each unit the rule covers', function () {
    // 90 a bottle from 24: a crate reaches it alone (2,160 below its own 2,280), and 24 bottles do too.
    $rule = PricingRule::create(['name' => '24 or more', 'type' => PricingType::BULK, 'product_id' => $this->soda->id, 'price' => 90, 'min_quantity' => 24, 'is_active' => true, 'priority' => 0]);

    $page = $this->get(route('pricing-rules.show', $rule))->assertOk();

    $page->assertSee('What the till charges')->assertSee('This rule');
    $preview = $page->viewData('preview');
    expect($preview)->toHaveCount(2)
        ->and($preview[0])->toMatchArray(['unit' => 'bottle', 'quantity' => '24', 'regular' => '100.00', 'quoted' => '90.00', 'applies' => true])
        ->and($preview[1])->toMatchArray(['unit' => 'crate', 'quantity' => '1', 'regular' => '2280.00', 'quoted' => '2160.00', 'applies' => true]);
});

it('shows a rule that would raise a price as not applying', function () {
    $rule = PricingRule::create(['name' => 'Too high', 'type' => PricingType::BULK, 'product_id' => $this->soda->id, 'unit_id' => $this->crate->id, 'price' => 100, 'is_active' => true, 'priority' => 0]);

    $preview = $this->get(route('pricing-rules.show', $rule))->assertOk()->viewData('preview');

    // 100 x 24 = 2,400 is above the crate's own 2,280: the crate keeps its own price.
    expect($preview)->toHaveCount(1)
        ->and($preview[0])->toMatchArray(['unit' => 'crate', 'quoted' => '2280.00', 'applies' => false]);
});
