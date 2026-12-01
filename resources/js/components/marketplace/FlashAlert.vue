<script setup lang="ts">
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import type { FlashMessages } from '@/types';

const page = usePage<{ flash?: Partial<FlashMessages> }>();

const successMessage = computed(() => page.props.flash?.success ?? null);
const errorMessage = computed(() => page.props.flash?.error ?? null);
const warningMessage = computed(() => page.props.flash?.warning ?? null);
const hasFlash = computed(() => Boolean(successMessage.value || errorMessage.value || warningMessage.value));
</script>

<template>
    <div v-if="hasFlash" class="space-y-3 mb-6">
        <div
            v-if="successMessage"
            role="status"
            class="rounded-2xl bg-[#00EFA5]/10 border border-[#00EFA5]/30 p-4 text-xs font-semibold text-[#00EFA5] flex items-center gap-2"
        >
            <span>✓ {{ successMessage }}</span>
        </div>
        <div
            v-if="warningMessage"
            role="status"
            class="rounded-2xl bg-amber-500/10 border border-amber-500/30 p-4 text-xs font-semibold text-amber-300 flex items-center gap-2"
        >
            <span>! {{ warningMessage }}</span>
        </div>
        <div
            v-if="errorMessage"
            role="alert"
            class="rounded-2xl bg-red-500/10 border border-red-500/30 p-4 text-xs font-semibold text-red-300 flex items-center gap-2"
        >
            <span>⚠ {{ errorMessage }}</span>
        </div>
    </div>
</template>
