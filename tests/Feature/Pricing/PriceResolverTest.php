<?php

use App\Enums\PricingType;
use App\Models\Business;
use App\Models\Customer;
use App\Models\PricingRule;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Shop;
use App\Models\ShopUnitPrice;
use App\Support\Pricing\PriceResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Stage 11b, steps 1 and 2: PriceResolver prices every line. A unit's price comes from the shop, then the unit, then
 * the base unit times the factor; a quantity-break rule counts base units across the sale's lines of a variation and
 * never raises a price; a rule may name a unit, a variation or a customer.
 */

beforeEach(function () {
    $this->shop = Shop::factory()->create();
    $this->resolver = app(PriceResolver::class);

    // A bottle at 100, a crate of 24 at its own 2,280.
    $this->soda = Product::factory()->create(['shop_id' => $this->shop->id, 'unit' => 'bottle', 'selling_price' => 100, 'stock_quantity' => 0, 'has_variations' => false]);
    $this->bottle = $this->soda->defaultVariation->baseUnit;
    $this->crate = $this->soda->defaultVariation->units()->create([
        'business_id' => $this->soda->business_id, 'name' => 'crate', 'factor' => 24, 'precision' => 0,
        'selling_price' => 2280, 'is_base' => false,
    ]);
});

/** A line of $unit in $quantity units, as the resolver takes it. */
function resolverLine(Product $product, ProductVariation $variation, $unit, string $quantity): array
{
    return [
        'product_id' => $product->id,
        'variation_id' => $variation->id,
        'unit' => $unit,
        'base_quantity' => bcmul($quantity, (string) $unit->factor, 3),
    ];
}

it('prices a unit from the shop, then its own price, then the base unit times the factor', function () {
    $crate = $this->crate->fresh();
    $variation = $this->soda->defaultVariation;

    // 24 x the bottle: no crate price of its own.
    $crate->update(['selling_price' => null]);
    expect($this->resolver->quote($this->shop, null, [resolverLine($this->soda, $variation, $crate, '1')])[0])
        ->toMatchArray(['unit_price' => '2400.00', 'source' => 'base', 'rule_id' => null]);

    // The crate's own price, which wins over 24 x the bottle.
    $crate->update(['selling_price' => 2280]);
    expect($this->resolver->quote($this->shop, null, [resolverLine($this->soda, $variation, $crate, '1')])[0])
        ->toMatchArray(['unit_price' => '2280.00', 'source' => 'unit']);

    // The shop's price for the crate wins over both.
    ShopUnitPrice::create(['shop_id' => $this->shop->id, 'unit_id' => $crate->id, 'selling_price' => 2200]);
    expect($this->resolver->quote($this->shop, null, [resolverLine($this->soda, $variation, $crate, '1')])[0])
        ->toMatchArray(['unit_price' => '2200.00', 'source' => 'shop']);
});

it('counts a quantity break in base units across all the lines of the variation', function () {
    $variation = $this->soda->defaultVariation;
    PricingRule::create([
        'name' => '24 or more', 'type' => PricingType::BULK, 'product_id' => $this->soda->id, 'price' => 90,
        'min_quantity' => 24, 'is_active' => true, 'priority' => 0,
    ]);

    // 1 crate alone is 24 bottles: the break applies, 90 a bottle x 24 = 2,160, below the crate's own 2,280.
    $one = $this->resolver->quote($this->shop, null, [resolverLine($this->soda, $variation, $this->crate->fresh(), '1')]);
    expect($one[0])->toMatchArray(['unit_price' => '2160.00', 'source' => 'rule']);

    // 24 bottles in one line: the same tier.
    $bottles = $this->resolver->quote($this->shop, null, [resolverLine($this->soda, $variation, $this->bottle, '24')]);
    expect($bottles[0]['unit_price'])->toBe('90.00');

    // 1 crate and 3 bottles on separate lines: 27 bottles in all, so both lines take the break.
    $mixed = $this->resolver->quote($this->shop, null, [
        resolverLine($this->soda, $variation, $this->crate->fresh(), '1'),
        resolverLine($this->soda, $variation, $this->bottle, '3'),
    ]);
    expect($mixed[0]['unit_price'])->toBe('2160.00')
        ->and($mixed[1]['unit_price'])->toBe('90.00');

    // 23 bottles: no break.
    $below = $this->resolver->quote($this->shop, null, [resolverLine($this->soda, $variation, $this->bottle, '23')]);
    expect($below[0]['unit_price'])->toBe('100.00')
        ->and($below[0]['rule_id'])->toBeNull();
});

