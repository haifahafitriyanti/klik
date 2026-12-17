<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ExternalLink, Eye, FileText, Search } from '@lucide/vue';
import { ref } from 'vue';
import AdminSidebar from '@/components/admin/AdminSidebar.vue';
import { index as appealsIndex } from '@/routes/admin/appeals';

interface AppealRow {
    id: number;
    moderation_action_id: number;
    nomor_banding: number;
    status: 'menunggu' | 'diterima' | 'ditolak';
    alasan: string;
    submitted_at: string;
    submitted_at_formatted: string;
    decided_at_formatted: string | null;
    decided_by_name: string | null;
    catatan_admin: string | null;
    has_bukti: boolean;
    bukti_url: string | null;
    detail_url: string;
    listing: {
        id: number;
        judul: string;
        harga_formatted: string;
        status: string;
        moderation_url: string;
    } | null;
    seller: {
        name: string;
        nim: string | null;
    } | null;
    moderation: {
        kode_alasan: string;
        status: string;
        hide_admin_name: string | null;
    } | null;
    actor_separation: {
        is_same_as_hide_admin: boolean;
        is_preferred_actor: boolean;
        is_fallback: boolean;
    };
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

const props = defineProps<{
    stats: {
        total_menunggu: number;
        total_diterima: number;
        total_ditolak: number;
    };
    appeals: {
        data: AppealRow[];
        links: PaginationLink[];
        total: number;
    };
    filters: {
        status: string;
        search: string;
    };
    feature_enabled: boolean;
}>();

const searchQuery = ref(props.filters.search);

const applyFilter = (status: string) => {
    router.get(
        appealsIndex.url(),
        {
            status,
            search: searchQuery.value.trim() || undefined,
        },
        { preserveState: true, replace: true },
    );
};

const handleSearch = () => {
    applyFilter(props.filters.status);
};

const statusOptions = [
    { key: 'menunggu', label: 'Menunggu' },
    { key: 'diterima', label: 'Diterima' },
    { key: 'ditolak', label: 'Ditolak' },
    { key: 'semua', label: 'Semua' },
];
</script>

<template>
    <div class="min-h-screen bg-[#0B1019] text-[#E6ECF5] flex flex-col lg:flex-row">
        <Head title="Antrean Banding Listing — Admin KLiK" />

        <AdminSidebar active-page="appeals" />

        <main class="flex-1 min-w-0 p-4 sm:p-6 lg:p-8 space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h1 class="text-xl sm:text-2xl font-extrabold text-white">
                        Antrean Banding Listing
                    </h1>
                    <p class="text-xs text-[#A7B1C0] mt-1">
                        Inspeksi pengajuan banding penjual, bukti privat, dan riwayat keputusan moderasi.
                    </p>
                </div>
                <span
                    v-if="!feature_enabled"
                    class="inline-flex items-center rounded-xl border border-amber-500/30 bg-amber-500/10 px-3 py-1.5 text-xs font-bold text-amber-300"
                >
                    Feature Flag Banding: OFF (Mode Read-Only)
                </span>
            </div>

            <!-- Ringkasan Statistik -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div class="rounded-2xl border border-[#293443] bg-[#141D2A] p-4">
                    <p class="text-xs text-[#A7B1C0]">Menunggu Peninjauan</p>
                    <p class="text-2xl font-black text-sky-300 mt-1 font-mono">{{ stats.total_menunggu }}</p>
                </div>
                <div class="rounded-2xl border border-[#293443] bg-[#141D2A] p-4">
                    <p class="text-xs text-[#A7B1C0]">Banding Diterima</p>
                    <p class="text-2xl font-black text-[#00EFA5] mt-1 font-mono">{{ stats.total_diterima }}</p>
                </div>
                <div class="rounded-2xl border border-[#293443] bg-[#141D2A] p-4">
                    <p class="text-xs text-[#A7B1C0]">Banding Ditolak</p>
                    <p class="text-2xl font-black text-rose-300 mt-1 font-mono">{{ stats.total_ditolak }}</p>
                </div>
            </div>

            <!-- Filter & Pencarian -->
            <div class="rounded-2xl border border-[#293443] bg-[#141D2A] p-4 flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        v-for="opt in statusOptions"
                        :key="opt.key"
                        type="button"
                        @click="applyFilter(opt.key)"
                        :class="
                            filters.status === opt.key
                                ? 'rounded-xl bg-[#00EFA5]/15 border border-[#00EFA5]/40 px-3.5 py-2 text-xs font-bold text-[#00EFA5]'
                                : 'rounded-xl bg-[#0B1019] border border-[#293443] px-3.5 py-2 text-xs font-semibold text-[#A7B1C0] hover:text-white'
                        "
                    >
                        {{ opt.label }}
                    </button>
                </div>

