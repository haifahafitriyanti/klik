<script setup lang="ts">
import { ref, onMounted, onUnmounted, computed, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import FlashAlert from '@/components/marketplace/FlashAlert.vue';
import MarketplaceNavbar from '@/components/marketplace/MarketplaceNavbar.vue';
import MarketplaceFooter from '@/components/marketplace/MarketplaceFooter.vue';
import { create as rentalCreate } from '@/routes/rental';
import { cancel as cancelTransactionRoute } from '@/routes/rental/transaction';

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
    paid_at?: string | null;
    payment_type?: string | null;
    plan: {
        id: number;
        nama: string;
        is_custom: boolean;
    };
    form_payload?: {
        judul?: string;
        model?: string;
        prosesor?: string;
        ram_gb?: number;
        penyimpanan?: string;
        harga?: number;
        no_wa?: string;
        kondisi?: string;
        [key: string]: unknown;
    } | null;
}

interface Props {
    transaction: TransactionData;
    snapToken?: string | null;
    snapJsUrl?: string;
    clientKey?: string;
    paymentMode?: 'midtrans' | 'simulasi';
    isProduction?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
    snapToken: null,
    snapJsUrl: 'https://app.sandbox.midtrans.com/snap/snap.js',
    clientKey: '',
    paymentMode: 'midtrans',
    isProduction: false,
});

// UI alert / notification state from Snap Callbacks (PRD 10.1 & FR-20: Client callbacks DO NOT alter database status)
const clientNotice = ref<{
    type: 'success' | 'pending' | 'warning' | 'error' | null;
    message: string;
}>({
    type: null,
    message: '',
});

const isCheckingStatus = ref(false);
const isSimulatingPayment = ref(false);
const isCancelling = ref(false);
const isSnapLoading = ref(false);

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

// Snap.js dynamic loader
const loadSnapScript = () => {
    if (typeof window !== 'undefined' && (window as unknown as { snap?: unknown }).snap) {
        return;
    }

    const existingScript = document.getElementById('midtrans-snap-script');
    if (!existingScript) {
        const script = document.createElement('script');
        script.id = 'midtrans-snap-script';
        script.src = props.snapJsUrl;
        if (props.clientKey) {
            script.setAttribute('data-client-key', props.clientKey);
        }
        script.async = true;
        document.body.appendChild(script);
    }
};

onMounted(() => {
    updateCountdown();
    timer = window.setInterval(updateCountdown, 1000);
    loadSnapScript();
});

onUnmounted(() => {
    if (timer) clearInterval(timer);
});

// Pay with Midtrans Snap
const payWithSnap = () => {
    if (!props.snapToken) {
        clientNotice.value = {
            type: 'error',
            message: 'Snap Token belum tersedia. Silakan muat ulang halaman atau hubungi administrator.',
        };
        return;
    }

    const snap = (window as unknown as { snap?: { pay: (token: string, callbacks: Record<string, unknown>) => void } }).snap;
    if (!snap) {
        clientNotice.value = {
            type: 'error',
            message: 'Payment gateway Snap.js sedang dimuat. Harap tunggu beberapa detik lalu coba lagi.',
        };
        return;
    }

    isSnapLoading.value = true;

    snap.pay(props.snapToken, {
        onSuccess: (result: unknown) => {
            isSnapLoading.value = false;
            // PRD 10.1: Callback browser HANYA mengubah tampilan, tidak mengubah status di database langsung
            clientNotice.value = {
                type: 'success',
                message: 'Pembayaran berhasil dikonfirmasi di layar. Sistem sedang memproses aktivasi lapak melalui webhook...',
            };
            // Reload prop data from server to read confirmed status from DB
            checkStatus();
        },
        onPending: (result: unknown) => {
            isSnapLoading.value = false;
            clientNotice.value = {
                type: 'pending',
                message: 'Transaksi menunggu penyelesaian pembayaran. Silakan selesaikan pembayaran pada e-wallet atau QRIS Anda.',
            };
            checkStatus();
        },
        onError: (result: unknown) => {
            isSnapLoading.value = false;
            clientNotice.value = {
                type: 'error',
                message: 'Terjadi kendala pada proses pembayaran. Silakan coba kembali atau gunakan metode pembayaran lain.',
            };
        },
        onClose: () => {
            isSnapLoading.value = false;
            // FR-20: Menutup jendela Snap membatalkan alur checkout di UI & mengajukan pembatalan ke backend
            handleCancelCheckout(false);
        },
    });
};