it('counts each variation on its own for a rule that names no variation', function () {
    $product = Product::factory()->create(['shop_id' => $this->shop->id, 'selling_price' => 100, 'has_variations' => true]);
    $red = ProductVariation::factory()->create(['product_id' => $product->id, 'selling_price' => 100]);
    $blue = ProductVariation::factory()->create(['product_id' => $product->id, 'selling_price' => 100]);
    PricingRule::create([
        'name' => '24 or more', 'type' => PricingType::BULK, 'product_id' => $product->id, 'price' => 90,
        'min_quantity' => 24, 'is_active' => true, 'priority' => 0,
    ]);

    $prices = fn (string $reds, string $blues): array => array_column($this->resolver->quote($this->shop, null, [
        resolverLine($product, $red, $red->baseUnit, $reds),
        resolverLine($product, $blue, $blue->baseUnit, $blues),
    ]), 'unit_price');

    // 12 red and 12 blue are 24 of the product, but 24 of neither variation.
    expect($prices('12', '12'))->toBe(['100.00', '100.00'])
        // The rule covers both variations; each reaches the tier by its own quantity.
        ->and($prices('24', '12'))->toBe(['90.00', '100.00'])
        ->and($prices('24', '24'))->toBe(['90.00', '90.00']);
});

it('caps a rule by each variation\'s own quantity', function () {
    $product = Product::factory()->create(['shop_id' => $this->shop->id, 'selling_price' => 100, 'has_variations' => true]);
    $red = ProductVariation::factory()->create(['product_id' => $product->id, 'selling_price' => 100]);
    $blue = ProductVariation::factory()->create(['product_id' => $product->id, 'selling_price' => 100]);
    PricingRule::create([
        'name' => 'up to 10', 'type' => PricingType::BULK, 'product_id' => $product->id, 'price' => 90,
        'min_quantity' => 1, 'max_quantity' => 10, 'is_active' => true, 'priority' => 0,
    ]);

    // 8 of each is 16 of the product, but within the cap for each variation.
    expect(array_column($this->resolver->quote($this->shop, null, [
        resolverLine($product, $red, $red->baseUnit, '8'),
        resolverLine($product, $blue, $blue->baseUnit, '8'),
    ]), 'unit_price'))->toBe(['90.00', '90.00']);
});

it('never raises a price: a rule dearer than the unit leaves it alone', function () {
    $variation = $this->soda->defaultVariation;
    PricingRule::create([
        'name' => 'dear', 'type' => PricingType::BULK, 'product_id' => $this->soda->id, 'price' => 200,
        'min_quantity' => 1, 'is_active' => true, 'priority' => 0,
    ]);

    $quote = $this->resolver->quote($this->shop, null, [resolverLine($this->soda, $variation, $this->crate->fresh(), '1')]);

    expect($quote[0])->toMatchArray(['unit_price' => '2280.00', 'source' => 'unit', 'rule_id' => null]);
});

it('applies a rule scoped to a unit only to lines in that unit', function () {
    $variation = $this->soda->defaultVariation;
    PricingRule::create([
        'name' => 'boxes only', 'type' => PricingType::BULK, 'product_id' => $this->soda->id, 'unit_id' => $this->crate->id,
        'price' => 80, 'min_quantity' => 1, 'is_active' => true, 'priority' => 0,
    ]);

    $quote = $this->resolver->quote($this->shop, null, [
        resolverLine($this->soda, $variation, $this->crate->fresh(), '1'),
        resolverLine($this->soda, $variation, $this->bottle, '1'),
    ]);

    expect($quote[0]['unit_price'])->toBe('1920.00') // 80 x 24, below 2,280
        ->and($quote[1]['unit_price'])->toBe('100.00');
});

it('applies a rule scoped to one variation only to that variation', function () {
    $other = ProductVariation::factory()->create(['product_id' => $this->soda->id, 'selling_price' => 100]);
    $first = $this->soda->defaultVariation;
    PricingRule::create([
        'name' => 'first only', 'type' => PricingType::BULK, 'product_id' => $this->soda->id, 'variation_id' => $first->id,
        'price' => 70, 'min_quantity' => 1, 'is_active' => true, 'priority' => 0,
    ]);

    $quote = $this->resolver->quote($this->shop, null, [
        resolverLine($this->soda, $first, $first->baseUnit, '1'),
        resolverLine($this->soda, $other, $other->baseUnit, '1'),
    ]);

    expect($quote[0]['unit_price'])->toBe('70.00')
        ->and($quote[1]['unit_price'])->toBe('100.00');
});

