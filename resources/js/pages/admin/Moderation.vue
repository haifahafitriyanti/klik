<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Eye, EyeOff, Laptop, RotateCcw, Search, ShieldAlert, Undo2, X } from '@lucide/vue';
import { computed, onUnmounted, ref, watch } from 'vue';
import AdminSidebar from '@/components/admin/AdminSidebar.vue';
import HideListingDialog from '@/components/admin/HideListingDialog.vue';
import RestoreListingDialog from '@/components/admin/RestoreListingDialog.vue';
import FlashAlert from '@/components/marketplace/FlashAlert.vue';
import { Spinner } from '@/components/ui/spinner';
import { index as moderationIndex, show as moderationShow } from '@/routes/admin/moderation';

export interface ModerationPhoto {
    id: number;
    url: string;
}

export interface ModerationListingItem {
    id: number;
    judul: string;
    model: string;
    harga: number;
    harga_formatted: string;
    kondisi: string;
    prosesor: string;
    ram_gb: number;
    penyimpanan: string;
    gpu_dedicated: boolean;
    tipe_2in1: boolean;
    berat_kg: string | null;
    deskripsi: string;
    status: 'aktif' | 'tersembunyi' | 'terjual' | 'kedaluwarsa';
    thumbnail_url: string | null;
    photos: ModerationPhoto[];
    brand_name: string;
    category_name: string;
    inquiries_count: number;
    created_at: string | null;
    updated_at: string | null;
    sold_at: string | null;
    seller: {
        id: number | null;
        name: string;
        nim: string;
        status_mahasiswa: string;
        status_verifikasi: string;
    };
    lapak: {
        id: number;
        status: 'aktif' | 'jeda' | 'habis' | 'ditutup';
        durasi_hari: number;
        started_at: string | null;
        expires_at: string | null;
        paused_at: string | null;
    } | null;
    open_moderation_action: {
        id: number;
        kode_alasan: string;
        alasan: string;
        status: string;
        hidden_at: string | null;
        admin_name: string;
    } | null;
    eligibility: {
        can_hide: boolean;
        hide_reason: string | null;
        can_restore: boolean;
        restore_reason: string | null;
    };
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface PaginatedListings {
    data: ModerationListingItem[];
    links: PaginationLink[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface CategoryOption {
    id: number;
    nama: string;
}

interface ReasonOption {
    code: string;
    label: string;
    example: string;
}

const props = defineProps<{
    listings: PaginatedListings;
    filters: {
        q: string;
        status: string;
        category_id: number | null;
    };
    categories: CategoryOption[];
    summary: {
        listing_aktif: number;
        listing_tersembunyi: number;
        moderasi_terbuka: number;
    };
    reasonOptions: ReasonOption[];
    permissions: {
        can_moderate: boolean;
    };
}>();

const search = ref(props.filters.q || '');
const statusFilter = ref(props.filters.status || '');
const categoryFilter = ref<string>(
    props.filters.category_id ? String(props.filters.category_id) : ''
);
const isLoading = ref(false);
const selectedListing = ref<ModerationListingItem | null>(null);

let debounceTimer: ReturnType<typeof setTimeout> | null = null;

const hasActiveFilters = computed(() =>
    Boolean(search.value.trim() || statusFilter.value || categoryFilter.value)
);

const applyFilters = () => {
    isLoading.value = true;

    router.get(
        moderationIndex.url(),
        {
            q: search.value.trim() || undefined,
            status: statusFilter.value || undefined,
            category_id: categoryFilter.value || undefined,
        },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onFinish: () => {
                isLoading.value = false;
            },
        }
    );
};

const resetFilters = () => {
    if (debounceTimer) {
        clearTimeout(debounceTimer);
        debounceTimer = null;
    }

    search.value = '';
    statusFilter.value = '';
    categoryFilter.value = '';
    applyFilters();
};

watch(search, (newVal, oldVal) => {
    if (newVal === oldVal) {
        return;
    }

    if (debounceTimer) {
        clearTimeout(debounceTimer);
    }

    debounceTimer = setTimeout(() => {
        applyFilters();
    }, 350);
});

onUnmounted(() => {
    if (debounceTimer) {
        clearTimeout(debounceTimer);
    }
});

const openDetailModal = (item: ModerationListingItem) => {
    selectedListing.value = item;
};

const closeDetailModal = () => {
    selectedListing.value = null;
};

const hideDialogOpen = ref(false);
const hideTarget = ref<ModerationListingItem | null>(null);

const canHide = (item: ModerationListingItem) =>
    props.permissions.can_moderate && item.eligibility.can_hide;

const openHideDialog = (item: ModerationListingItem) => {
    selectedListing.value = null;
    hideTarget.value = item;
    hideDialogOpen.value = true;
};

const restoreDialogOpen = ref(false);
const restoreTarget = ref<ModerationListingItem | null>(null);

const canRestore = (item: ModerationListingItem) =>
    props.permissions.can_moderate &&
    item.eligibility.can_restore &&
    item.open_moderation_action !== null;

const openRestoreDialog = (item: ModerationListingItem) => {
    selectedListing.value = null;
    restoreTarget.value = item;
    restoreDialogOpen.value = true;
};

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

const listingStatusLabel = (status: string) => {
    switch (status) {
        case 'aktif':
            return 'Aktif';
        case 'tersembunyi':
            return 'Tersembunyi';
        case 'terjual':
            return 'Terjual';
        case 'kedaluwarsa':
            return 'Kedaluwarsa';
        default:
            return status;
    }
};

const listingStatusClass = (status: string) => {
    switch (status) {
        case 'aktif':
            return 'bg-[#00EFA5]/15 text-[#00EFA5] border border-[#00EFA5]/30';
        case 'tersembunyi':
            return 'bg-amber-500/15 text-amber-300 border border-amber-500/30';
        case 'terjual':
            return 'bg-sky-500/15 text-sky-300 border border-sky-500/30';
        case 'kedaluwarsa':
            return 'bg-red-500/15 text-red-300 border border-red-500/30';
        default:
            return 'bg-white/10 text-slate-300 border border-white/10';
    }
};

const lapakStatusClass = (status: string | undefined) => {
    switch (status) {
        case 'aktif':
            return 'bg-[#00EFA5]/10 text-[#00EFA5]';
        case 'jeda':
            return 'bg-amber-500/15 text-amber-300';
        case 'habis':
            return 'bg-slate-500/20 text-slate-300';
        case 'ditutup':
            return 'bg-red-500/15 text-red-300';
        default:
            return 'bg-white/10 text-slate-300';
    }
};

const formatPaginationLabel = (label: string) => {
    if (label.includes('Previous') || label.includes('&laquo;')) {
        return '‹ Sebelumnya';
    }
    if (label.includes('Next') || label.includes('&raquo;')) {
        return 'Berikutnya ›';
    }
    return label;
};
</script>

<template>
    <div class="min-h-screen bg-[#0B1019] text-[#FFFFFF] flex flex-col lg:flex-row">
        <Head title="Admin - Moderasi Listing KLiK" />

        <AdminSidebar active-page="moderation" />

        <main class="grow min-w-0 p-4 sm:p-8 overflow-y-auto">
            <div class="max-w-7xl mx-auto space-y-6">
                <FlashAlert />

                <!-- Page Header -->
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
                        <div class="flex items-center gap-2.5">
                            <h1 class="text-2xl font-extrabold text-white">Moderasi Listing</h1>
                            <span class="rounded-full border border-[#00EFA5]/30 bg-[#00EFA5]/10 px-2.5 py-0.5 text-[10px] font-bold uppercase text-[#00EFA5]">
                                Read-Only Review
                            </span>
                        </div>
                        <p class="text-xs text-[#A7B1C0] mt-1">
                            Pemeriksaan dan peninjauan listing laptop aktif, tersembunyi, serta riwayat status sebelum tindakan moderasi.
                        </p>
                    </div>

                    <div v-if="isLoading" class="inline-flex items-center gap-2 text-xs text-[#00EFA5]">
                        <Spinner class="h-4 w-4" />
                        <span>Memuat data...</span>
                    </div>
                </div>

                <!-- Global Summary Cards -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="rounded-2xl border border-[#293443] bg-[#141D2A] p-5">
                        <p class="text-[11px] font-semibold uppercase tracking-wider text-[#A7B1C0]">
                            Listing Aktif (Global)
                        </p>
                        <p class="mt-2 text-2xl font-black font-mono text-[#00EFA5]">
                            {{ summary.listing_aktif }}
                        </p>
                        <p class="mt-1 text-[11px] text-[#A7B1C0]">
                            Tayang aktif pada lapak yang masih berlaku
                        </p>
                    </div>

                    <div class="rounded-2xl border border-[#293443] bg-[#141D2A] p-5">
                        <p class="text-[11px] font-semibold uppercase tracking-wider text-[#A7B1C0]">
                            Listing Tersembunyi (Global)
                        </p>
                        <p class="mt-2 text-2xl font-black font-mono text-amber-300">
                            {{ summary.listing_tersembunyi }}
                        </p>
                        <p class="mt-1 text-[11px] text-[#A7B1C0]">
                            Dinonaktifkan sementara melalui moderasi
                        </p>
                    </div>

                    <div class="rounded-2xl border border-[#293443] bg-[#141D2A] p-5">
                        <p class="text-[11px] font-semibold uppercase tracking-wider text-[#A7B1C0]">
                            Moderasi Terbuka (Global)
                        </p>
                        <p class="mt-2 text-2xl font-black font-mono text-white">
                            {{ summary.moderasi_terbuka }}
                        </p>
                        <p class="mt-1 text-[11px] text-[#A7B1C0]">
                            Tindakan moderasi menunggu / dalam proses
                        </p>
                    </div>
                </div>

                <!-- Filter Toolbar -->
                <div class="rounded-2xl border border-[#293443] bg-[#141D2A] p-4 flex flex-col md:flex-row gap-3 md:items-center md:justify-between">
                    <div class="relative flex-1 max-w-md">
                        <Search class="h-4 w-4 text-[#A7B1C0] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                        <input
                            v-model="search"
                            type="text"
                            maxlength="100"
                            placeholder="Cari nama laptop, merek, atau penjual..."
                            class="w-full rounded-xl border border-[#293443] bg-[#0B1019] pl-10 pr-4 py-2 text-xs text-white placeholder:text-[#A7B1C0]/60 focus:border-[#00EFA5] focus:outline-none"
                            @keyup.enter="applyFilters"
                        />
                    </div>

                    <div class="flex flex-wrap items-center gap-3">
                        <select
                            v-model="statusFilter"
                            aria-label="Filter status listing"
                            class="rounded-xl border border-[#293443] bg-[#0B1019] px-3 py-2 text-xs text-white focus:border-[#00EFA5] focus:outline-none"
                            @change="applyFilters"
                        >
                            <option value="">Semua Status</option>
                            <option value="aktif">Aktif</option>
                            <option value="tersembunyi">Tersembunyi</option>
                            <option value="terjual">Terjual</option>
                            <option value="kedaluwarsa">Kedaluwarsa</option>
                        </select>

                        <select
                            v-model="categoryFilter"
                            aria-label="Filter kategori laptop"
                            class="rounded-xl border border-[#293443] bg-[#0B1019] px-3 py-2 text-xs text-white focus:border-[#00EFA5] focus:outline-none"
                            @change="applyFilters"
                        >
                            <option value="">Semua Kategori</option>
                            <option
                                v-for="category in categories"
                                :key="category.id"
                                :value="String(category.id)"
                            >
                                {{ category.nama }}
                            </option>
                        </select>

                        <button
                            v-if="hasActiveFilters"
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded-xl border border-[#293443] bg-[#0B1019] px-3.5 py-2 text-xs font-semibold text-[#A7B1C0] hover:text-white hover:border-white/30 transition cursor-pointer"
                            @click="resetFilters"
                        >
                            <RotateCcw class="h-3.5 w-3.5" />
                            <span>Reset</span>
                        </button>
                    </div>
                </div>

                <!-- Listing Table -->
                <div class="rounded-3xl border border-[#293443] bg-[#141D2A] overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-[#0B1019] text-[#A7B1C0] uppercase text-[10px] tracking-wider border-b border-[#293443]">
                                <tr>
                                    <th class="p-4">Laptop</th>
                                    <th class="p-4">Penjual</th>
                                    <th class="p-4">Harga &amp; WA</th>
                                    <th class="p-4">Status Listing</th>
                                    <th class="p-4">Status Lapak</th>
                                    <th class="p-4">Info Moderasi</th>
                                    <th class="p-4 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[#293443]">
                                <tr
                                    v-for="item in listings.data"
                                    :key="item.id"
                                    class="hover:bg-white/5 transition"
                                >
                                    <td class="p-4">
                                        <div class="flex items-center gap-3 min-w-[220px]">
                                            <div class="h-12 w-12 shrink-0 overflow-hidden rounded-xl border border-[#293443] bg-[#0B1019] flex items-center justify-center">
                                                <img
                                                    v-if="item.thumbnail_url"
                                                    :src="item.thumbnail_url"
                                                    :alt="item.judul"
                                                    class="h-full w-full object-cover"
                                                />
                                                <Laptop v-else class="h-5 w-5 text-[#A7B1C0]/60" />
                                            </div>
                                            <div class="min-w-0">
                                                <p class="font-bold text-white truncate max-w-[220px]">
                                                    {{ item.judul }}
                                                </p>
                                                <p class="text-[11px] text-[#A7B1C0] truncate">
                                                    {{ item.brand_name }} • {{ item.category_name }}
                                                </p>
                                            </div>
                                        </div>
                                    </td>

                                    <td class="p-4">
                                        <p class="font-semibold text-white">{{ item.seller.name }}</p>
                                        <p class="text-[11px] font-mono text-[#A7B1C0]">{{ item.seller.nim }}</p>
                                    </td>

                                    <td class="p-4">
                                        <p class="font-mono font-bold text-[#00EFA5]">{{ item.harga_formatted }}</p>
                                        <p class="text-[11px] text-[#A7B1C0]">
                                            {{ item.inquiries_count }} klik WA
                                        </p>
                                    </td>

                                    <td class="p-4">
                                        <span
                                            class="inline-flex rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase"
                                            :class="listingStatusClass(item.status)"
                                        >
                                            {{ listingStatusLabel(item.status) }}
                                        </span>
                                    </td>

                                    <td class="p-4">
                                        <div v-if="item.lapak" class="space-y-1">
                                            <span
                                                class="inline-flex rounded px-2 py-0.5 text-[10px] font-bold uppercase"
                                                :class="lapakStatusClass(item.lapak.status)"
                                            >
                                                {{ item.lapak.status }}
                                            </span>
                                            <p class="text-[10px] text-[#A7B1C0]">
                                                Berakhir: {{ formatDateTime(item.lapak.expires_at) }}
                                            </p>
                                        </div>
                                        <span v-else class="text-[#A7B1C0]">-</span>
                                    </td>

                                    <td class="p-4 max-w-xs">
                                        <div v-if="item.open_moderation_action" class="space-y-1">
                                            <span class="inline-flex items-center gap-1 rounded bg-amber-500/15 px-2 py-0.5 text-[10px] font-bold text-amber-300">
                                                <ShieldAlert class="h-3 w-3" />
                                                {{ item.open_moderation_action.kode_alasan }}
                                            </span>
                                            <p class="text-[11px] text-amber-100/90 line-clamp-2">
                                                {{ item.open_moderation_action.alasan }}
                                            </p>
                                        </div>
                                        <div v-else class="space-y-1">
                                            <span
                                                v-if="item.eligibility.can_hide"
                                                class="inline-flex rounded bg-white/10 px-2 py-0.5 text-[10px] font-semibold text-[#A7B1C0]"
                                            >
                                                Siap Moderasi (Hide)
                                            </span>
                                            <span v-else class="text-[11px] text-[#A7B1C0]/70">
                                                {{ item.status === 'aktif' ? (item.eligibility.hide_reason || 'Tidak memenuhi syarat hide') : 'Histori / Non-aktif' }}
                                            </span>
                                        </div>
                                    </td>

                                    <td class="p-4 text-right whitespace-nowrap">
                                        <div class="inline-flex items-center gap-2">
                                            <button
                                                type="button"
                                                class="inline-flex items-center gap-1.5 rounded-xl border border-[#293443] bg-[#0B1019] px-3 py-1.5 text-xs font-semibold text-white hover:border-[#00EFA5]/50 hover:text-[#00EFA5] transition cursor-pointer"
                                                @click="openDetailModal(item)"
                                            >
                                                <Eye class="h-3.5 w-3.5" />
                                                <span>Detail</span>
                                            </button>
                                            <button
                                                v-if="canHide(item)"
                                                type="button"
                                                class="inline-flex items-center gap-1.5 rounded-xl border border-red-500/40 bg-red-500/10 px-3 py-1.5 text-xs font-semibold text-red-300 hover:bg-red-500/20 transition cursor-pointer"
                                                @click="openHideDialog(item)"
                                            >
                                                <EyeOff class="h-3.5 w-3.5" />
                                                <span>Sembunyikan</span>
                                            </button>
                                            <button
                                                v-if="canRestore(item)"
                                                type="button"
                                                class="inline-flex items-center gap-1.5 rounded-xl border border-[#00EFA5]/40 bg-[#00EFA5]/10 px-3 py-1.5 text-xs font-semibold text-[#00EFA5] hover:bg-[#00EFA5]/20 transition cursor-pointer"
                                                @click="openRestoreDialog(item)"
                                            >
                                                <Undo2 class="h-3.5 w-3.5" />
                                                <span>Pulihkan</span>
                                            </button>
                                        </div>
                                    </td>
                                </tr>

                                <tr v-if="listings.data.length === 0">
                                    <td colspan="7" class="p-10 text-center">
                                        <div class="mx-auto max-w-sm space-y-2">
                                            <Laptop class="h-8 w-8 mx-auto text-[#A7B1C0]/50" />
                                            <p class="text-sm font-bold text-white">
                                                Tidak ada listing ditemukan
                                            </p>
                                            <p class="text-xs text-[#A7B1C0]">
                                                Coba ubah kata kunci pencarian atau reset filter status dan kategori.
                                            </p>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination -->
                    <div
                        v-if="listings.total > 0"
                        class="border-t border-[#293443] px-4 py-3 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 text-xs text-[#A7B1C0]"
                    >
                        <span>
                            Menampilkan {{ (listings.current_page - 1) * listings.per_page + 1 }}–{{ Math.min(listings.current_page * listings.per_page, listings.total) }}
                            dari {{ listings.total }} listing
                        </span>

                        <div class="flex flex-wrap items-center gap-1.5">
                            <template v-for="(link, idx) in listings.links" :key="idx">
                                <Link
                                    v-if="link.url"
                                    :href="link.url"
                                    preserve-scroll
                                    :class="[
                                        'h-8 min-w-8 px-2.5 inline-flex items-center justify-center rounded-lg text-xs font-semibold transition',
                                        link.active
                                            ? 'bg-[#00EFA5] text-[#0B1019]'
                                            : 'bg-[#0B1019] border border-[#293443] text-[#A7B1C0] hover:text-white',
                                    ]"
                                >
                                    {{ formatPaginationLabel(link.label) }}
                                </Link>
                                <span
                                    v-else
                                    class="h-8 min-w-8 px-2.5 inline-flex items-center justify-center rounded-lg text-xs text-[#A7B1C0]/40 border border-[#293443]/50"
                                >
                                    {{ formatPaginationLabel(link.label) }}
                                </span>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
        </main>

        <!-- Read-Only Listing Detail Preview Modal -->
        <div
            v-if="selectedListing"
            class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm"
            @click.self="closeDetailModal"
        >
            <div class="w-full max-w-3xl max-h-[90vh] overflow-y-auto rounded-3xl border border-[#293443] bg-[#141D2A] p-6 shadow-2xl space-y-5">
                <div class="flex items-start justify-between gap-4 border-b border-[#293443] pb-4">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span
                                class="inline-flex rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase"
                                :class="listingStatusClass(selectedListing.status)"
                            >
                                {{ listingStatusLabel(selectedListing.status) }}
                            </span>
                            <span
                                v-if="selectedListing.lapak"
                                class="inline-flex rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase"
                                :class="lapakStatusClass(selectedListing.lapak.status)"
                            >
                                Lapak: {{ selectedListing.lapak.status }}
                            </span>
                        </div>
                        <h2 class="mt-2 text-lg font-extrabold text-white">
                            {{ selectedListing.judul }}
                        </h2>
                        <p class="text-xs text-[#A7B1C0]">
                            {{ selectedListing.brand_name }} • {{ selectedListing.category_name }} • {{ selectedListing.harga_formatted }}
                        </p>
                    </div>

                    <button
                        type="button"
                        class="rounded-xl p-1.5 text-[#A7B1C0] hover:text-white hover:bg-white/5 cursor-pointer"
                        aria-label="Tutup detail"
                        @click="closeDetailModal"
                    >
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <!-- Active Moderation Banner (Plain Text) -->
                <div
                    v-if="selectedListing.open_moderation_action"
                    class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 space-y-1"
                >
                    <p class="text-xs font-bold text-amber-300">
                        Moderasi Aktif ({{ selectedListing.open_moderation_action.kode_alasan }})
                    </p>
                    <p class="text-xs text-amber-100 whitespace-pre-line">
                        {{ selectedListing.open_moderation_action.alasan }}
                    </p>
                    <p class="text-[11px] text-amber-200/70">
                        Disembunyikan oleh {{ selectedListing.open_moderation_action.admin_name }} pada {{ formatDateTime(selectedListing.open_moderation_action.hidden_at) }}
                    </p>
                </div>

                <!-- Photos -->
                <div v-if="selectedListing.photos.length > 0" class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                    <div
                        v-for="photo in selectedListing.photos"
                        :key="photo.id"
                        class="aspect-video overflow-hidden rounded-xl border border-[#293443] bg-[#0B1019]"
                    >
                        <img :src="photo.url" :alt="selectedListing.judul" class="h-full w-full object-cover" />
                    </div>
                </div>
                <div v-else class="rounded-2xl border border-[#293443] bg-[#0B1019] p-6 text-center text-xs text-[#A7B1C0]">
                    Tidak ada foto terunggah pada listing ini.
                </div>

                <!-- Specs & Seller Info -->
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                    <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-4 space-y-2">
                        <p class="font-bold text-white uppercase text-[11px] tracking-wider">Spesifikasi Laptop</p>
                        <div class="grid grid-cols-2 gap-y-1.5 text-[#A7B1C0]">
                            <span>Model</span>
                            <span class="text-white font-medium">{{ selectedListing.model }}</span>
                            <span>Prosesor</span>
                            <span class="text-white font-medium">{{ selectedListing.prosesor }}</span>
                            <span>RAM</span>
                            <span class="text-white font-medium">{{ selectedListing.ram_gb }} GB</span>
                            <span>Penyimpanan</span>
                            <span class="text-white font-medium">{{ selectedListing.penyimpanan }}</span>
                            <span>Kondisi</span>
                            <span class="text-white font-medium">{{ selectedListing.kondisi }}</span>
                            <span>GPU Dedicated</span>
                            <span class="text-white font-medium">{{ selectedListing.gpu_dedicated ? 'Ya' : 'Tidak' }}</span>
                        </div>
                    </div>

                    <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-4 space-y-2">
                        <p class="font-bold text-white uppercase text-[11px] tracking-wider">Penjual &amp; Lapak</p>
                        <div class="grid grid-cols-2 gap-y-1.5 text-[#A7B1C0]">
                            <span>Penjual</span>
                            <span class="text-white font-medium">{{ selectedListing.seller.name }}</span>
                            <span>NIM</span>
                            <span class="text-white font-mono">{{ selectedListing.seller.nim }}</span>
                            <span>Klik WhatsApp</span>
                            <span class="text-white font-mono">{{ selectedListing.inquiries_count }}</span>
                            <span>Masa Sewa Berakhir</span>
                            <span class="text-white">{{ formatDateTime(selectedListing.lapak?.expires_at || null) }}</span>
                            <span>Status Kelayakan</span>
                            <span class="text-[#00EFA5] font-semibold">
                                {{
                                    selectedListing.eligibility.can_hide
                                        ? 'Memenuhi syarat Hide (Phase 3.2)'
                                        : selectedListing.eligibility.can_restore
                                            ? 'Memenuhi syarat Restore (Phase 3.3)'
                                            : 'Tinjauan Read-Only'
                                }}
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Description (Plain Text Only) -->
                <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-4 space-y-1.5">
                    <p class="text-[11px] font-bold uppercase tracking-wider text-[#A7B1C0]">Deskripsi Listing</p>
                    <p class="text-xs text-white/90 whitespace-pre-line leading-relaxed">
                        {{ selectedListing.deskripsi }}
                    </p>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-[#293443]">
                    <Link
                        :href="moderationShow.url(selectedListing.id)"
                        class="text-xs font-semibold text-[#00EFA5] hover:underline"
                    >
                        Buka Halaman Detail Lengkap →
                    </Link>

                    <div class="flex items-center gap-2">
                        <button
                            v-if="canHide(selectedListing)"
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded-xl border border-red-500/40 bg-red-500/10 px-4 py-2 text-xs font-semibold text-red-300 hover:bg-red-500/20 cursor-pointer"
                            @click="openHideDialog(selectedListing)"
                        >
                            <EyeOff class="h-3.5 w-3.5" />
                            <span>Sembunyikan</span>
                        </button>
                        <button
                            v-if="canRestore(selectedListing)"
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded-xl border border-[#00EFA5]/40 bg-[#00EFA5]/10 px-4 py-2 text-xs font-semibold text-[#00EFA5] hover:bg-[#00EFA5]/20 cursor-pointer"
                            @click="openRestoreDialog(selectedListing)"
                        >
                            <Undo2 class="h-3.5 w-3.5" />
                            <span>Pulihkan</span>
                        </button>
                        <button
                            type="button"
                            class="rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs font-semibold text-white hover:bg-white/5 cursor-pointer"
                            @click="closeDetailModal"
                        >
                            Tutup
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <HideListingDialog
            v-model:open="hideDialogOpen"
            :listing="hideTarget"
            :reason-options="reasonOptions"
        />

        <RestoreListingDialog
            v-model:open="restoreDialogOpen"
            :listing="restoreTarget"
        />
    </div>
</template>
