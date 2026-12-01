export interface CategoryOptionItem {
    id: number;
    nama: string;
    prioritas?: number;
}

export interface BrandOptionItem {
    id: number;
    nama: string;
}

export interface LaptopCategorySpecs {
    category_id: number | string | null | undefined;
    brand_id: number | string | null | undefined;
    gpu_dedicated: boolean;
    tipe_2in1: boolean;
    berat_kg: number | string | null | undefined;
}

export interface CategoryCompatibilityResult {
    isEvaluable: boolean;
    isCompatible: boolean;
    recommendedCategoryId: number | null;
    recommendedCategoryName: string | null;
    reason: string | null;
    warning: string | null;
}

export const ULTRABOOK_MAX_WEIGHT_KG = 1.5;

export function evaluateCategoryCompatibility(
    specs: LaptopCategorySpecs,
    categories: CategoryOptionItem[],
    brands: BrandOptionItem[],
): CategoryCompatibilityResult {
    const selectedCategoryId =
        specs.category_id !== null && specs.category_id !== undefined && specs.category_id !== ''
            ? Number(specs.category_id)
            : null;

    const selectedBrandId =
        specs.brand_id !== null && specs.brand_id !== undefined && specs.brand_id !== ''
            ? Number(specs.brand_id)
            : null;

    const matchedBrand = selectedBrandId !== null ? brands.find((b) => Number(b.id) === selectedBrandId) : null;
    const brandName = matchedBrand?.nama?.trim() || null;

    const gpuDedicated = Boolean(specs.gpu_dedicated);
    const tipe2in1 = Boolean(specs.tipe_2in1);

    const parsedWeight =
        specs.berat_kg !== null && specs.berat_kg !== undefined && specs.berat_kg !== ''
            ? Number(specs.berat_kg)
            : null;
    const beratKg = parsedWeight !== null && !Number.isNaN(parsedWeight) && parsedWeight > 0 ? parsedWeight : null;

    const hasAnySignal = brandName !== null || gpuDedicated || tipe2in1 || beratKg !== null;
    if (!hasAnySignal) {
        return {
            isEvaluable: false,
            isCompatible: true,
            recommendedCategoryId: null,
            recommendedCategoryName: null,
            reason: null,
            warning: null,
        };
    }

    let targetName = 'Laptop Standar';
    let reason = 'tidak memenuhi kriteria khusus MacBook, Gaming, 2-in-1, maupun Ultrabook (< 1,5 kg)';

    if (brandName !== null && brandName.toLowerCase() === 'apple') {
        targetName = 'MacBook';
        reason = 'merek Apple memiliki prioritas utama kategori MacBook';
    } else if (gpuDedicated) {
        targetName = 'Laptop Gaming';
        reason = 'memiliki kartu grafis dedicated';
    } else if (tipe2in1) {
        targetName = 'Laptop 2-in-1';
        reason = 'bertipe 2-in-1 (layar sentuh / engsel 360°)';
    } else if (beratKg !== null && beratKg < ULTRABOOK_MAX_WEIGHT_KG) {
        targetName = 'Ultrabook';
        reason = 'bobot unit di bawah 1,5 kg';
    }

    const sortedCategories = [...categories].sort((a, b) => (a.prioritas ?? 99) - (b.prioritas ?? 99));
    const recommended = sortedCategories.find((c) => c.nama.trim().toLowerCase() === targetName.toLowerCase());

    if (!recommended) {
        return {
            isEvaluable: false,
            isCompatible: true,
            recommendedCategoryId: null,
            recommendedCategoryName: null,
            reason: null,
            warning: null,
        };
    }

    const isCompatible = selectedCategoryId === null || selectedCategoryId === Number(recommended.id);
    const warning = isCompatible
        ? null
        : `Spesifikasi ini lebih sesuai dengan kategori ${recommended.nama} (${reason}).`;

    return {
        isEvaluable: true,
        isCompatible,
        recommendedCategoryId: Number(recommended.id),
        recommendedCategoryName: recommended.nama,
        reason,
        warning,
    };
}
