<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Place;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductPresentation;
use App\Models\Tax;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeds Chimpas Pizza menu from legacy tipoproducto/producto dump.
 *
 *   php artisan db:seed --class=Database\\Seeders\\ChimpasCatalogSeeder --force
 */
class ChimpasCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::query()->where('name', 'Chimpas Pizza')->first();
        if (! $company) {
            $this->command?->error('No existe Chimpas Pizza. Corre primero ChimpasBootstrapSeeder.');

            return;
        }

        $place = Place::query()->where('company_id', $company->id)->orderBy('id')->first();
        if (! $place) {
            $this->command?->error('Chimpas Pizza no tiene sedes.');

            return;
        }

        $tax = Tax::query()->where('code', 'IVA_19')->first()
            ?: Tax::query()->where('status', 'activo')->orderBy('sort_order')->first();

        $catalog = require __DIR__.'/data/chimpas_catalog.php';

        DB::transaction(function () use ($place, $tax, $catalog) {
            $categories = ProductCategory::query()
                ->where('place_id', $place->id)
                ->get()
                ->keyBy('name');

            $legacyToCategoryId = [];
            foreach ($catalog['categories'] as $row) {
                $category = $categories->get($row['name']);
                if ($category) {
                    $legacyToCategoryId[(int) $row['legacy_id']] = (int) $category->id;
                }
            }

            foreach ($catalog['products'] as $row) {
                $categoryId = $legacyToCategoryId[(int) $row['legacy_category_id']] ?? null;
                if (! $categoryId) {
                    continue;
                }

                $sku = 'CHI-'.$row['legacy_id'];
                $product = Product::query()->updateOrCreate(
                    [
                        'place_id' => $place->id,
                        'sku' => $sku,
                    ],
                    [
                        'product_category_id' => $categoryId,
                        'name' => $row['name'],
                        'barcode' => null,
                        'base_unit_name' => 'und',
                        'inventory_mode' => Product::INVENTORY_NONE,
                        'min_stock' => 0,
                        'status' => 'activo',
                    ]
                );

                ProductPresentation::query()->updateOrCreate(
                    [
                        'product_id' => $product->id,
                        'name' => 'Unidad',
                    ],
                    [
                        'factor' => 1,
                        'sale_price' => (float) $row['price'],
                        'tax_id' => $tax?->id,
                        'tax_rate' => $tax ? (float) $tax->rate : 0,
                        'is_default' => true,
                        'status' => 'activo',
                    ]
                );
            }
        });

        $this->command?->info("Catálogo Chimpas cargado en sede {$place->name} (#{$place->id}).");
    }
}
