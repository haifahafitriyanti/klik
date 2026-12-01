<script setup lang="ts">
import { computed } from 'vue';
import {
    evaluateCategoryCompatibility,
    type BrandOptionItem,
    type CategoryOptionItem,
    type LaptopCategorySpecs,
} from '@/lib/categoryCompatibility';

interface Props {
    specs: LaptopCategorySpecs;
    categories: CategoryOptionItem[];
    brands: BrandOptionItem[];
}

const props = defineProps<Props>();

const emit = defineEmits<{
    select: [categoryId: number];
}>();

const evaluation = computed(() =>
    evaluateCategoryCompatibility(props.specs, props.categories, props.brands),
);

const shouldShowMismatchWarning = computed(
    () => evaluation.value.isEvaluable && !evaluation.value.isCompatible && evaluation.value.recommendedCategoryId !== null,
);

const shouldShowInitialSuggestion = computed(
    () =>
        evaluation.value.isEvaluable &&
        (props.specs.category_id === null || props.specs.category_id === undefined || props.specs.category_id === '') &&
        evaluation.value.recommendedCategoryId !== null,
);
</script>

<template>
    <div v-if="shouldShowMismatchWarning || shouldShowInitialSuggestion" class="mt-2.5">
        <div
            v-if="shouldShowMismatchWarning"
            role="status"
            class="rounded-2xl border border-amber-500/35 bg-amber-500/10 p-3.5 text-xs text-amber-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3"
        >
            <div class="space-y-0.5 leading-relaxed">
                <p class="font-bold text-amber-300">Peringatan Kesesuaian Kategori (FR-31)</p>
                <p>{{ evaluation.warning }}</p>
            </div>
            <button
                type="button"
                @click="emit('select', evaluation.recommendedCategoryId!)"
                class="shrink-0 rounded-xl border border-amber-400/50 bg-amber-500/20 px-3 py-1.5 text-[11px] font-bold text-amber-200 transition hover:bg-amber-500/30"
            >
                Gunakan {{ evaluation.recommendedCategoryName }}
            </button>
        </div>

        <div
            v-else-if="shouldShowInitialSuggestion"
            role="status"
            class="rounded-2xl border border-[#00EFA5]/30 bg-[#00EFA5]/10 p-3 text-xs text-[#D3DCE6] flex flex-col sm:flex-row sm:items-center justify-between gap-3"
        >
            <p class="leading-relaxed">
                Saran kategori berdasarkan spesifikasi: <strong class="text-[#00EFA5]">{{ evaluation.recommendedCategoryName }}</strong> ({{ evaluation.reason }}).
            </p>
            <button
                type="button"
                @click="emit('select', evaluation.recommendedCategoryId!)"
                class="shrink-0 rounded-xl bg-[#00EFA5]/20 border border-[#00EFA5]/40 px-3 py-1.5 text-[11px] font-bold text-[#00EFA5] transition hover:bg-[#00EFA5]/30"
            >
                Pilih {{ evaluation.recommendedCategoryName }}
            </button>
        </div>
    </div>
</template>
