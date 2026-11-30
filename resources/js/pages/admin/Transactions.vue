<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

interface TransactionItem {
    id: number;
    order_id: string;
    user_name: string;
    user_nim: string;
    plan_nama: string;
    jumlah: number;
    jumlah_formatted: string;
    durasi_hari: number;
    status: string;
    gateway_status: string;
    payment_type: string;
    perlu_tinjauan: boolean;
    review_reason: string | null;
    created_at: string | null;
    paid_at: string | null;
}

interface PaginatedTransactions {
    data: TransactionItem[];
    links: { url: string | null; label: string; active: boolean }[];
    current_page: number;
    last_page: number;
    total: number;
}

interface Props {
    transactions: PaginatedTransactions;
    filters: {
        status?: string;
        perlu_tinjauan?: string;
        search?: string;
    };
    stats: {
        total_perlu_tinjauan: number;
        total_paid: number;
        total_pending: number;
    };
}

const props = defineProps<Props>();

const search = ref(props.filters.search || '');
const statusFilter = ref(props.filters.status || '');
const perluTinjauanFilter = ref(props.filters.perlu_tinjauan || '');

const applyFilters = () => {
    router.get(
        '/admin/transaksi',
        {
            search: search.value || undefined,
            status: statusFilter.value || undefined,
            perlu_tinjauan: perluTinjauanFilter.value || undefined,
        },
        { preserveState: true, replace: true }
    );
};
</script>