                <form @submit.prevent="handleSearch" class="flex items-center gap-2 w-full md:w-80">
                    <div class="relative flex-1">
                        <Search class="h-4 w-4 text-[#A7B1C0] absolute left-3 top-1/2 -translate-y-1/2" />
                        <input
                            v-model="searchQuery"
                            type="text"
                            placeholder="Cari judul, penjual, NIM, alasan..."
                            class="w-full rounded-xl border border-[#293443] bg-[#0B1019] pl-9 pr-3 py-2 text-xs text-white focus:border-[#00EFA5] focus:outline-none"
                        />
                    </div>
                    <button
                        type="submit"
                        class="rounded-xl bg-[#00EFA5] px-4 py-2 text-xs font-extrabold text-[#0B1019] hover:bg-[#00d694] transition"
                    >
                        Cari
                    </button>
                </form>
            </div>

            <!-- Daftar Antrean -->
            <div class="space-y-3">
                <div
                    v-if="appeals.data.length === 0"
                    class="rounded-2xl border border-dashed border-[#293443] bg-[#141D2A]/60 p-10 text-center text-xs text-[#A7B1C0]"
                >
                    Tidak ada data pengajuan banding untuk filter saat ini.
                </div>

                <div
                    v-for="item in appeals.data"
                    :key="item.id"
                    class="rounded-2xl border border-[#293443] bg-[#141D2A] p-4 sm:p-5 flex flex-col lg:flex-row lg:items-center justify-between gap-4"
                >
                    <div class="space-y-2 min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-xs font-extrabold text-white">Banding #{{ item.nomor_banding }}</span>
                            <span
                                class="inline-flex rounded-md px-2 py-0.5 text-[10px] font-bold border"
                                :class="{
                                    'border-sky-400/30 bg-sky-500/15 text-sky-300': item.status === 'menunggu',
                                    'border-[#00EFA5]/30 bg-[#00EFA5]/10 text-[#00EFA5]': item.status === 'diterima',
                                    'border-rose-500/30 bg-rose-500/15 text-rose-300': item.status === 'ditolak',
                                }"
                            >
                                {{ item.status }}
                            </span>
                            <span
                                v-if="item.moderation?.kode_alasan"
                                class="inline-flex rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[10px] font-bold text-amber-300"
                            >
                                {{ item.moderation.kode_alasan }}
                            </span>
                            <span
                                v-if="item.actor_separation.is_same_as_hide_admin"
                                class="inline-flex rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[10px] font-semibold text-amber-200"
                            >
                                {{ item.actor_separation.is_fallback ? 'Fallback 1 Admin' : 'Admin Hide Sama' }}
                            </span>
                            <span class="text-[11px] text-[#A7B1C0]">
                                Diajukan {{ item.submitted_at_formatted }}
                            </span>
                        </div>

                        <h2 class="text-sm font-bold text-white truncate">
                            {{ item.listing?.judul ?? 'Listing tidak tersedia' }}
                        </h2>

                        <p class="text-xs text-[#A7B1C0]">
                            Penjual: <strong class="text-white">{{ item.seller?.name ?? '-' }}</strong>
                            <span v-if="item.seller?.nim"> ({{ item.seller.nim }})</span>
                            <span v-if="item.moderation?.hide_admin_name">
                                &bull; Admin Hide: {{ item.moderation.hide_admin_name }}
                            </span>
                        </p>

                        <p class="text-xs text-[#D5DCE6] line-clamp-2">{{ item.alasan }}</p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 shrink-0">
                        <a
                            v-if="item.has_bukti && item.bukti_url"
                            :href="item.bukti_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1.5 rounded-xl border border-white/15 bg-white/5 px-3 py-2 text-xs font-semibold text-white hover:bg-white/10 transition"
                        >
                            <FileText class="h-3.5 w-3.5 text-[#00EFA5]" />
                            <span>Bukti</span>
                        </a>

                        <Link
                            v-if="item.listing?.moderation_url"
                            :href="item.listing.moderation_url"
                            class="inline-flex items-center gap-1.5 rounded-xl border border-white/15 bg-white/5 px-3 py-2 text-xs font-semibold text-[#A7B1C0] hover:text-white transition"
                        >
                            <ExternalLink class="h-3.5 w-3.5" />
                            <span>Moderasi</span>
                        </Link>

                        <Link
                            :href="item.detail_url"
                            class="inline-flex items-center gap-1.5 rounded-xl bg-[#00EFA5] px-3.5 py-2 text-xs font-extrabold text-[#0B1019] hover:bg-[#00d694] transition"
                        >
                            <Eye class="h-3.5 w-3.5" />
                            <span>Inspeksi</span>
                        </Link>
                    </div>
                </div>
            </div>

            <!-- Pagination -->
            <div v-if="appeals.links.length > 3" class="flex flex-wrap items-center justify-center gap-2 pt-2">
                <template v-for="(link, idx) in appeals.links" :key="idx">
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        :class="
                            link.active
                                ? 'rounded-lg bg-[#00EFA5] px-3 py-1.5 text-xs font-extrabold text-[#0B1019]'
                                : 'rounded-lg border border-[#293443] bg-[#141D2A] px-3 py-1.5 text-xs font-semibold text-[#A7B1C0] hover:text-white'
                        "
                        v-html="link.label"
                    />
                    <span
                        v-else
                        class="rounded-lg border border-[#293443]/50 px-3 py-1.5 text-xs text-[#A7B1C0]/40"
                        v-html="link.label"
                    />
                </template>
            </div>
        </main>
    </div>
</template>
