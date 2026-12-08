<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    Check,
    Eye,
    Flag,
    Laptop,
    RotateCcw,
    Search,
    ShieldAlert,
} from '@lucide/vue';
import { computed, onUnmounted, ref, watch } from 'vue';
import AdminSidebar from '@/components/admin/AdminSidebar.vue';
import FlashAlert from '@/components/marketplace/FlashAlert.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { show as moderationShow } from '@/routes/admin/moderation';
import { index as reportsIndex, updateStatus } from '@/routes/admin/reports';

export interface AdminReportTargetListing {
    id: number;
    judul: string;
    model: string;
    harga: number;
    harga_formatted: string;
    kondisi: string;
    status: 'aktif' | 'tersembunyi' | 'terjual' | 'kedaluwarsa';
    brand_name: string;
    category_name: string;
    thumbnail_url: string | null;
    sold_at: string | null;
    created_at: string | null;
    seller_name: string;
    lapak_status: 'aktif' | 'jeda' | 'habis' | 'ditutup' | null;
    lapak_expires_at: string | null;
}

export interface AdminReportItem {
    id: number;
    alasan: string;
    alasan_label: string;
    catatan: string | null;
    status: 'menunggu' | 'ditinjau' | 'selesai';
    created_at: string | null;
    allowed_next_status: 'ditinjau' | 'selesai' | null;
    reporter: {
        id: number | null;
        name: string;
        nim: string;
        status_mahasiswa: string;
    };
    listing: AdminReportTargetListing | null;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface PaginatedReports {
    data: AdminReportItem[];
    links: PaginationLink[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface ReasonOption {
    value: string;
    label: string;
}

const props = defineProps<{
    reports: PaginatedReports;
    filters: {
        q: string;
        status: string;
        alasan: string;
    };
    summary: {
        menunggu: number;
        ditinjau: number;
        selesai: number;
    };
    reasonOptions: ReasonOption[];
    permissions: {
        can_manage: boolean;
    };
}>();

const search = ref(props.filters.q || '');
const statusFilter = ref(props.filters.status || '');
const reasonFilter = ref(props.filters.alasan || '');
const isLoading = ref(false);

const selectedReport = ref<AdminReportItem | null>(null);
const detailDialogOpen = ref(false);

const confirmTarget = ref<AdminReportItem | null>(null);
const confirmNextStatus = ref<'ditinjau' | 'selesai' | null>(null);
const confirmDialogOpen = ref(false);

const statusForm = useForm({
    status: '' as 'ditinjau' | 'selesai' | '',
});

let debounceTimer: ReturnType<typeof setTimeout> | null = null;

const hasActiveFilters = computed(() =>
    Boolean(search.value.trim() || statusFilter.value || reasonFilter.value)
);

const applyFilters = () => {
    isLoading.value = true;

    router.get(
        reportsIndex.url(),
        {
            q: search.value.trim() || undefined,
            status: statusFilter.value || undefined,
            alasan: reasonFilter.value || undefined,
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
    reasonFilter.value = '';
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

const openDetailDialog = (item: AdminReportItem) => {
    selectedReport.value = item;
    detailDialogOpen.value = true;
};

const handleDetailOpenChange = (value: boolean) => {
    detailDialogOpen.value = value;
    if (!value) {
        selectedReport.value = null;
    }
};

const canTransition = (item: AdminReportItem) =>
    props.permissions.can_manage && item.allowed_next_status !== null;

const openStatusConfirm = (item: AdminReportItem, nextStatus: 'ditinjau' | 'selesai') => {
    if (!props.permissions.can_manage) {
        return;
    }

    detailDialogOpen.value = false;
    selectedReport.value = null;
    confirmTarget.value = item;
    confirmNextStatus.value = nextStatus;
    statusForm.status = nextStatus;
    statusForm.clearErrors();
    confirmDialogOpen.value = true;
};

const handleConfirmOpenChange = (value: boolean) => {
    if (!value && statusForm.processing) {
        return;
    }

    confirmDialogOpen.value = value;
    if (!value) {
        statusForm.clearErrors();
        confirmTarget.value = null;
        confirmNextStatus.value = null;
    }
};

const submitStatusUpdate = () => {
    if (!confirmTarget.value || !confirmNextStatus.value || statusForm.processing) {
        return;
    }

    const targetStatus = confirmNextStatus.value;

    statusForm.transform(() => ({ status: targetStatus })).patch(
        updateStatus.url(confirmTarget.value.id),
        {
            preserveScroll: true,
            onSuccess: (page) => {
                const flash = (
                    page.props as {
                        flash?: { success?: string | null; error?: string | null };
                    }
                ).flash;

                if (!flash?.error) {
                    confirmDialogOpen.value = false;
                    confirmTarget.value = null;
                    confirmNextStatus.value = null;
                }
            },
        }
    );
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

const reportStatusLabel = (status: string) => {
    switch (status) {
        case 'menunggu':
            return 'Menunggu';
        case 'ditinjau':
            return 'Sedang Ditinjau';
        case 'selesai':
            return 'Selesai';
        default:
            return status;
    }
};

const reportStatusClass = (status: string) => {
    switch (status) {
        case 'menunggu':
            return 'bg-amber-500/15 text-amber-300 border border-amber-500/30';
        case 'ditinjau':
            return 'bg-sky-500/15 text-sky-300 border border-sky-500/30';
        case 'selesai':
            return 'bg-[#00EFA5]/15 text-[#00EFA5] border border-[#00EFA5]/30';
        default:
            return 'bg-white/10 text-slate-300 border border-white/10';
    }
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
        <Head title="Admin - Laporan Listing KLiK" />

        <AdminSidebar active-page="reports" />

        <main class="grow min-w-0 p-4 sm:p-8 overflow-y-auto">
            <div class="max-w-7xl mx-auto space-y-6">
                <FlashAlert />

                <!-- Page Header -->
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
                        <div class="flex items-center gap-2.5">
                            <h1 class="text-2xl font-extrabold text-white">Laporan Listing</h1>
                            <span class="rounded-full border border-[#00EFA5]/30 bg-[#00EFA5]/10 px-2.5 py-0.5 text-[10px] font-bold uppercase text-[#00EFA5]">
                                Antrean Pembeli
                            </span>
                        </div>
                        <p class="text-xs text-[#A7B1C0] mt-1">
                            Peninjauan laporan pembeli terhadap listing katalog. Tindakan penyembunyian listing dilakukan terpisah melalui halaman Moderasi Listing.
                        </p>
                    </div>

                    <div v-if="isLoading" class="inline-flex items-center gap-2 text-xs text-[#00EFA5]">
                        <Spinner class="h-4 w-4" />
                        <span>Memuat data...</span>
                    </div>
                </div>

                <!-- Summary Cards -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="rounded-2xl border border-[#293443] bg-[#141D2A] p-5">
                        <p class="text-[11px] font-semibold uppercase tracking-wider text-[#A7B1C0]">
                            Menunggu Tinjauan
                        </p>
                        <p class="mt-2 text-2xl font-black font-mono text-amber-300">
                            {{ summary.menunggu }}
                        </p>
                        <p class="mt-1 text-[11px] text-[#A7B1C0]">
                            Laporan baru yang diprioritaskan di antrean
                        </p>
                    </div>

                    <div class="rounded-2xl border border-[#293443] bg-[#141D2A] p-5">
                        <p class="text-[11px] font-semibold uppercase tracking-wider text-[#A7B1C0]">
                            Sedang Ditinjau
                        </p>
                        <p class="mt-2 text-2xl font-black font-mono text-sky-300">
                            {{ summary.ditinjau }}
                        </p>
                        <p class="mt-1 text-[11px] text-[#A7B1C0]">
                            Laporan aktif dalam pemeriksaan admin
                        </p>
                    </div>

                    <div class="rounded-2xl border border-[#293443] bg-[#141D2A] p-5">
                        <p class="text-[11px] font-semibold uppercase tracking-wider text-[#A7B1C0]">
                            Selesai Ditangani
                        </p>
                        <p class="mt-2 text-2xl font-black font-mono text-[#00EFA5]">
                            {{ summary.selesai }}
                        </p>
                        <p class="mt-1 text-[11px] text-[#A7B1C0]">
                            Riwayat laporan selesai (status final)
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
                            placeholder="Cari laptop, penjual, pelapor, NIM, atau catatan..."
                            class="w-full rounded-xl border border-[#293443] bg-[#0B1019] pl-10 pr-4 py-2 text-xs text-white placeholder:text-[#A7B1C0]/60 focus:border-[#00EFA5] focus:outline-none"
                            @keyup.enter="applyFilters"
                        />
                    </div>

                    <div class="flex flex-wrap items-center gap-3">
                        <select
                            v-model="statusFilter"
                            aria-label="Filter status laporan"
                            class="rounded-xl border border-[#293443] bg-[#0B1019] px-3 py-2 text-xs text-white focus:border-[#00EFA5] focus:outline-none"
                            @change="applyFilters"
                        >
                            <option value="">Semua Status</option>
                            <option value="menunggu">Menunggu</option>
                            <option value="ditinjau">Sedang Ditinjau</option>
                            <option value="selesai">Selesai</option>
                        </select>

                        <select
                            v-model="reasonFilter"
                            aria-label="Filter alasan laporan"
                            class="rounded-xl border border-[#293443] bg-[#0B1019] px-3 py-2 text-xs text-white focus:border-[#00EFA5] focus:outline-none"
                            @change="applyFilters"
                        >
                            <option value="">Semua Alasan</option>
                            <option
                                v-for="option in reasonOptions"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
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

                <!-- Reports Table -->
                <div class="rounded-3xl border border-[#293443] bg-[#141D2A] overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-[#0B1019] text-[#A7B1C0] uppercase text-[10px] tracking-wider border-b border-[#293443]">
                                <tr>
                                    <th class="p-4">Laporan &amp; Status</th>
                                    <th class="p-4">Listing Target</th>
                                    <th class="p-4">Pelapor</th>
                                    <th class="p-4">Alasan &amp; Catatan</th>
                                    <th class="p-4 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[#293443]">
                                <tr
                                    v-for="item in reports.data"
                                    :key="item.id"
                                    class="hover:bg-white/5 transition"
                                >
                                    <td class="p-4 whitespace-nowrap">
                                        <div class="space-y-1.5">
                                            <span
                                                class="inline-flex rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase"
                                                :class="reportStatusClass(item.status)"
                                            >
                                                {{ reportStatusLabel(item.status) }}
                                            </span>
                                            <p class="text-[11px] text-[#A7B1C0]">
                                                #{{ item.id }} • {{ formatDateTime(item.created_at) }}
                                            </p>
                                        </div>
                                    </td>

                                    <td class="p-4">
                                        <div v-if="item.listing" class="flex items-center gap-3 min-w-[230px]">
                                            <div class="h-12 w-12 shrink-0 overflow-hidden rounded-xl border border-[#293443] bg-[#0B1019] flex items-center justify-center">
                                                <img
                                                    v-if="item.listing.thumbnail_url"
                                                    :src="item.listing.thumbnail_url"
                                                    :alt="item.listing.judul"
                                                    class="h-full w-full object-cover"
                                                />
                                                <Laptop v-else class="h-5 w-5 text-[#A7B1C0]/60" />
                                            </div>
                                            <div class="min-w-0 space-y-1">
                                                <p class="font-bold text-white truncate max-w-[220px]">
                                                    {{ item.listing.judul }}
                                                </p>
                                                <p class="text-[11px] text-[#A7B1C0] truncate">
                                                    {{ item.listing.brand_name }} • {{ item.listing.harga_formatted }} • {{ item.listing.seller_name }}
                                                </p>
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span
                                                        class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-bold uppercase"
                                                        :class="listingStatusClass(item.listing.status)"
                                                    >
                                                        Listing: {{ listingStatusLabel(item.listing.status) }}
                                                    </span>
                                                    <span
                                                        v-if="item.listing.lapak_status"
                                                        class="inline-flex rounded bg-white/10 px-2 py-0.5 text-[10px] font-semibold uppercase text-[#A7B1C0]"
                                                    >
                                                        Lapak: {{ item.listing.lapak_status }}
                                                    </span>
                                                </div>
                                            </div>
                                        </div>
                                        <span v-else class="text-[#A7B1C0]">Listing tidak tersedia</span>
                                    </td>

                                    <td class="p-4 whitespace-nowrap">
                                        <p class="font-semibold text-white">{{ item.reporter.name }}</p>
                                        <p class="text-[11px] font-mono text-[#A7B1C0]">{{ item.reporter.nim }}</p>
                                    </td>

                                    <td class="p-4 max-w-xs">
                                        <div class="space-y-1">
                                            <span class="inline-flex items-center gap-1 rounded bg-white/10 px-2 py-0.5 text-[10px] font-bold text-white">
                                                <Flag class="h-3 w-3 text-amber-300" />
                                                {{ item.alasan_label }}
                                            </span>
                                            <p
                                                v-if="item.catatan"
                                                class="text-[11px] text-[#A7B1C0] line-clamp-2 whitespace-pre-line"
                                            >
                                                {{ item.catatan }}
                                            </p>
                                            <p v-else class="text-[11px] text-[#A7B1C0]/60 italic">
                                                Tanpa catatan tambahan
                                            </p>
                                        </div>
                                    </td>

                                    <td class="p-4 text-right whitespace-nowrap">
                                        <div class="inline-flex flex-wrap items-center justify-end gap-2">
                                            <button
                                                type="button"
                                                class="inline-flex items-center gap-1.5 rounded-xl border border-[#293443] bg-[#0B1019] px-3 py-1.5 text-xs font-semibold text-white hover:border-[#00EFA5]/50 hover:text-[#00EFA5] transition cursor-pointer"
                                                @click="openDetailDialog(item)"
                                            >
                                                <Eye class="h-3.5 w-3.5" />
                                                <span>Detail</span>
                                            </button>

                                            <Link
                                                v-if="item.listing"
                                                :href="moderationShow.url(item.listing.id)"
                                                class="inline-flex items-center gap-1.5 rounded-xl border border-[#293443] bg-[#0B1019] px-3 py-1.5 text-xs font-semibold text-[#A7B1C0] hover:border-white/30 hover:text-white transition"
                                            >
                                                <ShieldAlert class="h-3.5 w-3.5" />
                                                <span>Moderasi</span>
                                            </Link>

                                            <button
                                                v-if="canTransition(item) && item.allowed_next_status === 'ditinjau'"
                                                type="button"
                                                class="inline-flex items-center gap-1.5 rounded-xl border border-sky-500/40 bg-sky-500/10 px-3 py-1.5 text-xs font-semibold text-sky-300 hover:bg-sky-500/20 transition cursor-pointer"
                                                @click="openStatusConfirm(item, 'ditinjau')"
                                            >
                                                <span>Tandai Ditinjau</span>
                                            </button>

                                            <button
                                                v-if="canTransition(item) && item.allowed_next_status === 'selesai'"
                                                type="button"
                                                class="inline-flex items-center gap-1.5 rounded-xl border border-[#00EFA5]/40 bg-[#00EFA5]/10 px-3 py-1.5 text-xs font-semibold text-[#00EFA5] hover:bg-[#00EFA5]/20 transition cursor-pointer"
                                                @click="openStatusConfirm(item, 'selesai')"
                                            >
                                                <Check class="h-3.5 w-3.5" />
                                                <span>Tandai Selesai</span>
                                            </button>
                                        </div>
                                    </td>
                                </tr>

                                <tr v-if="reports.data.length === 0">
                                    <td colspan="5" class="p-10 text-center">
                                        <div class="mx-auto max-w-sm space-y-2">
                                            <Flag class="h-8 w-8 mx-auto text-[#A7B1C0]/50" />
                                            <p class="text-sm font-bold text-white">
                                                Tidak ada laporan listing ditemukan
                                            </p>
                                            <p class="text-xs text-[#A7B1C0]">
                                                Belum ada laporan masuk atau tidak ada data yang sesuai dengan filter pencarian.
                                            </p>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination -->
                    <div
                        v-if="reports.total > 0"
                        class="border-t border-[#293443] px-4 py-3 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 text-xs text-[#A7B1C0]"
                    >
                        <span>
                            Menampilkan {{ (reports.current_page - 1) * reports.per_page + 1 }}–{{ Math.min(reports.current_page * reports.per_page, reports.total) }}
                            dari {{ reports.total }} laporan
                        </span>

                        <div class="flex flex-wrap items-center gap-1.5">
                            <template v-for="(link, idx) in reports.links" :key="idx">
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

        <!-- Detail Laporan Dialog -->
        <Dialog :open="detailDialogOpen" @update:open="handleDetailOpenChange">
            <DialogContent
                class="max-h-[90vh] overflow-y-auto border-[#293443] bg-[#141D2A] text-white sm:max-w-2xl"
            >
                <DialogHeader>
                    <DialogTitle class="text-lg font-extrabold text-white">
                        Detail Laporan #{{ selectedReport?.id }}
                    </DialogTitle>
                    <DialogDescription class="text-xs text-[#A7B1C0]">
                        Rincian laporan pembeli dan status terkini listing target untuk peninjauan administrator.
                    </DialogDescription>
                </DialogHeader>

                <div v-if="selectedReport" class="space-y-4 text-xs">
                    <div class="flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-[#293443] bg-[#0B1019] p-3.5">
                        <div class="space-y-1">
                            <p class="text-[11px] text-[#A7B1C0]">Status Laporan</p>
                            <span
                                class="inline-flex rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase"
                                :class="reportStatusClass(selectedReport.status)"
                            >
                                {{ reportStatusLabel(selectedReport.status) }}
                            </span>
                        </div>
                        <div class="text-right space-y-1">
                            <p class="text-[11px] text-[#A7B1C0]">Waktu Masuk</p>
                            <p class="font-semibold text-white">
                                {{ formatDateTime(selectedReport.created_at) }}
                            </p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-3.5 space-y-1.5">
                            <p class="text-[11px] font-bold uppercase tracking-wider text-[#A7B1C0]">Pelapor</p>
                            <p class="font-bold text-white">{{ selectedReport.reporter.name }}</p>
                            <p class="font-mono text-[#A7B1C0]">NIM: {{ selectedReport.reporter.nim }}</p>
                            <p class="text-[11px] text-[#A7B1C0]">
                                Status sivitas: {{ selectedReport.reporter.status_mahasiswa }}
                            </p>
                        </div>

                        <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-3.5 space-y-1.5">
                            <p class="text-[11px] font-bold uppercase tracking-wider text-[#A7B1C0]">Alasan Pelaporan</p>
                            <p class="font-bold text-amber-300">{{ selectedReport.alasan_label }}</p>
                            <p class="text-[11px] text-[#A7B1C0]">
                                Kode: <span class="font-mono">{{ selectedReport.alasan }}</span>
                            </p>
                        </div>
                    </div>

                    <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-3.5 space-y-1.5">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-[#A7B1C0]">
                            Catatan Pelapor
                        </p>
                        <p
                            v-if="selectedReport.catatan"
                            class="text-xs text-white/90 whitespace-pre-line leading-relaxed"
                        >
                            {{ selectedReport.catatan }}
                        </p>
                        <p v-else class="text-xs text-[#A7B1C0]/70 italic">
                            Pelapor tidak menyertakan catatan tambahan.
                        </p>
                    </div>

                    <div v-if="selectedReport.listing" class="rounded-2xl border border-[#293443] bg-[#0B1019] p-3.5 space-y-3">
                        <div class="flex items-start justify-between gap-3">
                            <div class="space-y-1">
                                <p class="text-[11px] font-bold uppercase tracking-wider text-[#A7B1C0]">
                                    Listing Target
                                </p>
                                <p class="text-sm font-bold text-white">
                                    {{ selectedReport.listing.judul }}
                                </p>
                                <p class="text-[11px] text-[#A7B1C0]">
                                    {{ selectedReport.listing.brand_name }} • {{ selectedReport.listing.category_name }} • Model {{ selectedReport.listing.model }}
                                </p>
                            </div>
                            <span
                                class="inline-flex rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase shrink-0"
                                :class="listingStatusClass(selectedReport.listing.status)"
                            >
                                {{ listingStatusLabel(selectedReport.listing.status) }}
                            </span>
                        </div>

                        <div class="grid grid-cols-2 gap-y-1.5 text-[#A7B1C0] border-t border-[#293443] pt-2.5">
                            <span>Harga</span>
                            <span class="font-mono font-bold text-[#00EFA5]">{{ selectedReport.listing.harga_formatted }}</span>
                            <span>Penjual</span>
                            <span class="font-semibold text-white">{{ selectedReport.listing.seller_name }}</span>
                            <span>Status Lapak</span>
                            <span class="font-semibold uppercase text-white">{{ selectedReport.listing.lapak_status || '-' }}</span>
                            <span>Masa Sewa Berakhir</span>
                            <span class="text-white">{{ formatDateTime(selectedReport.listing.lapak_expires_at) }}</span>
                        </div>
                    </div>

                    <div class="rounded-2xl border border-amber-500/25 bg-amber-500/10 p-3 text-[11px] text-amber-100 leading-relaxed">
                        Meninjau atau menyelesaikan laporan ini tidak otomatis menyembunyikan atau memulihkan listing.
                        Jika ditemukan pelanggaran kriteria M1–M8, lakukan tindakan moderasi secara terpisah di halaman detail moderasi listing.
                    </div>

                    <DialogFooter class="flex flex-wrap items-center justify-between gap-2 sm:justify-between pt-2">
                        <Link
                            v-if="selectedReport.listing"
                            :href="moderationShow.url(selectedReport.listing.id)"
                            class="inline-flex items-center gap-1.5 text-xs font-semibold text-[#00EFA5] hover:underline"
                        >
                            <ShieldAlert class="h-3.5 w-3.5" />
                            <span>Periksa di Detail Moderasi Listing →</span>
                        </Link>
                        <span v-else />

                        <div class="flex items-center gap-2">
                            <button
                                v-if="canTransition(selectedReport) && selectedReport.allowed_next_status === 'ditinjau'"
                                type="button"
                                class="cursor-pointer rounded-xl border border-sky-500/40 bg-sky-500/15 px-3.5 py-2 text-xs font-semibold text-sky-300 hover:bg-sky-500/25"
                                @click="openStatusConfirm(selectedReport, 'ditinjau')"
                            >
                                Tandai Ditinjau
                            </button>
                            <button
                                v-if="canTransition(selectedReport) && selectedReport.allowed_next_status === 'selesai'"
                                type="button"
                                class="cursor-pointer rounded-xl bg-[#00EFA5] px-3.5 py-2 text-xs font-bold text-[#0B1019] hover:bg-[#00d693]"
                                @click="openStatusConfirm(selectedReport, 'selesai')"
                            >
                                Tandai Selesai
                            </button>
                            <button
                                type="button"
                                class="cursor-pointer rounded-xl border border-[#293443] bg-[#0B1019] px-3.5 py-2 text-xs font-semibold text-white hover:bg-white/5"
                                @click="handleDetailOpenChange(false)"
                            >
                                Tutup
                            </button>
                        </div>
                    </DialogFooter>
                </div>
            </DialogContent>
        </Dialog>

        <!-- Konfirmasi Perubahan Status Laporan Dialog -->
        <Dialog :open="confirmDialogOpen" @update:open="handleConfirmOpenChange">
            <DialogContent
                class="border-[#293443] bg-[#141D2A] text-white sm:max-w-md"
                :show-close-button="!statusForm.processing"
                @interact-outside="(event) => statusForm.processing && event.preventDefault()"
                @escape-key-down="(event) => statusForm.processing && event.preventDefault()"
            >
                <DialogHeader>
                    <DialogTitle class="text-lg font-extrabold text-white">
                        {{ confirmNextStatus === 'ditinjau' ? 'Tandai Laporan Sedang Ditinjau' : 'Selesaikan Penanganan Laporan' }}
                    </DialogTitle>
                    <DialogDescription class="text-xs text-[#A7B1C0]">
                        <template v-if="confirmNextStatus === 'ditinjau'">
                            Status laporan akan berubah menjadi Sedang Ditinjau. Laporan tetap terhitung aktif selama pemeriksaan berlangsung.
                        </template>
                        <template v-else>
                            Status laporan akan menjadi Selesai (final dan tidak dapat diaktifkan kembali). Tindakan ini tidak otomatis menyembunyikan listing.
                        </template>
                    </DialogDescription>
                </DialogHeader>

                <form v-if="confirmTarget" class="space-y-4 text-xs" @submit.prevent="submitStatusUpdate">
                    <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-3 space-y-1">
                        <p class="font-bold text-white">
                            Laporan #{{ confirmTarget.id }} — {{ confirmTarget.alasan_label }}
                        </p>
                        <p v-if="confirmTarget.listing" class="text-[#A7B1C0] truncate">
                            Listing: {{ confirmTarget.listing.judul }}
                        </p>
                        <p class="text-[11px] text-[#A7B1C0]">
                            Pelapor: {{ confirmTarget.reporter.name }} ({{ confirmTarget.reporter.nim }})
                        </p>
                    </div>

                    <p
                        v-if="statusForm.errors.status"
                        role="alert"
                        class="rounded-xl border border-red-500/30 bg-red-500/10 p-2.5 text-[11px] font-semibold text-red-300"
                    >
                        {{ statusForm.errors.status }}
                    </p>

                    <DialogFooter class="gap-2 sm:gap-2">
                        <button
                            type="button"
                            :disabled="statusForm.processing"
                            class="cursor-pointer rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs font-semibold text-white hover:bg-white/5 disabled:opacity-60"
                            @click="handleConfirmOpenChange(false)"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            :disabled="statusForm.processing"
                            class="inline-flex cursor-pointer items-center justify-center gap-2 rounded-xl bg-[#00EFA5] px-4 py-2 text-xs font-bold text-[#0B1019] hover:bg-[#00d693] disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            <Spinner v-if="statusForm.processing" class="h-3.5 w-3.5" />
                            <span>
                                {{
                                    statusForm.processing
                                        ? 'Menyimpan...'
                                        : confirmNextStatus === 'ditinjau'
                                            ? 'Konfirmasi Ditinjau'
                                            : 'Konfirmasi Selesai'
                                }}
                            </span>
                        </button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
