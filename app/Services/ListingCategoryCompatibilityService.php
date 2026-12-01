<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;

class ListingCategoryCompatibilityService
{
    public const ULTRABOOK_MAX_WEIGHT_KG = 1.5;

    /**
     * Evaluasi kategori laptop yang paling sesuai berdasarkan spesifikasi dan urutan prioritas PRD 9.2 (FR-31).
     *
     * Prioritas:
     * 1. MacBook: merek Apple
     * 2. Laptop Gaming: memiliki GPU dedicated
     * 3. Laptop 2-in-1: tipe 2-in-1
     * 4. Ultrabook: berat di bawah 1,5 kg (< 1.5)
     * 5. Laptop Standar: tidak memenuhi kriteria sebelumnya
     *
     * @param  array{
     *     category_id?: int|string|null,
     *     brand_id?: int|string|null,
     *     brand_name?: string|null,
     *     gpu_dedicated?: bool|int|string|null,
     *     tipe_2in1?: bool|int|string|null,
     *     berat_kg?: float|int|string|null
     * }  $specs
     * @param  iterable<Category>|null  $categories
     * @return array{
     *     is_evaluable: bool,
     *     is_compatible: bool,
     *     recommended_category_id: int|null,
     *     recommended_category_name: string|null,
     *     reason: string|null,
     *     warning: string|null
     * }
     */
    public function evaluate(array $specs, ?iterable $categories = null): array
    {
        $selectedCategoryId = isset($specs['category_id']) && is_numeric($specs['category_id'])
            ? (int) $specs['category_id']
            : null;

        $brandName = $this->resolveBrandName($specs);
        $gpuDedicated = filter_var($specs['gpu_dedicated'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $tipe2in1 = filter_var($specs['tipe_2in1'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $beratKg = $this->resolveWeight($specs['berat_kg'] ?? null);

        $hasAnySignal = $brandName !== null || $gpuDedicated || $tipe2in1 || $beratKg !== null;
        if (! $hasAnySignal) {
            return [
                'is_evaluable' => false,
                'is_compatible' => true,
                'recommended_category_id' => null,
                'recommended_category_name' => null,
                'reason' => null,
                'warning' => null,
            ];
        }

        [$targetName, $reason] = $this->determineTargetCategory($brandName, $gpuDedicated, $tipe2in1, $beratKg);

        $categoryList = $categories !== null
            ? collect($categories)->sortBy('prioritas')->values()
            : Category::query()->orderBy('prioritas')->get(['id', 'nama', 'prioritas']);

        /** @var Category|null $recommended */
        $recommended = $categoryList->first(
            fn (Category $cat): bool => strcasecmp(trim($cat->nama), $targetName) === 0
        );

        if (! $recommended instanceof Category) {
            return [
                'is_evaluable' => false,
                'is_compatible' => true,
                'recommended_category_id' => null,
                'recommended_category_name' => null,
                'reason' => null,
                'warning' => null,
            ];
        }

        $isCompatible = $selectedCategoryId === null || $selectedCategoryId === (int) $recommended->id;
        $warning = $isCompatible
            ? null
            : "Spesifikasi ini lebih sesuai dengan kategori {$recommended->nama} ({$reason}).";

        return [
            'is_evaluable' => true,
            'is_compatible' => $isCompatible,
            'recommended_category_id' => (int) $recommended->id,
            'recommended_category_name' => $recommended->nama,
            'reason' => $reason,
            'warning' => $warning,
        ];
    }

    /**
     * @param  array<string, mixed>  $specs
     */
    private function resolveBrandName(array $specs): ?string
    {
        if (isset($specs['brand_name']) && is_string($specs['brand_name']) && trim($specs['brand_name']) !== '') {
            return trim($specs['brand_name']);
        }

        if (isset($specs['brand_id']) && is_numeric($specs['brand_id'])) {
            $brand = Brand::query()->where('id', (int) $specs['brand_id'])->first(['nama']);

            return $brand instanceof Brand ? trim($brand->nama) : null;
        }

        return null;
    }

    private function resolveWeight(mixed $rawWeight): ?float
    {
        if ($rawWeight === null || $rawWeight === '' || ! is_numeric($rawWeight)) {
            return null;
        }

        $weight = (float) $rawWeight;

        return $weight > 0 ? $weight : null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function determineTargetCategory(?string $brandName, bool $gpuDedicated, bool $tipe2in1, ?float $beratKg): array
    {
        if ($brandName !== null && strcasecmp($brandName, 'Apple') === 0) {
            return ['MacBook', 'merek Apple memiliki prioritas utama kategori MacBook'];
        }

        if ($gpuDedicated) {
            return ['Laptop Gaming', 'memiliki kartu grafis dedicated'];
        }

        if ($tipe2in1) {
            return ['Laptop 2-in-1', 'bertipe 2-in-1 (layar sentuh / engsel 360°)'];
        }

        if ($beratKg !== null && $beratKg < self::ULTRABOOK_MAX_WEIGHT_KG) {
            return ['Ultrabook', 'bobot unit di bawah 1,5 kg'];
        }

        return ['Laptop Standar', 'tidak memenuhi kriteria khusus MacBook, Gaming, 2-in-1, maupun Ultrabook (< 1,5 kg)'];
    }
}