it('applies a customer-specific rule to that customer only', function () {
    $variation = $this->soda->defaultVariation;
    $customer = Customer::factory()->create(['customer_type' => 'retail']);
    $stranger = Customer::factory()->create(['customer_type' => 'retail']);
    PricingRule::create([
        'name' => 'for one', 'type' => PricingType::CUSTOMER_SPECIFIC, 'product_id' => $this->soda->id, 'customer_id' => $customer->id,
        'price' => 85, 'is_active' => true, 'priority' => 0,
    ]);

    $line = [resolverLine($this->soda, $variation, $this->bottle, '1')];

    expect($this->resolver->quote($this->shop, $customer, $line)[0]['unit_price'])->toBe('85.00')
        ->and($this->resolver->quote($this->shop, $stranger, $line)[0]['unit_price'])->toBe('100.00')
        ->and($this->resolver->quote($this->shop, null, $line)[0]['unit_price'])->toBe('100.00');
});

it('applies a dated rule only inside its dates, judged at the sale\'s time', function () {
    $variation = $this->soda->defaultVariation;
    PricingRule::create([
        'name' => 'weekend', 'type' => PricingType::TIME_BASED, 'product_id' => $this->soda->id, 'price' => 75,
        'start_date' => now()->addDay(), 'end_date' => now()->addDays(3), 'is_active' => true, 'priority' => 0,
    ]);

    $line = [resolverLine($this->soda, $variation, $this->bottle, '1')];

    expect($this->resolver->quote($this->shop, null, $line)[0]['unit_price'])->toBe('100.00')
        ->and($this->resolver->quote($this->shop, null, $line, now()->addDays(2))[0]['unit_price'])->toBe('75.00')
        ->and($this->resolver->quote($this->shop, null, $line, now()->addDays(5))[0]['unit_price'])->toBe('100.00');
});

it('refuses a customer-specific rule that names a staff user, once the re-point has run', function () {
    expect(fn () => PricingRule::create([
        'name' => 'names a staff member', 'type' => PricingType::CUSTOMER_SPECIFIC, 'product_id' => $this->soda->id,
        'customer_id' => 999999, 'price' => 85, 'is_active' => true, 'priority' => 0,
    ]))->toThrow(QueryException::class);
});

it('lists a rule that names someone who is not a customer of this business, and changes nothing', function () {
    // A customer of another business satisfies the foreign key, yet is not a customer of this one: the check lists it.
    $elsewhere = Customer::factory()->create(['business_id' => Business::factory()->create()->id]);
    PricingRule::create([
        'name' => 'names a stranger', 'type' => PricingType::CUSTOMER_SPECIFIC, 'product_id' => $this->soda->id,
        'customer_id' => $elsewhere->id, 'price' => 85, 'is_active' => true, 'priority' => 0,
    ]);

    $this->artisan('pricing-rules:check-customers')
        ->expectsOutputToContain('names a stranger')
        ->assertExitCode(1);

    expect(DB::table('pricing_rules')->where('customer_id', $elsewhere->id)->exists())->toBeTrue();
});

it('lists a deleted rule too, as the re-point migration checks it, and accepts a customer deleted since', function () {
    $elsewhere = Customer::factory()->create(['business_id' => Business::factory()->create()->id]);
    $deleted = Customer::factory()->create();
    $deleted->delete();
    $rule = fn (string $name, int $customerId): PricingRule => PricingRule::create([
        'name' => $name, 'type' => PricingType::CUSTOMER_SPECIFIC, 'product_id' => $this->soda->id,
        'customer_id' => $customerId, 'price' => 85, 'is_active' => true, 'priority' => 0,
    ]);

    $rule('names a deleted customer', $deleted->id);
    $this->artisan('pricing-rules:check-customers')->assertExitCode(0);

    $rule('a deleted rule', $elsewhere->id)->delete();
    $this->artisan('pricing-rules:check-customers')
        ->expectsOutputToContain('a deleted rule')
        ->assertExitCode(1);
});

