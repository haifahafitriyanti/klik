<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Flag } from '@lucide/vue';
import { computed } from 'vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { report as catalogReport } from '@/routes/catalog';
import type { FlashMessages, MarketplaceReportReasonOption } from '@/types';

const props = defineProps<{
    open: boolean;
    listingId: number;
    listingTitle: string;
    reasonOptions: MarketplaceReportReasonOption[];
    noteMaxLength: number;
}>();

const emit = defineEmits<{
    (e: 'update:open', value: boolean): void;
}>();

const form = useForm({
    alasan: '',
    catatan: '',
});

const canSubmit = computed(
    () =>
        form.alasan !== '' &&
        !form.processing &&
        form.catatan.length <= props.noteMaxLength,
);

const resetForm = () => {
    form.reset();
    form.clearErrors();
};

const handleOpenChange = (value: boolean) => {
    if (!value && form.processing) {
        return;
    }

    if (!value) {
        resetForm();
    }

    emit('update:open', value);
};

const submit = () => {
    if (!canSubmit.value) {
        return;
    }

    form.post(catalogReport.url(props.listingId), {
        preserveScroll: true,
        onSuccess: (page) => {
            const flash = (page.props as { flash?: Partial<FlashMessages> }).flash;

            // Tutup dialog hanya jika server benar-benar menyimpan laporan.
            if (flash?.success) {
                resetForm();
                emit('update:open', false);
            }
        },
    });
};
</script>

<template>
    <Dialog :open="open" @update:open="handleOpenChange">
        <DialogContent
            class="max-h-[90vh] overflow-y-auto border-white/10 bg-[#0E1522] text-white sm:max-w-lg"
            :show-close-button="!form.processing"
            @interact-outside="(event) => form.processing && event.preventDefault()"
            @escape-key-down="(event) => form.processing && event.preventDefault()"
        >
            <DialogHeader>
                <DialogTitle class="flex items-center gap-2 text-lg font-extrabold text-white">
                    <Flag class="h-5 w-5 text-amber-300" />
                    Laporkan Listing
                </DialogTitle>
                <DialogDescription class="text-xs text-[#A4AEBB]">
                    Laporan untuk "{{ listingTitle }}" akan ditinjau oleh admin KLiK. Listing tidak otomatis disembunyikan.
                </DialogDescription>
            </DialogHeader>

            <form class="space-y-4" @submit.prevent="submit">
                <fieldset class="space-y-2" :disabled="form.processing">
                    <legend class="mb-1.5 block text-xs font-semibold text-white">
                        Alasan laporan <span class="text-red-400">*</span>
                    </legend>
                    <label
                        v-for="option in reasonOptions"
                        :key="option.value"
                        class="flex cursor-pointer items-center gap-3 rounded-xl border px-3.5 py-3 text-sm transition has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-[#00EFA5]/60"
                        :class="form.alasan === option.value
                            ? 'border-[#00EFA5]/60 bg-[#00EFA5]/10 text-white'
                            : 'border-white/10 bg-white/5 text-[#D3D9E1] hover:border-white/25'"
                    >
                        <input
                            v-model="form.alasan"
                            type="radio"
                            name="alasan"
                            :value="option.value"
                            class="h-4 w-4 accent-[#00EFA5]"
                        />
                        <span>{{ option.label }}</span>
                    </label>
                    <p v-if="form.errors.alasan" class="text-[11px] font-semibold text-red-400" role="alert">
                        {{ form.errors.alasan }}
                    </p>
                </fieldset>

                <div class="space-y-1.5">
                    <label for="report-catatan" class="block text-xs font-semibold text-white">
                        Catatan tambahan <span class="font-normal text-[#A4AEBB]">(opsional)</span>
                    </label>
                    <textarea
                        id="report-catatan"
                        v-model="form.catatan"
                        :disabled="form.processing"
                        rows="3"
                        :maxlength="noteMaxLength + 200"
                        placeholder="Jelaskan hal yang perlu diperiksa admin..."
                        class="w-full resize-y rounded-xl border border-white/10 bg-[#060A12] px-3 py-2 text-sm text-white placeholder:text-[#A4AEBB]/60 focus:border-[#00EFA5] focus:outline-none disabled:opacity-60"
                    />
                    <div class="flex items-center justify-between gap-3 text-[11px]">
                        <p v-if="form.errors.catatan" class="font-semibold text-red-400" role="alert">
                            {{ form.errors.catatan }}
                        </p>
                        <span v-else />
                        <span :class="form.catatan.length > noteMaxLength ? 'font-bold text-red-400' : 'text-[#A4AEBB]'">
                            {{ form.catatan.length }}/{{ noteMaxLength }}
                        </span>
                    </div>
                </div>

                <DialogFooter class="gap-2 sm:gap-2">
                    <button
                        type="button"
                        :disabled="form.processing"
                        class="cursor-pointer rounded-xl border border-white/10 bg-white/5 px-4 py-2.5 text-xs font-semibold text-white hover:bg-white/10 disabled:opacity-60"
                        @click="handleOpenChange(false)"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        :disabled="!canSubmit"
                        class="inline-flex cursor-pointer items-center justify-center gap-2 rounded-xl bg-amber-400 px-4 py-2.5 text-xs font-bold text-[#0B101A] hover:bg-amber-300 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        <Spinner v-if="form.processing" class="h-3.5 w-3.5" />
                        <span>{{ form.processing ? 'Mengirim laporan...' : 'Kirim Laporan' }}</span>
                    </button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
