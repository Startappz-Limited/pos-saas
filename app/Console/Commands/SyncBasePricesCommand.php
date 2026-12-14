<?php

namespace App\Console\Commands;

use App\Console\Concerns\RunsForBusiness;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ProductVariation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Brings base units' prices back in step with what the product shows (stage 11b). Until stage 11b the product form
 * wrote a simple product's price to `products` only, and a base unit's price was copied once, when it was made; the
 * till's quote reads the base unit, so a product repriced since then would sell at its old price. For a product without
 * variations the product's price is the one the owner sees and edits: it is copied to its default variation and that
 * variation's base unit. For a product with variations, each variation's price is copied to its base unit.
 *
 * A dry run unless `--apply`; a second `--apply` changes nothing. Only selling and wholesale prices are touched.
 */
class SyncBasePricesCommand extends Command
{
    use RunsForBusiness;

    protected $signature = 'catalogue:sync-base-prices
        {--apply : Write the prices (a dry run otherwise)}';

    protected $description = 'Copy each product\'s price to its base unit where they differ (stage 11b)';

    protected function supportsAllBusinesses(): bool
    {
        return true;
    }

    public function handleForBusiness(): int
    {
        $apply = (bool) $this->option('apply');
        $rows = [];

        ProductVariation::query()->withoutGlobalScope(ProductVariation::HIDE_DEFAULT)
            ->with(['product', 'baseUnit'])
            ->orderBy('id')
            ->chunkById(500, function ($variations) use ($apply, &$rows): void {
                foreach ($variations as $variation) {
                    $product = $variation->product;
                    if ($product === null || $variation->baseUnit === null) {
                        continue;
                    }

                    // The prices the base unit should carry: the product's for a simple product, else the variation's.
                    $simple = $variation->is_default && ! $product->has_variations;
                    $selling = $simple && $product->selling_price !== null ? (string) $product->selling_price : $variation->selling_price;
                    $wholesale = $simple ? $product->wholesale_price : $variation->wholesale_price;

                    $variationDiffers = $simple && (self::differs($variation->selling_price, $selling) || self::differs($variation->wholesale_price, $wholesale));
                    $baseDiffers = self::differs($variation->baseUnit->selling_price, $selling) || self::differs($variation->baseUnit->wholesale_price, $wholesale);

                    if (! $variationDiffers && ! $baseDiffers) {
                        continue;
                    }

                    $rows[] = [
                        $product->name.($simple ? '' : ' · '.$variation->name),
                        self::show($variation->baseUnit->selling_price),
                        self::show($selling),
                        self::show($variation->baseUnit->wholesale_price),
                        self::show($wholesale),
                    ];

                    if ($apply) {
                        DB::transaction(function () use ($variation, $variationDiffers, $selling, $wholesale): void {
                            if ($variationDiffers) {
                                // Saved quietly: the variation's own hook would copy it down too, but the base unit is
                                // written below either way, so a base unit that differs on its own is fixed as well.
                                ProductVariation::withoutEvents(fn () => $variation->update(['selling_price' => $selling, 'wholesale_price' => $wholesale]));
                            }

                            ProductUnit::query()->whereKey($variation->baseUnit->id)->update(['selling_price' => $selling, 'wholesale_price' => $wholesale, 'updated_at' => now()]);
                        });
                    }
                }
            });

        if ($rows === []) {
            $this->info('Every base unit already carries its product\'s price.');

            return self::SUCCESS;
        }

        $this->table(['Product', 'Base unit price', 'Product price', 'Base unit wholesale', 'Product wholesale'], $rows);
        $this->info(($apply ? 'Updated ' : 'Would update ').count($rows).' base unit(s).');
        if (! $apply) {
            $this->info('Dry run: nothing was changed. Run again with --apply.');
        }

        return self::SUCCESS;
    }

    private static function differs(mixed $current, mixed $wanted): bool
    {
        if ($current === null || $wanted === null) {
            return $current !== $wanted;
        }

        return bccomp((string) $current, (string) $wanted, 2) !== 0;
    }

    private static function show(mixed $price): string
    {
        return $price === null ? '—' : number_format((float) $price, 2, '.', '');
    }
}
