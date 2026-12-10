<?php

namespace App\Support\Pricing;

use App\Models\Product;
use App\Models\Shop;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The price a simple product sells for at a shop, one unit at a time (stage 11b): the figure the flat API's product
 * responses send as `selling_price`, so the app shows what the till will charge for a single unit.
 *
 * It is PriceResolver's quote for one base unit, so a rule whose threshold a single unit reaches applies here too. A
 * product with variations keeps its own prices on each variation row, and a product whose unit has no price at all
 * keeps the product's stored price. The quote is one call for the whole list, so a page costs the same queries as
 * one product.
 */
final class SingleUnitPrices
{
    public function __construct(private readonly PriceResolver $resolver) {}

    /**
     * The shop the request prices for: its `shop_id` when it names one the viewer can reach, else the viewer's own shop,
     * else the first shop they can see. Null when there is none.
     */
    public static function shopFor(Request $request): ?Shop
    {
        $user = $request->user();
        if ($user === null) {
            return null;
        }

        $requested = $request->integer('shop_id');
        if ($requested > 0 && $user->canAccessShop($requested)) {
            return Shop::query()->find($requested);
        }

        if ($user->shop_id !== null && $user->canAccessShop((int) $user->shop_id)) {
            return Shop::query()->find($user->shop_id);
        }

        return Shop::query()->visibleTo($user)->orderBy('id')->first();
    }

    /**
     * Sets `selling_price` on each simple product in memory (never saved), to its single-unit price at $shop. Products need
     * `defaultVariation.baseUnit` loaded.
     *
     * @param  Collection<int, Product>|iterable<int, Product>  $products
     */
    public function apply(Shop $shop, iterable $products): void
    {
        $simple = collect($products)->filter(fn (Product $product): bool => ! $product->has_variations && $product->defaultVariation?->baseUnit !== null)->values();

        if ($simple->isEmpty()) {
            return;
        }

        $lines = $simple->map(fn (Product $product): array => [
            'product_id' => $product->id,
            'variation_id' => $product->defaultVariation->id,
            'unit' => $product->defaultVariation->baseUnit,
            'base_quantity' => '1',
        ])->all();

        $quotes = $this->resolver->quote($shop, null, $lines);

        foreach ($simple as $index => $product) {
            $price = $quotes[$index]['unit_price'] ?? null;

            if ($price !== null) {
                $product->setAttribute('selling_price', $price);
            }
        }
    }
}
