<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductPresentation;
use Exception;

class HalfAndHalfService
{
    public const MODE_WHOLE = 'whole';

    public const MODE_HALF_HALF = 'half_half';

    /**
     * Resolve half-and-half pricing and snapshots from the primary presentation + second flavor.
     *
     * @return array{
     *   half_mode: string,
     *   half_a_product_id: ?int,
     *   half_b_product_id: ?int,
     *   half_a_name: ?string,
     *   half_b_name: ?string,
     *   half_a_unit_price: ?float,
     *   half_b_unit_price: ?float,
     *   unit_price: float,
     *   product_name: string,
     *   half_b_product: ?Product,
     *   expected_catalog_price: float
     * }
     */
    public function resolve(ProductPresentation $presentationA, array $data): array
    {
        $productA = $presentationA->product;
        if (! $productA) {
            throw new Exception('La presentación no tiene producto.');
        }

        $mode = strtolower(trim((string) ($data['half_mode'] ?? self::MODE_WHOLE)));
        if ($mode === '' || $mode === 'entera' || $mode === 'whole') {
            $mode = self::MODE_WHOLE;
        }
        if (in_array($mode, ['half', 'half_half', 'mitad', 'mitad_mitad'], true)) {
            $mode = self::MODE_HALF_HALF;
        }

        $priceA = round((float) $presentationA->sale_price, 2);
        $nameA = (string) ($productA->name ?: 'Producto');

        if ($mode !== self::MODE_HALF_HALF) {
            return [
                'half_mode' => self::MODE_WHOLE,
                'half_a_product_id' => null,
                'half_b_product_id' => null,
                'half_a_name' => null,
                'half_b_name' => null,
                'half_a_unit_price' => null,
                'half_b_unit_price' => null,
                'unit_price' => $priceA,
                'product_name' => $nameA,
                'half_b_product' => null,
                'expected_catalog_price' => $priceA,
            ];
        }

        $category = $productA->category;
        if (! $category || ! $category->allows_half_and_half) {
            throw new Exception('Esta categoría no permite pizzas mitad y mitad.');
        }

        $halfBProductId = (int) ($data['half_b_product_id'] ?? 0);
        if ($halfBProductId <= 0) {
            throw new Exception('Debe elegir el segundo sabor para mitad y mitad.');
        }

        $productB = Product::with(['presentations', 'category'])->find($halfBProductId);
        if (! $productB || (int) $productB->place_id !== (int) $productA->place_id) {
            throw new Exception('El segundo sabor no pertenece a esta sede.');
        }
        if (($productB->status ?? 'activo') !== 'activo') {
            throw new Exception('El segundo sabor no está activo.');
        }
        if ((int) $productB->product_category_id !== (int) $productA->product_category_id) {
            throw new Exception('Las mitades deben ser de la misma categoría.');
        }

        $presentationB = $productB->presentations
            ->first(fn ($row) => ($row->status ?? 'activo') === 'activo' && $row->is_default)
            ?: $productB->presentations->first(fn ($row) => ($row->status ?? 'activo') === 'activo');

        if (! $presentationB) {
            throw new Exception('El segundo sabor no tiene presentación activa.');
        }

        $priceB = round((float) $presentationB->sale_price, 2);
        $nameB = (string) ($productB->name ?: 'Producto');
        $unitPrice = round(max($priceA, $priceB), 2);
        $displayName = '1/2 '.$nameA.' + 1/2 '.$nameB;

        return [
            'half_mode' => self::MODE_HALF_HALF,
            'half_a_product_id' => (int) $productA->id,
            'half_b_product_id' => (int) $productB->id,
            'half_a_name' => mb_substr($nameA, 0, 180),
            'half_b_name' => mb_substr($nameB, 0, 180),
            'half_a_unit_price' => $priceA,
            'half_b_unit_price' => $priceB,
            'unit_price' => $unitPrice,
            'product_name' => mb_substr($displayName, 0, 180),
            'half_b_product' => $productB,
            'expected_catalog_price' => $unitPrice,
        ];
    }

    public static function isHalfHalf(?string $mode): bool
    {
        return strtolower((string) $mode) === self::MODE_HALF_HALF;
    }

    public static function displayName(?string $halfMode, ?string $halfAName, ?string $halfBName, ?string $fallback): string
    {
        if (self::isHalfHalf($halfMode) && $halfAName && $halfBName) {
            return '1/2 '.$halfAName.' + 1/2 '.$halfBName;
        }

        return (string) ($fallback ?: 'Producto');
    }
}