it('prices a strip and a box of the same medicine by their own price, else 10 and 100 times the tablet', function () {
    $medicine = Product::factory()->create(['shop_id' => $this->shop->id, 'unit' => 'tablet', 'selling_price' => 5, 'stock_quantity' => 0, 'has_variations' => false]);
    $variation = $medicine->defaultVariation;
    $strip = $variation->units()->create(['business_id' => $medicine->business_id, 'name' => 'strip', 'factor' => 10, 'precision' => 0, 'selling_price' => null, 'is_base' => false]);
    $box = $variation->units()->create(['business_id' => $medicine->business_id, 'name' => 'box', 'factor' => 100, 'precision' => 0, 'selling_price' => null, 'is_base' => false]);

    $quote = fn () => $this->resolver->quote($this->shop, null, [
        resolverLine($medicine, $variation, $strip->fresh(), '1'),
        resolverLine($medicine, $variation, $box->fresh(), '1'),
    ]);

    // No price of their own: 10 x and 100 x the tablet.
    expect($quote()[0])->toMatchArray(['unit_price' => '50.00', 'source' => 'base'])
        ->and($quote()[1])->toMatchArray(['unit_price' => '500.00', 'source' => 'base']);

    // Their own prices, a little under the multiples.
    $strip->update(['selling_price' => 45]);
    $box->update(['selling_price' => 420]);
    expect($quote()[0])->toMatchArray(['unit_price' => '45.00', 'source' => 'unit'])
        ->and($quote()[1])->toMatchArray(['unit_price' => '420.00', 'source' => 'unit']);
});

it('compares a rule with the crate\'s own price, the shop\'s price for the crate being its own price here', function () {
    $variation = $this->soda->defaultVariation;
    $line = fn () => [resolverLine($this->soda, $variation, $this->crate->fresh(), '1')];

    // 100 a bottle x 24 = 2,400: above the crate's own 2,280, which stands.
    $dear = PricingRule::create(['name' => '100 each', 'type' => PricingType::BULK, 'product_id' => $this->soda->id, 'price' => 100, 'min_quantity' => 24, 'is_active' => true, 'priority' => 0]);
    expect($this->resolver->quote($this->shop, null, $line())[0])->toMatchArray(['unit_price' => '2280.00', 'source' => 'unit']);

    // A rule giving about 2,200 for 24 lowers the crate to it. A rule's price is per base unit, to the cent, so 2,200 / 24
    // is 91.67 a bottle and the crate 2,200.08: the stage's "2,200" can't be named exactly.
    $dear->update(['is_active' => false]);
    PricingRule::create(['name' => '2200 a crate', 'type' => PricingType::BULK, 'product_id' => $this->soda->id, 'price' => '91.67', 'min_quantity' => 24, 'is_active' => true, 'priority' => 0]);
    expect($this->resolver->quote($this->shop, null, $line())[0])->toMatchArray(['unit_price' => '2200.08', 'source' => 'rule']);

    // The shop's price for the crate (2,150) is the crate's price in the comparison, and it is lower still.
    ShopUnitPrice::create(['shop_id' => $this->shop->id, 'unit_id' => $this->crate->id, 'selling_price' => 2150]);
    expect($this->resolver->quote($this->shop, null, $line())[0])->toMatchArray(['unit_price' => '2150.00', 'source' => 'shop']);
});

it('quotes a line with no unit as unpriced instead of failing, and leaves other lines alone', function () {
    // A variation never copied into units (the catalogue copy hasn't run): no base unit to price.
    $bare = Product::factory()->create(['shop_id' => $this->shop->id, 'selling_price' => 50, 'stock_quantity' => 0, 'has_variations' => false]);
    $bare->defaultVariation->units()->delete();
    $bareVariation = $bare->defaultVariation()->first();
    expect($bareVariation->baseUnit)->toBeNull();

    $quotes = $this->resolver->quote($this->shop, null, [
        ['product_id' => $bare->id, 'variation_id' => $bareVariation->id, 'unit' => null, 'base_quantity' => '2.000'],
        resolverLine($this->soda, $this->soda->defaultVariation, $this->bottle->fresh(), '1'),
    ]);

    expect($quotes[0])->toBe(['unit_price' => null, 'source' => null, 'base_price' => null, 'rule_id' => null])
        ->and($quotes[1])->toMatchArray(['unit_price' => '100.00', 'source' => 'unit']);
});