<template>
    <Head title="Admin - Daftar Transaksi KLiK" />

    <div class="min-h-screen bg-[#0B1019] text-[#FFFFFF] flex">
        <!-- Sidebar Admin -->
        <aside class="w-64 border-r border-[#293443] bg-[#141D2A] p-6 flex flex-col justify-between shrink-0">
            <div>
                <div class="text-2xl font-black text-white tracking-wider mb-8">
                    KL<span class="text-[#00EFA5]">i</span>K <span class="text-xs text-[#00EFA5] font-mono">ADMIN</span>
                </div>
                <nav class="space-y-2">
                    <Link href="/admin" class="flex items-center gap-3 px-4 py-2.5 rounded-xl text-xs font-semibold text-[#A7B1C0] hover:text-white hover:bg-white/5 transition">
                        Validasi Akun
                    </Link>
                    <Link href="/admin/transaksi" class="flex items-center gap-3 px-4 py-2.5 rounded-xl text-xs font-bold bg-[#00EFA5]/15 text-[#00EFA5] border border-[#00EFA5]/30">
                        Transaksi (FR-64)
                    </Link>
                    <Link href="/admin/paket" class="flex items-center gap-3 px-4 py-2.5 rounded-xl text-xs font-semibold text-[#A7B1C0] hover:text-white hover:bg-white/5 transition">
                        Kelola Paket (FR-63)
                    </Link>
                    <Link href="/admin/kategori-merek" class="flex items-center gap-3 px-4 py-2.5 rounded-xl text-xs font-semibold text-[#A7B1C0] hover:text-white hover:bg-white/5 transition">
                        Kategori & Merek (FR-65)
                    </Link>
                </nav>
            </div>
            <div>
                <Link href="/dashboard" class="text-xs text-[#A7B1C0] hover:underline">Kembali ke Dashboard Penjual</Link>
            </div>
        </aside>

        <!-- Main Content -->
        <main class="grow p-8 overflow-y-auto">
            <div class="max-w-6xl mx-auto">
                <div class="flex items-center justify-between mb-8">
                    <div>
                        <h1 class="text-2xl font-extrabold text-white">Daftar Transaksi Sewa Lapak</h1>
                        <p class="text-xs text-[#A7B1C0] mt-1">Audit status pembayaran, nominal gateway, dan transaksi yang memerlukan tinjauan.</p>
                    </div>

                    <!-- Filter Perlu Tinjauan Alert Pill -->
                    <button
                        type="button"
                        @click="perluTinjauanFilter = perluTinjauanFilter === 'ya' ? '' : 'ya'; applyFilters();"
                        class="rounded-2xl px-4 py-2 text-xs font-bold border transition flex items-center gap-2"
                        :class="perluTinjauanFilter === 'ya' ? 'bg-amber-500/20 border-amber-500 text-amber-300' : 'bg-[#141D2A] border-[#293443] text-[#A7B1C0] hover:text-white'"
                    >
                        <span>⚠ Perlu Tinjauan Manual ({{ stats.total_perlu_tinjauan }})</span>
                    </button>
                </div>

                <!-- Filters Bar -->
                <div class="rounded-2xl border border-[#293443] bg-[#141D2A] p-4 mb-6 flex flex-wrap gap-4 items-center justify-between">
                    <input
                        v-model="search"
                        @keyup.enter="applyFilters"
                        placeholder="Cari Order ID, Nama, atau NIM..."
                        class="rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs text-white grow max-w-sm"
                    />

                    <div class="flex items-center gap-3">
                        <select v-model="statusFilter" @change="applyFilters" class="rounded-xl border border-[#293443] bg-[#0B1019] px-3 py-2 text-xs text-white">
                            <option value="">Semua Status</option>
                            <option value="pending">Pending</option>
                            <option value="paid">Paid</option>
                            <option value="expire">Expire</option>
                            <option value="cancel">Cancel</option>
                            <option value="failed">Failed</option>
                        </select>

                        <button type="button" @click="applyFilters" class="rounded-xl bg-[#00EFA5] px-4 py-2 text-xs font-bold text-[#0B1019]">
                            Terapkan
                        </button>
                    </div>
                </div>

                <!-- Table -->
                <div class="rounded-3xl border border-[#293443] bg-[#141D2A] overflow-hidden">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-[#0B1019] text-[#A7B1C0] uppercase text-[10px] tracking-wider border-b border-[#293443]">
                            <tr>
                                <th class="p-4">Order ID & Waktu</th>
                                <th class="p-4">Mahasiswa</th>
                                <th class="p-4">Paket & Durasi</th>
                                <th class="p-4">Jumlah</th>
                                <th class="p-4">Status Lokal</th>
                                <th class="p-4">Gateway</th>
                                <th class="p-4">Tinjauan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#293443]">
                            <tr v-for="t in transactions.data" :key="t.id" class="hover:bg-white/5 transition">
                                <td class="p-4">
                                    <span class="font-mono font-bold text-white block">{{ t.order_id }}</span>
                                    <span class="text-[10px] text-[#A7B1C0]">{{ t.created_at ? new Date(t.created_at).toLocaleString('id-ID') : '-' }}</span>
                                </td>
                                <td class="p-4">
                                    <span class="font-bold text-white block">{{ t.user_name }}</span>
                                    <span class="text-[11px] font-mono text-[#A7B1C0]">{{ t.user_nim }}</span>
                                </td>
                                <td class="p-4">
                                    <span class="text-white block">{{ t.plan_nama }}</span>
                                    <span class="text-[10px] text-[#A7B1C0]">{{ t.durasi_hari }} Hari</span>
                                </td>
                                <td class="p-4 font-mono font-bold text-[#00EFA5]">
                                    {{ t.jumlah_formatted }}
                                </td>
                                <td class="p-4">
                                    <span
                                        class="rounded px-2 py-0.5 text-[10px] font-bold uppercase"
                                        :class="{
                                            'bg-[#00EFA5]/15 text-[#00EFA5]': t.status === 'paid',
                                            'bg-amber-500/15 text-amber-300': t.status === 'pending',
                                            'bg-red-500/15 text-red-300': t.status === 'expire' || t.status === 'cancel' || t.status === 'failed'
                                        }"
                                    >
                                        {{ t.status }}
                                    </span>
                                </td>
                                <td class="p-4 font-mono text-[#A7B1C0]">
                                    {{ t.gateway_status }}
                                </td>
                                <td class="p-4">
                                    <div v-if="t.perlu_tinjauan" class="text-amber-300">
                                        <span class="font-bold block">⚠ Perlu Tinjauan</span>
                                        <span class="text-[10px] block max-w-xs text-amber-200/80">{{ t.review_reason }}</span>
                                    </div>
                                    <span v-else class="text-white/40">-</span>
                                </td>
                            </tr>
                            <tr v-if="transactions.data.length === 0">
                                <td colspan="7" class="p-8 text-center text-[#A7B1C0]">Tidak ada transaksi ditemukan.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>
</template>
