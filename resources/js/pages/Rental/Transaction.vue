<script setup lang="ts">
import { ref, onMounted, onUnmounted, computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import MarketplaceNavbar from '@/components/marketplace/MarketplaceNavbar.vue';
import MarketplaceFooter from '@/components/marketplace/MarketplaceFooter.vue';

interface TransactionData {
    id: number;
    order_id: string;
    status: string;
    jumlah: number;
    jumlah_formatted: string;
    durasi_hari: number;
    expires_at: string;
    tc_accepted_at: string;
    created_at?: string;
    plan: {
        id: number;
        nama: string;
        is_custom: boolean;
    };
    form_payload: {
        judul?: string;
        model?: string;
        prosesor?: string;
        ram_gb?: number;
        penyimpanan?: string;
        harga?: number;
        no_wa?: string;
        kondisi?: string;
        [key: string]: unknown;
    };
}

interface Props {
    transaction: TransactionData;
}

const props = defineProps<Props>();

// Countdown Timer logic
const timeLeft = ref('');
const isExpired = ref(false);
let timer: number | null = null;

const updateCountdown = () => {
    const expiry = new Date(props.transaction.expires_at).getTime();
    const now = new Date().getTime();
    const diff = expiry - now;

    if (diff <= 0) {
        timeLeft.value = 'Waktu pembayaran habis';
        isExpired.value = true;
        if (timer) clearInterval(timer);
        return;
    }

    const minutes = Math.floor((diff % (1000 * 60 * 60)) / (1000 * 60));
    const seconds = Math.floor((diff % (1000 * 60)) / 1000);
    timeLeft.value = `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
};

onMounted(() => {
    updateCountdown();
    timer = window.setInterval(updateCountdown, 1000);
});

onUnmounted(() => {
    if (timer) clearInterval(timer);
});

// Copy Order ID
const isCopied = ref(false);
const copyOrderId = async () => {
    try {
        await navigator.clipboard.writeText(props.transaction.order_id);
        isCopied.value = true;
        setTimeout(() => {
            isCopied.value = false;
        }, 2000);
    } catch {
        // Fallback
    }
};
</script>

<template>
    <Head :title="`Transaksi ${transaction.order_id} - KLiK PNP`" />

    <div class="min-h-screen flex flex-col bg-[#060A12] text-[#F7F9FB]">
        <MarketplaceNavbar />

        <main class="grow py-12 sm:py-20">
            <div class="mx-auto w-full max-w-3xl px-6 sm:px-8">
                <!-- Status Header Card -->
                <div class="rounded-3xl border border-white/10 bg-[#0E1522]/90 p-8 sm:p-10 backdrop-blur-md shadow-2xl text-center">
                    <!-- Status Icon -->
                    <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-amber-500/15 text-amber-400 border border-amber-500/30 mb-6">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-8 w-8 animate-pulse" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                    </div>

                    <span class="inline-flex items-center gap-1.5 rounded-full border border-amber-500/30 bg-amber-500/10 px-4 py-1 text-xs font-bold text-amber-300">
                        Menunggu Pembayaran (Pending)
                    </span>

                    <h1 class="mt-4 text-2xl sm:text-3xl font-black text-white tracking-tight">
                        Selesaikan Pembayaran Sewa Lapak
                    </h1>
                    <p class="mt-2 text-xs sm:text-sm text-[#A4AEBB] max-w-md mx-auto">
                        Selesaikan pembayaran sebelum batas waktu berakhir untuk mengaktifkan lapak dan menerbitkan listing laptop kamu.
                    </p>

                    <!-- Countdown Box -->
                    <div class="mt-6 inline-flex flex-col items-center justify-center rounded-2xl border border-amber-500/30 bg-black/40 px-8 py-4">
                        <span class="text-[11px] font-semibold uppercase tracking-wider text-[#A4AEBB]">
                            Sisa Waktu Pembayaran
                        </span>
                        <span class="text-3xl sm:text-4xl font-mono font-black text-amber-400 tracking-wider mt-1">
                            {{ timeLeft }}
                        </span>
                        <span class="text-[11px] text-[#A4AEBB] mt-1">
                            Batas: {{ new Date(transaction.expires_at).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }) }} WIB
                        </span>
                    </div>

                    <!-- Order ID & Amount Grid -->
                    <div class="mt-8 grid grid-cols-1 sm:grid-cols-2 gap-4 text-left">
                        <div class="rounded-2xl border border-white/10 bg-black/40 p-4">
                            <span class="text-xs text-[#A4AEBB] block">Nomor Order ID:</span>
                            <div class="flex items-center justify-between mt-1">
                                <span class="font-mono text-base font-bold text-white">{{ transaction.order_id }}</span>
                                <button
                                    type="button"
                                    @click="copyOrderId"
                                    class="text-xs text-[#00EFA5] hover:underline font-semibold"
                                >
                                    {{ isCopied ? 'Tersalin ✓' : 'Salin' }}
                                </button>
                            </div>
                        </div>

                        <div class="rounded-2xl border border-white/10 bg-black/40 p-4">
                            <span class="text-xs text-[#A4AEBB] block">Total Pembayaran:</span>
                            <span class="text-xl font-black text-[#00EFA5] block mt-1">
                                {{ transaction.jumlah_formatted }}
                            </span>
                        </div>
                    </div>

                    <!-- Ringkasan Paket & Listing -->
                    <div class="mt-6 rounded-2xl border border-white/10 bg-black/30 p-6 text-left space-y-4">
                        <div class="flex justify-between items-center border-b border-white/5 pb-3">
                            <span class="text-xs text-[#A4AEBB]">Paket Sewa:</span>
                            <span class="text-sm font-bold text-white">
                                {{ transaction.plan.nama }} ({{ transaction.durasi_hari }} Hari Sewa)
                            </span>
                        </div>

                        <div class="flex justify-between items-center border-b border-white/5 pb-3">
                            <span class="text-xs text-[#A4AEBB]">Judul Laptop:</span>
                            <span class="text-sm font-bold text-white truncate max-w-[280px]">
                                {{ transaction.form_payload.judul || '-' }}
                            </span>
                        </div>

                        <div class="flex justify-between items-center border-b border-white/5 pb-3">
                            <span class="text-xs text-[#A4AEBB]">Harga Jual Laptop:</span>
                            <span class="text-sm font-bold text-[#00EFA5]">
                                Rp{{ (transaction.form_payload.harga || 0).toLocaleString('id-ID') }}
                            </span>
                        </div>

                        <div class="flex justify-between items-center">
                            <span class="text-xs text-[#A4AEBB]">Nomor WhatsApp Penjual:</span>
                            <span class="text-sm font-semibold text-white font-mono">
                                {{ transaction.form_payload.no_wa || '-' }}
                            </span>
                        </div>
                    </div>

                    <!-- Notice Section -->
                    <div class="mt-6 rounded-2xl border border-white/10 bg-white/5 p-4 text-xs text-[#A4AEBB] text-left leading-relaxed">
                        <strong class="text-white block mb-1">Informasi Penerbitan Listing:</strong>
                        Sesuai standar operasional KLiK (PRD FR-20, FR-22), lapak digital dan listing laptop Anda akan otomatis terbit di katalog publik segera setelah pembayaran terkonfirmasi oleh sistem payment gateway.
                    </div>

                    <!-- Actions -->
                    <div class="mt-8 flex flex-col sm:flex-row items-center justify-center gap-4">
                        <Link
                            href="/dashboard"
                            class="w-full sm:w-auto rounded-full border border-white/20 bg-black/40 px-8 py-3.5 text-xs font-bold text-white hover:bg-white/10 transition"
                        >
                            Kembali ke Dashboard
                        </Link>
                        <Link
                            href="/katalog"
                            class="w-full sm:w-auto rounded-full bg-[#00EFA5] px-8 py-3.5 text-xs font-extrabold text-[#0B101A] shadow-[0_0_20px_rgba(0,239,165,0.3)] hover:bg-[#00d694] transition"
                        >
                            Jelajahi Katalog
                        </Link>
                    </div>
                </div>
            </div>
        </main>

        <MarketplaceFooter />
    </div>
</template>