// Check latest status from server
const checkStatus = () => {
    isCheckingStatus.value = true;
    router.reload({
        only: ['transaction'],
        onFinish: () => {
            isCheckingStatus.value = false;
        },
    });
};

// FR-28 Demo Simulasi Pembayaran
const handleSimulationPayment = () => {
    if (props.isProduction) return;

    if (!confirm('Simulasikan pembayaran sukses untuk order ini? (FR-28 Demo Backup)')) {
        return;
    }

    isSimulatingPayment.value = true;
    router.post(
        `/sewa-lapak/transaksi/${props.transaction.order_id}/simulasi-bayar`,
        {},
        {
            onSuccess: () => {
                clientNotice.value = {
                    type: 'success',
                    message: 'Simulasi pembayaran sukses! Status transaksi kini telah diperbarui menjadi PAID.',
                };
            },
            onError: (err) => {
                clientNotice.value = {
                    type: 'error',
                    message: Object.values(err)[0] as string || 'Gagal menjalankan simulasi pembayaran.',
                };
            },
            onFinish: () => {
                isSimulatingPayment.value = false;
            },
        }
    );
};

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

const isPaid = computed(() => props.transaction.status === 'paid');
const isPending = computed(() => props.transaction.status === 'pending');
const isCancelledOrFailed = computed(() => ['cancel', 'expire', 'failed'].includes(props.transaction.status));

watch(
    () => props.transaction.status,
    (newStatus) => {
        if (newStatus !== 'pending' && timer) {
            clearInterval(timer);
            timer = null;
        }
        if (newStatus === 'paid' && clientNotice.value.type !== null) {
            clientNotice.value = {
                type: null,
                message: '',
            };
        }
    },
    { immediate: true },
);

// FR-20: Ajukan pembatalan transaksi pending ke backend (tidak mengasumsikan gateway otomatis batal)
const handleCancelCheckout = (askConfirmation = true) => {
    if (!isPending.value || isCancelling.value) {
        return;
    }

    if (askConfirmation && !confirm('Batalkan alur checkout ini? Anda perlu mengisi ulang form jika ingin menyewa lapak kembali.')) {
        return;
    }

    isCancelling.value = true;
    router.post(
        cancelTransactionRoute.url(props.transaction.order_id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isCancelling.value = false;
            },
        },
    );
};
</script>

