<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, ExternalLink, FileText } from '@lucide/vue';
import AdminSidebar from '@/components/admin/AdminSidebar.vue';
import { index as appealsIndex } from '@/routes/admin/appeals';

interface HistoryItem {
    id: number;
    nomor_banding: number;
    status: 'menunggu' | 'diterima' | 'ditolak';
    alasan: string;
    submitted_at_formatted: string;
    decided_at_formatted: string | null;
    decided_by_name: string | null;
    catatan_admin: string | null;
    has_bukti: boolean;
    bukti_url: string | null;
}

defineProps<{
    feature_enabled: boolean;
    appeal: {
        id: number;
        moderation_action_id: number;
        nomor_banding: number;
        status: 'menunggu' | 'diterima' | 'ditolak';
        alasan: string;
        submitted_at_formatted: string;
        decided_at_formatted: string | null;
        decided_by_name: string | null;
        catatan_admin: string | null;
        has_bukti: boolean;
        bukti_url: string | null;
    };
    moderation: {
        id: number;
        kode_alasan: string;
        alasan: string;
        status: string;
        hidden_at_formatted: string;
        hide_admin_name: string | null;
        resolved_at_formatted: string | null;
        resolved_by_name: string | null;
    } | null;
    listing: {
        id: number;
        judul: string;
        brand_nama: string;
        category_nama: string;
        model: string;
        prosesor: string;
        ram_gb: number;
        penyimpanan: string;
        harga_formatted: string;
        kondisi: string;
        deskripsi: string;
        status: string;
        updated_at_formatted: string | null;
        moderation_url: string;
    } | null;
    lapak: {
        id: number;
        status: string;
        has_adequate_tc_version: boolean;
    } | null;
    seller: {
        name: string;
        nim: string | null;
    } | null;
    actor_separation: {
        is_same_as_hide_admin: boolean;
        has_other_active_admin: boolean;
        is_preferred_actor: boolean;
        is_fallback: boolean;
        warning: string | null;
    } | null;
    history: HistoryItem[];
}>();
</script>

