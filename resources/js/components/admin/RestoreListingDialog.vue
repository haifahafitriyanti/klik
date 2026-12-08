<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Laptop, RotateCcw } from '@lucide/vue';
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
import { restore } from '@/routes/admin/moderation';

const props = defineProps<{
    open: boolean;
    listing: ModerationListingItem | null;
}>();

const emit = defineEmits<{
    (e: 'update:open', value: boolean): void;
    (e: 'restored'): void;
}>();

const form = useForm({
    moderation_action_id: 0,
});

/** Siklus moderasi yang dikonfirmasi admin saat dialog dibuka; tidak diganti otomatis. */
const confirmedActionId = ref<number | null>(null);
const openedAt = ref(new Date());

const action = computed(() => props.listing?.open_moderation_action ?? null);

const canSubmit = computed(
    () =>
        props.listing !== null &&
        confirmedActionId.value !== null &&
        !form.processing
);

const remainingMs = computed(() => {
    const lapak = props.listing?.lapak;

    if (!lapak?.expires_at || !lapak.paused_at) {
        return null;
    }

    const diff =
        new Date(lapak.expires_at).getTime() -
        new Date(lapak.paused_at).getTime();

    return diff > 0 ? diff : null;
});

const remainingLabel = computed(() => {
    if (remainingMs.value === null) {
        return 'Tidak tersedia';
    }

    const totalMinutes = Math.floor(remainingMs.value / 60000);
    const days = Math.floor(totalMinutes / 1440);
    const hours = Math.floor((totalMinutes % 1440) / 60);
    const minutes = totalMinutes % 60;

    return `${days} hari ${hours} jam ${minutes} menit`;
});

const estimatedExpiry = computed(() =>
    remainingMs.value === null
        ? null
        : new Date(openedAt.value.getTime() + remainingMs.value).toISOString()
);

const formatDateTime = (iso: string | null | undefined) => {
    if (!iso) {
        return '-';
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    }).format(new Date(iso));
};

const formatCurrency = (value: number) =>
    `Rp${new Intl.NumberFormat('id-ID').format(value)}`;

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            confirmedActionId.value = action.value?.id ?? null;
            openedAt.value = new Date();
            form.clearErrors();
            domainError.value = null;
        }
    },
    { immediate: true }
);

const domainError = ref<string | null>(null);

const handleOpenChange = (value: boolean) => {
    if (!value && form.processing) {
        return;
    }

    if (!value) {
        form.clearErrors();
    }

    emit('update:open', value);
};

const submit = () => {
    if (!canSubmit.value || !props.listing || confirmedActionId.value === null) {
        return;
    }

    const actionId = confirmedActionId.value;

    form.transform(() => ({ moderation_action_id: actionId })).post(
        restore.url(props.listing.id),
        {
            preserveScroll: true,
            onSuccess: (page) => {
                const flash = (
                    page.props as {
                        flash?: { success?: string | null; error?: string | null };
                    }
                ).flash;

                if (flash?.success && !flash?.error) {
                    domainError.value = null;
                    emit('update:open', false);
                    emit('restored');
                } else {
                    domainError.value = flash?.error ?? 'Terjadi kesalahan. Silakan coba lagi.';
                }
            },
        }
    );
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
                    Pulihkan Listing
                </DialogTitle>
                <DialogDescription class="text-xs text-[#A7B1C0]">
                    Listing akan tampil kembali di katalog. Tindakan ini dicatat atas nama akun admin Anda.
                </DialogDescription>
            </DialogHeader>

            <form v-if="listing" class="space-y-4" @submit.prevent="submit">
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
                        <p class="font-mono font-bold text-[#00EFA5]">{{ formatCurrency(listing.harga) }}</p>
                        <p class="truncate text-[#A7B1C0]">Penjual: {{ listing.seller.name }}</p>
                    </div>
                </div>

                <div v-if="action" class="space-y-1 rounded-2xl border border-amber-500/30 bg-amber-500/10 p-3 text-xs">
                    <p class="font-bold text-amber-300">Alasan moderasi ({{ action.kode_alasan }})</p>
                    <p class="whitespace-pre-line text-amber-100">{{ action.alasan }}</p>
                    <p class="text-[11px] text-amber-200/70">
                        Disembunyikan pada {{ formatDateTime(action.hidden_at) }}
                    </p>
                </div>

                <div class="grid grid-cols-2 gap-y-1.5 rounded-2xl border border-[#293443] bg-[#0B1019] p-3 text-xs text-[#A7B1C0]">
                    <span>Sisa masa sewa (dibekukan)</span>
                    <span class="font-semibold text-white">{{ remainingLabel }}</span>
                    <span>Estimasi berakhir baru</span>
                    <span class="font-semibold text-white">
                        {{ formatDateTime(estimatedExpiry) }}
                        <span class="font-normal text-[#A7B1C0]">(estimasi)</span>
                    </span>
                </div>

                <p class="text-[11px] text-[#A7B1C0]">
                    Masa sewa dilanjutkan dan tanggal berakhir disesuaikan berdasarkan durasi jeda aktual.
                    Nilai final dihitung server saat pemulihan.
                </p>

                <p
                    v-if="form.errors.moderation_action_id"
                    class="rounded-xl border border-red-500/30 bg-red-500/10 p-2.5 text-[11px] font-semibold text-red-300"
                    role="alert"
                >
                    {{ form.errors.moderation_action_id }}
                </p>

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
                        class="cursor-pointer rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs font-semibold text-white hover:bg-white/5 disabled:opacity-60"
                        @click="handleOpenChange(false)"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        :disabled="!canSubmit"
                        class="inline-flex cursor-pointer items-center justify-center gap-2 rounded-xl bg-[#00EFA5] px-4 py-2 text-xs font-bold text-[#0B1019] hover:bg-[#00d693] disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        <Spinner v-if="form.processing" class="h-3.5 w-3.5" />
                        <RotateCcw v-else class="h-3.5 w-3.5" />
                        <span>{{ form.processing ? 'Memulihkan...' : 'Pulihkan Listing' }}</span>
                    </button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