<template>
    <Head :title="`Transaksi ${transaction.order_id} - KLiK PNP`" />

    <div class="min-h-screen flex flex-col bg-[#060A12] text-[#F7F9FB]">
        <MarketplaceNavbar />

        <main class="grow py-12 sm:py-20">
            <div class="mx-auto w-full max-w-3xl px-6 sm:px-8">
                <FlashAlert />

                <!-- Status Header Card -->
                <div class="rounded-3xl border border-white/10 bg-[#0E1522]/90 p-8 sm:p-10 backdrop-blur-md shadow-2xl text-center">
                    <!-- Status Icon -->
                    <div
                        v-if="isPaid"
                        class="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-[#00EFA5]/15 text-[#00EFA5] border border-[#00EFA5]/30 mb-6"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" />
                        </svg>
                    </div>
                    <div
                        v-else-if="isCancelledOrFailed"
                        class="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-rose-500/15 text-rose-400 border border-rose-500/30 mb-6"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </div>
                    <div
                        v-else
                        class="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-amber-500/15 text-amber-400 border border-amber-500/30 mb-6"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-8 w-8 animate-pulse" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                    </div>

                    <span
                        v-if="isPaid"
                        class="inline-flex items-center gap-1.5 rounded-full border border-[#00EFA5]/30 bg-[#00EFA5]/10 px-4 py-1 text-xs font-bold text-[#00EFA5]"
                    >
                        Pembayaran Berhasil (PAID)
                    </span>
                    <span
                        v-else-if="isCancelledOrFailed"
                        class="inline-flex items-center gap-1.5 rounded-full border border-rose-500/30 bg-rose-500/10 px-4 py-1 text-xs font-bold text-rose-300 uppercase"
                    >
                        Transaksi {{ transaction.status }}
                    </span>
                    <span
                        v-else
                        class="inline-flex items-center gap-1.5 rounded-full border border-amber-500/30 bg-amber-500/10 px-4 py-1 text-xs font-bold text-amber-300"
                    >
                        Menunggu Pembayaran (Pending)
                    </span>

                    <h1 class="mt-4 text-2xl sm:text-3xl font-black text-white tracking-tight">
                        {{ isPaid
                            ? 'Pembayaran Sewa Lapak Terverifikasi!'
                            : isCancelledOrFailed
                                ? 'Transaksi Sewa Lapak Tidak Aktif'
                                : 'Selesaikan Pembayaran Sewa Lapak'
                        }}
                    </h1>
                    <p class="mt-2 text-xs sm:text-sm text-[#A4AEBB] max-w-md mx-auto">
                        {{ isPaid
                            ? 'Lapak digital Anda telah aktif dan listing laptop Anda siap ditinjau/ditayangkan di katalog publik KLiK.'
                            : isCancelledOrFailed
                                ? 'Alur checkout ini telah dibatalkan atau kedaluwarsa. Silakan mulai checkout baru apabila masih ingin menyewa lapak.'
                                : 'Pilih metode pembayaran QRIS atau E-Wallet (GoPay / ShopeePay) untuk menyelesaikan sewa lapak Anda.'
                        }}
                    </p>

                    <!-- Feedback Alert from Snap Callbacks / Simulation -->
                    <div
                        v-if="clientNotice.type"
                        class="mt-6 rounded-2xl p-4 text-xs font-medium text-left border flex items-start gap-3 transition"
                        :class="{
                            'bg-[#00EFA5]/10 border-[#00EFA5]/30 text-[#00EFA5]': clientNotice.type === 'success',
                            'bg-amber-500/10 border-amber-500/30 text-amber-300': clientNotice.type === 'pending' || clientNotice.type === 'warning',
                            'bg-red-500/10 border-red-500/30 text-red-300': clientNotice.type === 'error'
                        }"
                    >
                        <svg class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        <div class="grow leading-relaxed">
                            {{ clientNotice.message }}
                        </div>
                    </div>

                    <!-- Countdown Box (Only shown if pending) -->
                    <div
                        v-if="isPending"
                        class="mt-6 inline-flex flex-col items-center justify-center rounded-2xl border border-amber-500/30 bg-black/40 px-8 py-4"
                    >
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

                    <!-- Action: Cancelled / Expired -> Buat Checkout Baru -->
                    <div v-if="isCancelledOrFailed" class="mt-8">
                        <Link
                            :href="rentalCreate()"
                            class="inline-flex items-center justify-center gap-2 rounded-2xl bg-[#00EFA5] px-8 py-3.5 text-sm font-extrabold text-[#0B101A] shadow-[0_0_20px_rgba(0,239,165,0.3)] hover:bg-[#00d694] transition"
                        >
                            Buat Checkout Baru
                        </Link>
                    </div>

                    <!-- Action: Pay with Snap or Check Status -->
                    <div v-if="isPending" class="mt-8 space-y-4">
                        <button
                            type="button"
                            @click="payWithSnap"
                            :disabled="isExpired || isSnapLoading"
                            class="w-full flex items-center justify-center gap-2 rounded-2xl bg-[#00EFA5] px-8 py-4 text-sm font-extrabold text-[#0B101A] shadow-[0_0_25px_rgba(0,239,165,0.4)] hover:bg-[#00d694] transition disabled:opacity-50 disabled:cursor-not-allowed"
                        >
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z" />
                            </svg>
                            <span>{{ isSnapLoading ? 'Membuka Midtrans Snap...' : 'Bayar Sekarang (QRIS & E-Wallet)' }}</span>
                        </button>

                        <div class="flex flex-wrap items-center justify-center gap-4">
                            <button
                                type="button"
                                @click="checkStatus"
                                :disabled="isCheckingStatus || isCancelling"
                                class="inline-flex items-center gap-1.5 text-xs text-[#A4AEBB] hover:text-white transition disabled:opacity-50"
                            >
                                <svg class="h-4 w-4" :class="{ 'animate-spin': isCheckingStatus }" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                                </svg>
                                <span>{{ isCheckingStatus ? 'Memperbarui status...' : 'Cek Status Pembayaran Terkini' }}</span>
                            </button>

                            <span class="text-white/20">•</span>

                            <button
                                type="button"
                                @click="handleCancelCheckout(true)"
                                :disabled="isCancelling"
                                class="inline-flex items-center gap-1.5 text-xs font-semibold text-rose-300/90 hover:text-rose-200 transition disabled:opacity-50"
                            >
                                <span>{{ isCancelling ? 'Membatalkan...' : 'Batalkan Checkout' }}</span>
                            </button>
                        </div>

                        <!-- FR-28 Simulation Demo Button (Only if paymentMode === 'simulasi' & not production) -->
                        <div
                            v-if="paymentMode === 'simulasi' && !isProduction"
                            class="mt-6 rounded-2xl border border-dashed border-amber-500/40 bg-amber-500/5 p-4 text-center"
                        >
                            <span class="text-xs font-semibold text-amber-300 block mb-2">
                                Mode Cadangan Demo (PRD FR-28)
                            </span>
                            <p class="text-[11px] text-[#A4AEBB] mb-3">
                                Gunakan tombol simulasi berikut untuk memverifikasi pembayaran tanpa gateway eksternal Midtrans.
                            </p>
                            <button
                                type="button"
                                @click="handleSimulationPayment"
                                :disabled="isSimulatingPayment"
                                class="rounded-xl border border-amber-500/40 bg-amber-500/20 px-4 py-2 text-xs font-bold text-amber-300 hover:bg-amber-500/30 transition disabled:opacity-50"
                            >
                                {{ isSimulatingPayment ? 'Memproses Aktivasi...' : 'Simulasikan Pembayaran Berhasil' }}
                            </button>
                        </div>
                    </div>

                    <!-- Ringkasan Paket & Listing -->
                    <div class="mt-8 rounded-2xl border border-white/10 bg-black/30 p-6 text-left space-y-4">
                        <div
                            class="flex justify-between items-center"
                            :class="{ 'border-b border-white/5 pb-3': Boolean(transaction.form_payload) || Boolean(transaction.payment_type) }"
                        >
                            <span class="text-xs text-[#A4AEBB]">Paket Sewa:</span>
                            <span class="text-sm font-bold text-white">
                                {{ transaction.plan.nama }} ({{ transaction.durasi_hari }} Hari Sewa)
                            </span>
                        </div>

                        <div
                            v-if="transaction.payment_type"
                            class="flex justify-between items-center"
                            :class="{ 'border-b border-white/5 pb-3': Boolean(transaction.form_payload) }"
                        >
                            <span class="text-xs text-[#A4AEBB]">Metode Pembayaran:</span>
                            <span class="text-sm font-bold text-[#00EFA5] uppercase">
                                {{ transaction.payment_type }}
                            </span>
                        </div>

                        <template v-if="transaction.form_payload">
                            <div class="flex justify-between items-center border-b border-white/5 pb-3">
                                <span class="text-xs text-[#A4AEBB]">Judul Laptop:</span>
                                <span class="text-sm font-bold text-white truncate max-w-[280px]">
                                    {{ transaction.form_payload?.judul || '-' }}
                                </span>
                            </div>

                            <div class="flex justify-between items-center border-b border-white/5 pb-3">
                                <span class="text-xs text-[#A4AEBB]">Harga Jual Laptop:</span>
                                <span class="text-sm font-bold text-[#00EFA5]">
                                    Rp{{ Number(transaction.form_payload?.harga || 0).toLocaleString('id-ID') }}
                                </span>
                            </div>

                            <div class="flex justify-between items-center">
                                <span class="text-xs text-[#A4AEBB]">Nomor WhatsApp Penjual:</span>
                                <span class="text-sm font-semibold text-white font-mono">
                                    {{ transaction.form_payload?.no_wa || '-' }}
                                </span>
                            </div>
                        </template>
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