<template>
    <div class="min-h-screen bg-[#0B1019] text-[#E6ECF5] flex flex-col lg:flex-row">
        <Head :title="`Inspeksi Banding #${appeal.nomor_banding} — Admin KLiK`" />

        <AdminSidebar active-page="appeals" />

        <main class="flex-1 min-w-0 p-4 sm:p-6 lg:p-8 space-y-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <Link
                    :href="appealsIndex.url()"
                    class="inline-flex items-center gap-2 text-xs font-semibold text-[#A7B1C0] hover:text-white"
                >
                    <ArrowLeft class="h-4 w-4" />
                    <span>Kembali ke Antrean Banding</span>
                </Link>

                <Link
                    v-if="listing?.moderation_url"
                    :href="listing.moderation_url"
                    class="inline-flex items-center gap-1.5 rounded-xl border border-white/15 bg-white/5 px-3.5 py-2 text-xs font-semibold text-white hover:bg-white/10 transition"
                >
                    <ExternalLink class="h-3.5 w-3.5 text-[#00EFA5]" />
                    <span>Buka Detail Moderasi</span>
                </Link>
            </div>

            <!-- Peringatan Pemisahan Aktor -->
            <div
                v-if="actor_separation?.warning"
                class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs text-amber-200"
            >
                {{ actor_separation.warning }}
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <!-- Detail Pengajuan Banding -->
                <section class="rounded-2xl border border-[#293443] bg-[#141D2A] p-5 space-y-4">
                    <div class="flex items-center justify-between gap-2">
                        <h1 class="text-lg font-extrabold text-white">Banding #{{ appeal.nomor_banding }}</h1>
                        <span class="rounded-md border border-sky-400/30 bg-sky-500/15 px-2.5 py-0.5 text-xs font-bold text-sky-300">
                            {{ appeal.status }}
                        </span>
                    </div>

                    <div class="text-xs text-[#A7B1C0] space-y-1">
                        <p>Penjual: <strong class="text-white">{{ seller?.name ?? '-' }}</strong> <span v-if="seller?.nim">({{ seller.nim }})</span></p>
                        <p>Diajukan: {{ appeal.submitted_at_formatted }}</p>
                        <p v-if="moderation">Tindakan Moderasi: <strong class="text-amber-300">{{ moderation.kode_alasan }}</strong> — {{ moderation.alasan }}</p>
                    </div>

                    <div class="rounded-xl border border-white/10 bg-[#0B1019] p-4">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-[#A7B1C0] mb-1.5">Alasan Banding Penjual</p>
                        <p class="text-xs text-white whitespace-pre-line leading-relaxed">{{ appeal.alasan }}</p>
                    </div>

                    <div>
                        <a
                            v-if="appeal.has_bukti && appeal.bukti_url"
                            :href="appeal.bukti_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-2 rounded-xl bg-[#00EFA5]/15 border border-[#00EFA5]/40 px-4 py-2.5 text-xs font-bold text-[#00EFA5] hover:bg-[#00EFA5]/25 transition"
                        >
                            <FileText class="h-4 w-4" />
                            <span>Buka Bukti Privat</span>
                        </a>
                        <p v-else class="text-xs text-[#A7B1C0]">Penjual tidak melampirkan file bukti.</p>
                    </div>
                </section>

                <!-- Ringkasan Listing Terkini (yang diedit penjual) -->
                <section v-if="listing" class="rounded-2xl border border-[#293443] bg-[#141D2A] p-5 space-y-3">
                    <h2 class="text-sm font-extrabold uppercase tracking-wider text-white">Listing Terkini</h2>
                    <p class="text-base font-bold text-white">{{ listing.judul }}</p>
                    <p class="text-sm font-extrabold text-[#00EFA5] font-mono">{{ listing.harga_formatted }}</p>
                    <dl class="grid grid-cols-2 gap-2 text-xs pt-2 border-t border-white/10">
                        <div><dt class="text-[#A7B1C0]">Merek / Kategori</dt><dd class="text-white font-semibold">{{ listing.brand_nama }} &bull; {{ listing.category_nama }}</dd></div>
                        <div><dt class="text-[#A7B1C0]">Model</dt><dd class="text-white font-semibold">{{ listing.model }}</dd></div>
                        <div><dt class="text-[#A7B1C0]">Prosesor</dt><dd class="text-white font-semibold">{{ listing.prosesor }}</dd></div>
                        <div><dt class="text-[#A7B1C0]">RAM / Storage</dt><dd class="text-white font-semibold">{{ listing.ram_gb }} GB / {{ listing.penyimpanan }}</dd></div>
                    </dl>
                    <p class="text-xs text-[#D5DCE6] whitespace-pre-line pt-2 border-t border-white/10">{{ listing.deskripsi }}</p>
                    <p v-if="listing.updated_at_formatted" class="text-[11px] text-[#A7B1C0]">
                        Terakhir diperbarui: {{ listing.updated_at_formatted }}
                    </p>
                </section>
            </div>

            <!-- Histori Banding Read-Only pada Siklus Ini -->
            <section class="rounded-2xl border border-[#293443] bg-[#141D2A] p-5 space-y-3">
                <h2 class="text-sm font-extrabold uppercase tracking-wider text-white">
                    Riwayat Banding Siklus Moderasi ({{ history.length }})
                </h2>
                <div class="space-y-3">
                    <div
                        v-for="item in history"
                        :key="item.id"
                        class="rounded-xl border border-white/10 bg-[#0B1019] p-4 space-y-2"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="text-xs font-bold text-white">Banding #{{ item.nomor_banding }} ({{ item.status }})</span>
                            <span class="text-[11px] text-[#A7B1C0]">Diajukan {{ item.submitted_at_formatted }}</span>
                        </div>
                        <p class="text-xs text-white/90 whitespace-pre-line">{{ item.alasan }}</p>
                        <p v-if="item.catatan_admin" class="text-xs text-[#D5DCE6]">
                            <strong class="text-white">Catatan Admin ({{ item.decided_by_name ?? '-' }}):</strong> {{ item.catatan_admin }}
                        </p>
                    </div>
                </div>
            </section>
        </main>
    </div>
</template>
