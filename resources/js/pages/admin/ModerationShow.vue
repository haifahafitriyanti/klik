<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, EyeOff, Laptop, ShieldAlert, Undo2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import AdminSidebar from '@/components/admin/AdminSidebar.vue';
import HideListingDialog from '@/components/admin/HideListingDialog.vue';
import RestoreListingDialog from '@/components/admin/RestoreListingDialog.vue';
import FlashAlert from '@/components/marketplace/FlashAlert.vue';
import type { ModerationListingItem } from '@/pages/admin/Moderation.vue';
import { index as moderationIndex } from '@/routes/admin/moderation';

interface ModerationHistoryItem {
    id: number;
    kode_alasan: string;
    alasan: string;
    status: string;
    hidden_at: string | null;
    hidden_by_name: string | null;
    resolved_at: string | null;
    resolved_by_name: string | null;
}

interface PaginatedHistory {
    data: ModerationHistoryItem[];
    links: { url: string | null; label: string; active: boolean }[];
    total: number;
    last_page: number;
}

const props = defineProps<{
    listing: ModerationListingItem;
    moderationHistory: PaginatedHistory;
    reasonOptions: { code: string; label: string; example: string }[];
    permissions: { can_moderate: boolean };
}>();

const hideDialogOpen = ref(false);
const restoreDialogOpen = ref(false);
const canRestore = computed(
    () =>
        props.permissions.can_moderate &&
        props.listing.eligibility.can_restore &&
        props.listing.open_moderation_action !== null
);

const historyStatusLabel = (status: string) => {
    switch (status) {
        case 'menunggu':
            return 'Menunggu';
        case 'banding':
            return 'Banding';
        case 'pulih':
            return 'Dipulihkan';
        case 'hangus':
            return 'Hangus';
        case 'tanpa_banding':
            return 'Tanpa Banding';
        default:
            return status;
    }
};

const formatPaginationLabel = (label: string) => {
    if (label.includes('Previous') || label.includes('&laquo;')) {
        return '‹';
    }

    if (label.includes('Next') || label.includes('&raquo;')) {
        return '›';
    }

    return label;
};
const canHide = computed(
    () => props.permissions.can_moderate && props.listing.eligibility.can_hide
);

