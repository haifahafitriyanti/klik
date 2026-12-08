<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Laptop, TriangleAlert } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import type { ModerationListingItem } from '@/pages/admin/Moderation.vue';
import { hide } from '@/routes/admin/moderation';

interface ReasonOption {
    code: string;
    label: string;
    example: string;
}

const NOTE_MAX_LENGTH = 1000;

const props = defineProps<{
    open: boolean;
    listing: ModerationListingItem | null;
    reasonOptions: ReasonOption[];
}>();

const emit = defineEmits<{
    (e: 'update:open', value: boolean): void;
    (e: 'hidden'): void;
}>();

const form = useForm({
    kode_alasan: '',
    catatan: '',
});

const selectedReason = computed(
    () =>
        props.reasonOptions.find(
            (option) => option.code === form.kode_alasan
        ) ?? null
);

const canSubmit = computed(
    () =>
        props.listing !== null &&
        form.kode_alasan !== '' &&
        !form.processing &&
        form.catatan.length <= NOTE_MAX_LENGTH
);

const formatCurrency = (value: number) =>
    `Rp${new Intl.NumberFormat('id-ID').format(value)}`;

const resetForm = () => {
    form.reset();
    form.clearErrors();
    domainError.value = null;
};

const domainError = ref<string | null>(null);

watch(
    () => props.listing?.id,
    () => resetForm()
);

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
    if (!canSubmit.value || !props.listing) {
        return;
    }

    domainError.value = null;

    form.post(hide.url(props.listing.id), {
        preserveScroll: true,
        onSuccess: (page) => {
            const flash = (
                page.props as {
                    flash?: { success?: string | null; error?: string | null };
                }
            ).flash;

            if (flash?.success && !flash?.error) {
                resetForm();
                emit('update:open', false);
                emit('hidden');
            } else {
                domainError.value = flash?.error ?? 'Terjadi kesalahan. Silakan coba lagi.';
            }
        },
    });
};
</script>