const formatDateTime = (iso: string | null) => {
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
</script>

<template>
    <div class="min-h-screen bg-[#0B1019] text-[#FFFFFF] flex flex-col lg:flex-row">
        <Head :title="`Admin - Detail Listing: ${listing.judul}`" />

        <AdminSidebar active-page="moderation" />

        <main class="grow min-w-0 p-4 sm:p-8 overflow-y-auto">
            <div class="max-w-4xl mx-auto space-y-6">
                <FlashAlert />

                <div>
                    <Link
                        :href="moderationIndex.url()"
                        class="inline-flex items-center gap-2 text-xs font-semibold text-[#A7B1C0] hover:text-white transition"
                    >
                        <ArrowLeft class="h-4 w-4" />
                        <span>Kembali ke Antrean Moderasi</span>
                    </Link>
                </div>

                <div class="rounded-3xl border border-[#293443] bg-[#141D2A] p-6 space-y-6">
                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4 border-b border-[#293443] pb-4">
                        <div>
                            <h1 class="text-xl font-extrabold text-white">{{ listing.judul }}</h1>
                            <p class="text-xs text-[#A7B1C0] mt-1">
                                {{ listing.brand_name }} • {{ listing.category_name }} •
                                <span class="font-mono font-bold text-[#00EFA5]">{{ listing.harga_formatted }}</span>
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                v-if="canHide"
                                type="button"
                                class="inline-flex items-center gap-1.5 rounded-xl border border-red-500/40 bg-red-500/10 px-3.5 py-1.5 text-xs font-semibold text-red-300 hover:bg-red-500/20 cursor-pointer"
                                @click="hideDialogOpen = true"
                            >
                                <EyeOff class="h-3.5 w-3.5" />
                                <span>Sembunyikan</span>
                            </button>
                            <button
                                v-if="canRestore"
                                type="button"
                                class="inline-flex items-center gap-1.5 rounded-xl border border-[#00EFA5]/40 bg-[#00EFA5]/10 px-3.5 py-1.5 text-xs font-semibold text-[#00EFA5] hover:bg-[#00EFA5]/20 cursor-pointer"
                                @click="restoreDialogOpen = true"
                            >
                                <Undo2 class="h-3.5 w-3.5" />
                                <span>Pulihkan</span>
                            </button>
                            <span class="rounded-full border border-[#293443] bg-[#0B1019] px-3 py-1 text-[11px] font-bold uppercase text-white">
                                Status: {{ listing.status }}
                            </span>
                            <span
                                v-if="listing.lapak"
                                class="rounded-full border border-[#293443] bg-[#0B1019] px-3 py-1 text-[11px] font-bold uppercase text-[#A7B1C0]"
                            >
                                Lapak: {{ listing.lapak.status }}
                            </span>
                        </div>
                    </div>

                    <div
                        v-if="listing.open_moderation_action"
                        class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 space-y-1"
                    >
                        <p class="inline-flex items-center gap-1.5 text-xs font-bold text-amber-300">
                            <ShieldAlert class="h-4 w-4" />
                            <span>Alasan Moderasi Aktif ({{ listing.open_moderation_action.kode_alasan }})</span>
                        </p>
                        <p class="text-xs text-amber-100 whitespace-pre-line">
                            {{ listing.open_moderation_action.alasan }}
                        </p>
                        <p class="text-[11px] text-amber-200/70">
                            Oleh {{ listing.open_moderation_action.admin_name }} • {{ formatDateTime(listing.open_moderation_action.hidden_at) }}
                        </p>
                    </div>

                    <div v-if="listing.photos.length > 0" class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div
                            v-for="photo in listing.photos"
                            :key="photo.id"
                            class="aspect-video overflow-hidden rounded-2xl border border-[#293443] bg-[#0B1019]"
                        >
                            <img :src="photo.url" :alt="listing.judul" class="h-full w-full object-cover" />
                        </div>
                    </div>
                    <div
                        v-else
                        class="rounded-2xl border border-[#293443] bg-[#0B1019] p-8 text-center text-xs text-[#A7B1C0] space-y-2"
                    >
                        <Laptop class="h-7 w-7 mx-auto text-[#A7B1C0]/50" />
                        <p>Tidak ada foto tersedia.</p>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                        <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-4 space-y-2">
                            <p class="font-bold text-white uppercase text-[11px] tracking-wider">Spesifikasi</p>
                            <div class="grid grid-cols-2 gap-y-1.5 text-[#A7B1C0]">
                                <span>Model</span>
                                <span class="text-white">{{ listing.model }}</span>
                                <span>Prosesor</span>
                                <span class="text-white">{{ listing.prosesor }}</span>
                                <span>RAM</span>
                                <span class="text-white">{{ listing.ram_gb }} GB</span>
                                <span>Penyimpanan</span>
                                <span class="text-white">{{ listing.penyimpanan }}</span>
                                <span>Kondisi</span>
                                <span class="text-white">{{ listing.kondisi }}</span>
                                <span>GPU Dedicated</span>
                                <span class="text-white">{{ listing.gpu_dedicated ? 'Ya' : 'Tidak' }}</span>
                                <span>Tipe 2-in-1</span>
                                <span class="text-white">{{ listing.tipe_2in1 ? 'Ya' : 'Tidak' }}</span>
                            </div>
                        </div>

                        <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-4 space-y-2">
                            <p class="font-bold text-white uppercase text-[11px] tracking-wider">Penjual &amp; Masa Sewa</p>
                            <div class="grid grid-cols-2 gap-y-1.5 text-[#A7B1C0]">
                                <span>Nama Penjual</span>
                                <span class="text-white">{{ listing.seller.name }}</span>
                                <span>NIM</span>
                                <span class="text-white font-mono">{{ listing.seller.nim }}</span>
                                <span>Klik WhatsApp</span>
                                <span class="text-white font-mono">{{ listing.inquiries_count }}</span>
                                <span>Sewa Berakhir</span>
                                <span class="text-white">{{ formatDateTime(listing.lapak?.expires_at || null) }}</span>
                                <span>Waktu Jeda</span>
                                <span class="text-white">{{ formatDateTime(listing.lapak?.paused_at || null) }}</span>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-4 space-y-1.5">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-[#A7B1C0]">Deskripsi</p>
                        <p class="text-xs text-white/90 whitespace-pre-line leading-relaxed">{{ listing.deskripsi }}</p>
                    </div>
                </div>

                <section class="rounded-3xl border border-[#293443] bg-[#141D2A] p-6 space-y-4" aria-label="Riwayat moderasi">
                    <h2 class="text-sm font-extrabold text-white">Riwayat Moderasi</h2>

                    <p v-if="moderationHistory.data.length === 0" class="text-xs text-[#A7B1C0]">
                        Belum ada riwayat moderasi untuk listing ini.
                    </p>

                    <ol v-else class="space-y-3">
                        <li
                            v-for="item in moderationHistory.data"
                            :key="item.id"
                            class="rounded-2xl border border-[#293443] bg-[#0B1019] p-4 space-y-2 text-xs"
                        >
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="rounded bg-amber-500/15 px-2 py-0.5 text-[10px] font-bold text-amber-300">
                                    {{ item.kode_alasan }}
                                </span>
                                <span class="rounded-full border border-[#293443] px-2.5 py-0.5 text-[10px] font-bold uppercase text-white">
                                    {{ historyStatusLabel(item.status) }}
                                </span>
                            </div>
                            <p class="whitespace-pre-line text-white/90">{{ item.alasan }}</p>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-y-1 text-[11px] text-[#A7B1C0]">
                                <p>
                                    Disembunyikan oleh
                                    <span class="text-white">{{ item.hidden_by_name ?? 'Administrator tidak tersedia' }}</span>
                                </p>
                                <p>Waktu: <span class="text-white">{{ formatDateTime(item.hidden_at) }}</span></p>
                                <template v-if="item.status === 'pulih'">
                                    <p>
                                        Dipulihkan oleh
                                        <span class="text-white">{{ item.resolved_by_name ?? 'Tidak tercatat' }}</span>
                                    </p>
                                    <p>Waktu: <span class="text-white">{{ formatDateTime(item.resolved_at) }}</span></p>
                                </template>
                                <p v-else-if="item.resolved_at">
                                    Diselesaikan: <span class="text-white">{{ formatDateTime(item.resolved_at) }}</span>
                                </p>
                            </div>
                        </li>
                    </ol>

                    <div v-if="moderationHistory.last_page > 1" class="flex flex-wrap items-center gap-1.5">
                        <template v-for="(link, idx) in moderationHistory.links" :key="idx">
                            <Link
                                v-if="link.url"
                                :href="link.url"
                                preserve-scroll
                                :class="[
                                    'h-8 min-w-8 px-2.5 inline-flex items-center justify-center rounded-lg text-xs font-semibold',
                                    link.active
                                        ? 'bg-[#00EFA5] text-[#0B1019]'
                                        : 'bg-[#0B1019] border border-[#293443] text-[#A7B1C0] hover:text-white',
                                ]"
                            >
                                {{ formatPaginationLabel(link.label) }}
                            </Link>
                        </template>
                    </div>
                </section>
            </div>
        </main>

        <HideListingDialog
            v-model:open="hideDialogOpen"
            :listing="listing"
            :reason-options="reasonOptions"
        />

        <RestoreListingDialog v-model:open="restoreDialogOpen" :listing="listing" />
    </div>
</template>