<template>
    <Dialog :open="open" @update:open="handleOpenChange">
        <DialogContent
            class="max-h-[90vh] overflow-y-auto border-[#293443] bg-[#141D2A] text-white sm:max-w-xl"
            :show-close-button="!form.processing"
            @interact-outside="(event) => form.processing && event.preventDefault()"
            @escape-key-down="(event) => form.processing && event.preventDefault()"
        >
            <DialogHeader>
                <DialogTitle class="text-lg font-extrabold text-white">
                    Sembunyikan Listing
                </DialogTitle>
                <DialogDescription class="text-xs text-[#A7B1C0]">
                    Pilih alasan moderasi resmi. Tindakan ini dicatat atas nama akun admin Anda.
                </DialogDescription>
            </DialogHeader>

            <form v-if="listing" class="space-y-4" @submit.prevent="submit">
                <!-- Target listing -->
                <div class="flex items-center gap-3 rounded-2xl border border-[#293443] bg-[#0B1019] p-3">
                    <div class="flex h-14 w-14 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-[#293443] bg-[#141D2A]">
                        <img
                            v-if="listing.thumbnail_url"
                            :src="listing.thumbnail_url"
                            :alt="listing.judul"
                            class="h-full w-full object-cover"
                        />
                        <Laptop v-else class="h-5 w-5 text-[#A7B1C0]/60" />
                    </div>
                    <div class="min-w-0 space-y-0.5 text-xs">
                        <p class="truncate font-bold text-white">{{ listing.judul }}</p>
                        <p class="font-mono font-bold text-[#00EFA5]">
                            {{ formatCurrency(listing.harga) }}
                        </p>
                        <p class="truncate text-[#A7B1C0]">
                            Penjual: {{ listing.seller.name }}
                        </p>
                        <p class="text-[11px] uppercase text-[#A7B1C0]">
                            Listing: {{ listing.status }}
                            <span v-if="listing.lapak"> • Lapak: {{ listing.lapak.status }}</span>
                        </p>
                    </div>
                </div>

                <!-- Alasan -->
                <div class="space-y-1.5">
                    <label for="hide-kode-alasan" class="block text-xs font-semibold text-white">
                        Alasan moderasi <span class="text-red-400">*</span>
                    </label>
                    <select
                        id="hide-kode-alasan"
                        v-model="form.kode_alasan"
                        :disabled="form.processing"
                        required
                        class="w-full rounded-xl border border-[#293443] bg-[#0B1019] px-3 py-2 text-xs text-white focus:border-[#00EFA5] focus:outline-none disabled:opacity-60"
                    >
                        <option value="" disabled>Pilih alasan moderasi...</option>
                        <option
                            v-for="option in reasonOptions"
                            :key="option.code"
                            :value="option.code"
                        >
                            {{ option.code }} — {{ option.label }}
                        </option>
                    </select>
                    <p v-if="selectedReason" class="text-[11px] text-[#A7B1C0]">
                        Contoh: {{ selectedReason.example }}
                    </p>
                    <p v-if="form.errors.kode_alasan" class="text-[11px] font-semibold text-red-400" role="alert">
                        {{ form.errors.kode_alasan }}
                    </p>
                </div>

                <!-- Catatan -->
                <div class="space-y-1.5">
                    <label for="hide-catatan" class="block text-xs font-semibold text-white">
                        Catatan tambahan <span class="font-normal text-[#A7B1C0]">(opsional)</span>
                    </label>
                    <textarea
                        id="hide-catatan"
                        v-model="form.catatan"
                        :disabled="form.processing"
                        rows="3"
                        :maxlength="NOTE_MAX_LENGTH + 200"
                        placeholder="Jelaskan detail temuan agar penjual dapat memperbaiki listing..."
                        class="w-full resize-y rounded-xl border border-[#293443] bg-[#0B1019] px-3 py-2 text-xs text-white placeholder:text-[#A7B1C0]/60 focus:border-[#00EFA5] focus:outline-none disabled:opacity-60"
                    />
                    <div class="flex items-center justify-between text-[11px]">
                        <p v-if="form.errors.catatan" class="font-semibold text-red-400" role="alert">
                            {{ form.errors.catatan }}
                        </p>
                        <span v-else />
                        <span
                            :class="form.catatan.length > NOTE_MAX_LENGTH ? 'font-bold text-red-400' : 'text-[#A7B1C0]'"
                        >
                            {{ form.catatan.length }}/{{ NOTE_MAX_LENGTH }}
                        </span>
                    </div>
                </div>

                <!-- Dampak -->
                <div class="flex gap-2.5 rounded-2xl border border-amber-500/30 bg-amber-500/10 p-3 text-xs text-amber-100">
                    <TriangleAlert class="mt-0.5 h-4 w-4 shrink-0 text-amber-300" />
                    <p>
                        Listing akan disembunyikan dari katalog publik dan masa sewa lapak akan dijeda.
                        Penjual tetap dapat memperbaiki listing selama masa moderasi.
                    </p>
                </div>

                <!-- Domain error dari server -->
                <p
                    v-if="domainError"
                    class="rounded-xl border border-red-500/30 bg-red-500/10 p-2.5 text-[11px] font-semibold text-red-300"
                    role="alert"
                >
                    {{ domainError }}
                </p>

                <DialogFooter class="gap-2 sm:gap-2">
                    <button
                        type="button"
                        :disabled="form.processing"
                        class="rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs font-semibold text-white hover:bg-white/5 disabled:opacity-60 cursor-pointer"
                        @click="handleOpenChange(false)"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        :disabled="!canSubmit"
                        class="inline-flex items-center justify-center gap-2 rounded-xl bg-red-500 px-4 py-2 text-xs font-bold text-white hover:bg-red-600 disabled:cursor-not-allowed disabled:opacity-50 cursor-pointer"
                    >
                        <Spinner v-if="form.processing" class="h-3.5 w-3.5" />
                        <span>{{ form.processing ? 'Menyembunyikan...' : 'Sembunyikan Listing' }}</span>
                    </button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
