<script setup lang="ts">
import { computed, ref, onMounted, onUnmounted } from 'vue';
import { Head, Link, usePage, useForm, router } from '@inertiajs/vue3';
import CategoryCompatibilityNotice from '@/components/marketplace/CategoryCompatibilityNotice.vue';
import FlashAlert from '@/components/marketplace/FlashAlert.vue';
import { logout } from '@/routes';
import { store as storeAppealRoute } from '@/actions/App/Http/Controllers/AppealController';
import {
    markAsSold as markAsSoldRoute,
    replaceLaptop as replaceLaptopRoute,
    updateListing as updateListingRoute,
} from '@/actions/App/Http/Controllers/SellerDashboardController';

interface PhotoData {
    id: number;
    url: string;
}

interface AppealHistoryItem {
    id: number;
    nomor_banding: number;
    alasan: string;
    status: 'menunggu' | 'diterima' | 'ditolak';
    submitted_at: string;
    submitted_at_formatted: string;
    catatan_admin: string | null;
    decided_at: string | null;
    decided_at_formatted: string | null;
    has_bukti: boolean;
    bukti_url: string | null;
}

interface AppealSummary {
    feature_enabled: boolean;
    can_submit: boolean;
    submit_blocked_reason: string | null;
    max_attempts: number;
    used_attempts: number;
    remaining_attempts: number;
    next_nomor: number | null;
    has_pending: boolean;
    deadline: string | null;
    deadline_formatted: string | null;
    is_deadline_passed: boolean;
    history: AppealHistoryItem[];
}

interface ModerationSummary {
    id?: number | null;
    has_valid_open_action: boolean;
    kode_alasan: string | null;
    label_alasan: string | null;
    alasan: string | null;
    hidden_at: string | null;
    hidden_at_formatted: string | null;
    status: string | null;
    appeal?: AppealSummary | null;
}

interface ListingData {
    id: number;
    lapak_id: number;
    judul: string;
    category_id: number;
    category_nama: string;
    brand_id: number;
    brand_nama: string;
    model: string;
    prosesor: string;
    ram_gb: number;
    penyimpanan: string;
    gpu_dedicated: boolean;
    tipe_2in1: boolean;
    berat_kg: number | string | null;
    harga: number;
    harga_formatted: string;
    kondisi: string;
    deskripsi: string;
    no_wa: string;
    status: string;
    inquiries_count: number;
    can_edit?: boolean;
    can_mark_sold?: boolean;
    moderation?: ModerationSummary;
    sold_at: string | null;
    created_at: string | null;
    photos: PhotoData[];
}

interface LapakData {
    id: number;
    status: 'aktif' | 'jeda' | 'habis' | 'ditutup';
    is_expired: boolean;
    is_paused?: boolean;
    has_valid_pause?: boolean;
    sisa_hari: number;
    sisa_detik?: number;
    durasi_hari: number;
    harga_saat_beli: number;
    harga_formatted: string;
    started_at: string;
    expires_at: string;
    paused_at?: string | null;
    can_replace?: boolean;
    plan: {
        id: number;
        nama: string;
    };
    active_listing: ListingData | null;
    hidden_listing: ListingData | null;
    history_listings: ListingData[];
}

interface CategoryOption {
    id: number;
    nama: string;
    prioritas?: number;
}

interface BrandOption {
    id: number;
    nama: string;
}

interface ProdiCodeData {
    id: number;
    kode: string;
    jenjang: string | null;
    nama_prodi: string;
}

interface AuthUser {
    id: number;
    name: string;
    nim?: string;
    role?: string;
    status_verifikasi?: string;
    prodi_code?: ProdiCodeData | null;
}

interface Props {
    lapaks?: LapakData[];
    categories?: CategoryOption[];
    brands?: BrandOption[];
}

const props = withDefaults(defineProps<Props>(), {
    lapaks: () => [],
    categories: () => [],
    brands: () => [],
});

const page = usePage<{
    auth: {
        user: AuthUser | null;
        unread_notifications_count?: number;
    };
    flash?: { success?: string; error?: string };
}>();
const user = computed(() => page.props.auth?.user ?? null);
const unreadCount = computed(() => page.props.auth?.unread_notifications_count ?? 0);

// Inisial avatar
const userInitials = computed(() => {
    if (!user.value?.name) return 'RA';
    const parts = user.value.name.trim().split(/\s+/);
    if (parts.length >= 2) {
        return (parts[0][0] + parts[1][0]).toUpperCase();
    }
    return parts[0].slice(0, 2).toUpperCase();
});

// Nama Program Studi
const prodiName = computed(() => {
    if (user.value?.prodi_code) {
        const { jenjang, nama_prodi } = user.value.prodi_code;
        if (!jenjang) return nama_prodi;
        if (nama_prodi.toLowerCase().startsWith(jenjang.toLowerCase())) {
            return nama_prodi;
        }
        return `${jenjang} ${nama_prodi}`;
    }
    return 'D3 Teknik Komputer';
});

// State Dropdown Profil User
const isUserMenuOpen = ref(false);
const userMenuRef = ref<HTMLElement | null>(null);

const toggleUserMenu = () => {
    isUserMenuOpen.value = !isUserMenuOpen.value;
};

const closeUserMenu = (event: MouseEvent) => {
    if (userMenuRef.value && !userMenuRef.value.contains(event.target as Node)) {
        isUserMenuOpen.value = false;
    }
};

const nowMs = ref(Date.now());
let countdownTimer: ReturnType<typeof setInterval> | null = null;

onMounted(() => {
    document.addEventListener('click', closeUserMenu);
    countdownTimer = setInterval(() => {
        nowMs.value = Date.now();
    }, 1000);
});

onUnmounted(() => {
    document.removeEventListener('click', closeUserMenu);
    if (countdownTimer !== null) {
        clearInterval(countdownTimer);
        countdownTimer = null;
    }
});

const formatAppealCountdown = (deadlineIso: string | null): string => {
    if (!deadlineIso) return '-';
    const diffMs = new Date(deadlineIso).getTime() - nowMs.value;
    if (diffMs <= 0) {
        return 'Tenggat waktu telah berakhir';
    }
    const totalSeconds = Math.floor(diffMs / 1000);
    const days = Math.floor(totalSeconds / 86400);
    const hours = Math.floor((totalSeconds % 86400) / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;

    const parts: string[] = [];
    if (days > 0) parts.push(`${days} hari`);
    parts.push(`${hours} jam`);
    parts.push(`${minutes} menit`);
    parts.push(`${seconds} detik`);

    return parts.join(' ');
};

// State Modal Ajukan Banding (FR-53, FR-54, FR-55)
const appealingListing = ref<ListingData | null>(null);
const isAppealModalOpen = ref(false);
const appealForm = useForm({
    moderation_action_id: 0,
    alasan: '',
    bukti: null as File | null,
});

const openAppealModal = (listing: ListingData) => {
    const actionId = listing.moderation?.id;
    if (!actionId || !listing.moderation?.appeal?.can_submit) {
        return;
    }
    appealingListing.value = listing;
    appealForm.clearErrors();
    appealForm.moderation_action_id = actionId;
    appealForm.alasan = '';
    appealForm.bukti = null;
    isAppealModalOpen.value = true;
};

const closeAppealModal = () => {
    if (appealForm.processing) return;
    isAppealModalOpen.value = false;
    appealingListing.value = null;
    appealForm.reset();
    appealForm.clearErrors();
};

const onAppealFileChange = (e: Event) => {
    const target = e.target as HTMLInputElement;
    appealForm.bukti = target.files && target.files.length > 0 ? target.files[0] : null;
};

const handleAppealSubmit = () => {
    if (!appealingListing.value || appealForm.processing) return;

    appealForm.post(storeAppealRoute.url(appealingListing.value.id), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            if (!Object.keys(appealForm.errors).length && !page.props.flash?.error) {
                isAppealModalOpen.value = false;
                appealingListing.value = null;
                appealForm.reset();
            }
        },
    });
};

// State Modal Edit Listing
const editingListing = ref<ListingData | null>(null);
const isEditModalOpen = ref(false);

const editForm = useForm({
    judul: '',
    category_id: 1,
    brand_id: 1,
    model: '',
    prosesor: '',
    ram_gb: 8,
    penyimpanan: '',
    gpu_dedicated: false,
    tipe_2in1: false,
    berat_kg: null as number | null,
    kondisi: 'bekas_mulus',
    harga: 0,
    deskripsi: '',
    no_wa: '',
    photos: [] as File[],
});

const openEditModal = (listing: ListingData) => {
    editingListing.value = listing;
    editForm.clearErrors();
    editForm.judul = listing.judul;
    editForm.category_id = listing.category_id;
    editForm.brand_id = listing.brand_id;
    editForm.model = listing.model;
    editForm.prosesor = listing.prosesor;
    editForm.ram_gb = listing.ram_gb;
    editForm.penyimpanan = listing.penyimpanan;
    editForm.gpu_dedicated = listing.gpu_dedicated;
    editForm.tipe_2in1 = listing.tipe_2in1;
    editForm.berat_kg = listing.berat_kg !== null && listing.berat_kg !== '' ? Number(listing.berat_kg) : null;
    editForm.kondisi = listing.kondisi;
    editForm.harga = listing.harga;
    editForm.deskripsi = listing.deskripsi;
    editForm.no_wa = listing.no_wa;
    editForm.photos = [];
    isEditModalOpen.value = true;
};

const onEditPhotosChange = (e: Event) => {
    const target = e.target as HTMLInputElement;
    editForm.photos = target.files ? Array.from(target.files) : [];
};

const handleEditSubmit = () => {
    if (!editingListing.value) return;
    const targetUrl = updateListingRoute.url(editingListing.value.id);

    if (editForm.photos.length > 0) {
        editForm
            .transform((data) => ({ ...data, _method: 'put' }))
            .post(targetUrl, {
                forceFormData: true,
                onSuccess: () => {
                    isEditModalOpen.value = false;
                    editingListing.value = null;
                },
            });
        return;
    }

    editForm
        .transform((data) => {
            const payload = { ...data } as Record<string, unknown>;
            delete payload.photos;
            return payload;
        })
        .put(targetUrl, {
            onSuccess: () => {
                isEditModalOpen.value = false;
                editingListing.value = null;
            },
        });
};

// State Modal Ganti Laptop (FR-38)
const replacingListing = ref<ListingData | null>(null);
const isReplaceModalOpen = ref(false);

const replaceForm = useForm({
    judul: '',
    category_id: props.categories[0]?.id || 1,
    brand_id: props.brands[0]?.id || 1,
    model: '',
    prosesor: '',
    ram_gb: 8,
    penyimpanan: '',
    gpu_dedicated: false,
    tipe_2in1: false,
    berat_kg: null as number | null,
    kondisi: 'bekas_mulus',
    harga: 3000000,
    deskripsi: '',
    no_wa: '',
    photos: [] as File[],
});

const openReplaceModal = (listing: ListingData) => {
    replacingListing.value = listing;
    replaceForm.reset();
    replaceForm.no_wa = listing.no_wa; // Isi otomatis nomor WA sebelumnya
    replaceForm.category_id = props.categories[0]?.id || 1;
    replaceForm.brand_id = props.brands[0]?.id || 1;
    isReplaceModalOpen.value = true;
};

const handleReplaceSubmit = () => {
    if (!replacingListing.value) return;
    replaceForm.post(replaceLaptopRoute.url(replacingListing.value.id), {
        onSuccess: () => {
            isReplaceModalOpen.value = false;
            replacingListing.value = null;
        },
    });
};

const onReplacePhotosChange = (e: Event) => {
    const target = e.target as HTMLInputElement;
    if (target.files) {
        replaceForm.photos = Array.from(target.files);
    }
};

// Tandai Terjual (FR-33)
const markAsSold = (listing: ListingData) => {
    if (!confirm(`Tandai laptop "${listing.judul}" sebagai TERJUAL? Laptop ini akan otomatis hilang dari katalog publik.`)) {
        return;
    }
    router.post(markAsSoldRoute.url(listing.id));
};
</script>

<template>
    <Head title="Dashboard Penjual - KLiK Marketplace Laptop PNP" />

    <div class="relative min-h-screen bg-[#07090E] text-[#F7F9FB] antialiased selection:bg-[#F18A38] selection:text-[#0B101A] overflow-hidden flex flex-col justify-between">
        <!-- Ambient Aesthetic Glows -->
        <div class="pointer-events-none absolute -top-32 left-1/2 -translate-x-1/2 w-[850px] h-[450px] bg-gradient-to-b from-[#F18A38]/20 via-[#FF6B00]/10 to-transparent blur-[150px] rounded-full" />
        <div class="pointer-events-none absolute bottom-0 left-0 w-[550px] h-[350px] bg-gradient-to-tr from-[#EA580C]/15 via-[#F18A38]/08 to-transparent blur-[160px] rounded-full" />

        <!-- Header Navigation -->
        <header class="relative z-30 w-full border-b border-orange-500/10 bg-[#07090E]/70 backdrop-blur-md">
            <div class="mx-auto flex h-20 max-w-7xl items-center justify-between px-4 sm:px-6 lg:px-8">
                <!-- Brand Logo (KLiK) -->
                <Link href="/" class="group flex items-center gap-2.5">
                    <span class="text-3xl font-black tracking-tight text-white transition-transform group-hover:scale-105">
                        KL<span class="text-[#00EFA5]">i</span>K
                    </span>
                    <span class="rounded bg-[#F18A38]/15 px-1.5 py-0.5 text-[10px] font-bold text-[#F18A38] border border-[#F18A38]/30">
                        PNP
                    </span>
                </Link>

                <!-- Navigation Links -->
                <div class="flex items-center gap-6 sm:gap-8">
                    <nav class="hidden md:flex items-center gap-8 text-sm sm:text-base font-medium text-white/80">
                        <Link href="/katalog" class="transition hover:text-[#00EFA5]">
                            Katalog
                        </Link>
                        <a href="/#sewa-lapak" class="transition hover:text-[#00EFA5]">
                            Sewa Lapak
                        </a>
                        <a href="/#faq" class="transition hover:text-[#00EFA5]">
                            FAQ
                        </a>
                        <a href="/#about-us" class="transition hover:text-[#00EFA5]">
                            About Us
                        </a>
                    </nav>

                    <!-- User Actions -->
                    <div class="flex items-center gap-3">
                        <!-- Notification Bell Button (FR-70) -->
                        <Link
                            href="/notifikasi"
                            class="relative flex h-9 w-9 items-center justify-center rounded-full border border-white/10 bg-white/5 text-white/80 transition hover:border-[#00EFA5]/40 hover:text-white"
                            title="Notifikasi Saya"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4.5 w-4.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                            </svg>
                            <span
                                v-if="unreadCount > 0"
                                class="absolute -top-1 -right-1 flex h-4.5 min-w-[18px] items-center justify-center rounded-full bg-rose-500 px-1 text-[9px] font-black text-white shadow-[0_0_8px_rgba(244,63,94,0.7)] animate-pulse"
                            >
                                {{ unreadCount > 99 ? '99+' : unreadCount }}
                            </span>
                        </Link>

                        <!-- User Profile Dropdown Pill -->
                        <div ref="userMenuRef" class="relative">
                            <button
                                type="button"
                                @click="toggleUserMenu"
                                class="flex items-center gap-2 rounded-full border border-white/10 bg-white/5 p-1 pr-2.5 hover:border-[#00EFA5]/40 transition group"
                            >
                                <div class="flex h-8 w-8 items-center justify-center rounded-full bg-[#00EFA5]/20 text-xs font-bold text-[#00EFA5] border border-[#00EFA5]/40 group-hover:scale-105 transition-transform">
                                    {{ userInitials }}
                                </div>
                                <svg
                                    xmlns="http://www.w3.org/2000/svg"
                                    class="h-3.5 w-3.5 text-white/60 transition-transform group-hover:text-white"
                                    :class="{ 'rotate-180': isUserMenuOpen }"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke="currentColor"
                                    stroke-width="2"
                                >
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                                </svg>
                            </button>

                            <!-- Dropdown Menu -->
                            <div
                                v-if="isUserMenuOpen"
                                class="absolute right-0 mt-2 w-56 rounded-2xl border border-orange-500/20 bg-[#0E131F]/95 p-2 shadow-2xl backdrop-blur-xl z-50"
                            >
                                <div class="border-b border-white/10 px-3 py-2.5">
                                    <p class="text-xs font-bold text-white truncate">{{ user?.name }}</p>
                                    <p class="text-[11px] text-[#A4AEBB] font-mono">{{ user?.nim }}</p>
                                </div>

                                <div class="py-1">
                                    <Link
                                        href="/notifikasi"
                                        class="flex items-center justify-between rounded-xl px-3 py-2 text-xs font-medium text-white/80 hover:bg-white/5 hover:text-[#00EFA5] transition"
                                    >
                                        <span>Notifikasi Saya</span>
                                        <span v-if="unreadCount > 0" class="rounded-full bg-rose-500 px-1.5 py-0.2 text-[10px] font-bold text-white">
                                            {{ unreadCount }}
                                        </span>
                                    </Link>
                                    <Link
                                        href="/"
                                        class="flex items-center gap-2.5 rounded-xl px-3 py-2 text-xs font-medium text-white/80 hover:bg-white/5 hover:text-[#00EFA5] transition"
                                    >
                                        Beranda Marketplace
                                    </Link>
                                    <Link
                                        href="/katalog"
                                        class="flex items-center gap-2.5 rounded-xl px-3 py-2 text-xs font-medium text-white/80 hover:bg-white/5 hover:text-[#00EFA5] transition"
                                    >
                                        Jelajahi Katalog
                                    </Link>
                                </div>

                                <div class="border-t border-white/10 pt-1">
                                    <Link
                                        :href="logout()"
                                        method="post"
                                        as="button"
                                        class="flex w-full items-center gap-2.5 rounded-xl px-3 py-2 text-xs font-semibold text-rose-400 hover:bg-rose-500/10 transition text-left"
                                    >
                                        Keluar
                                    </Link>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Main Content Area -->
        <main class="relative z-10 grow px-4 py-8 sm:py-12 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-5xl">
                <!-- Page Title -->
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-8">
                    <div>
                        <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-white">
                            Dashboard Penjual
                        </h1>
                        <p class="text-xs sm:text-sm text-[#A4AEBB] mt-1">
                            Kelola lapak sewa digital dan status listing laptop bekas Anda di KLiK.
                        </p>
                    </div>

                    <a
                        href="/#sewa-lapak"
                        class="inline-flex items-center justify-center gap-2 rounded-xl bg-[#00EFA5] px-5 py-2.5 text-xs font-extrabold text-[#0B101A] shadow-[0_0_20px_rgba(0,239,165,0.3)] hover:bg-[#00d694] transition"
                    >
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                        </svg>
                        Sewa Lapak Baru
                    </a>
                </div>

                <!-- Flash Message Alerts -->
                <FlashAlert />

                <!-- STATE 1: KOSONG / BELUM MENGAJUKAN PENJUALAN (FR-32) -->
                <div
                    v-if="lapaks.length === 0"
                    class="relative overflow-hidden rounded-3xl border border-orange-500/20 bg-[#0E131F]/90 p-8 sm:p-14 text-center shadow-[0_8px_32px_rgba(241,138,56,0.08)] backdrop-blur-xl"
                >
                    <div class="mx-auto mb-6 flex h-16 w-16 items-center justify-center">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-12 w-12 text-[#F18A38]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
                            <rect x="3" y="4" width="18" height="12" rx="1.5" />
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2 18h20a1 1 0 011 1v1H1v-1a1 1 0 011-1z" />
                            <path stroke-linecap="round" stroke-linejoin="round" d="M10 18h4" />
                        </svg>
                    </div>

                    <h2 class="text-xl sm:text-2xl font-bold text-white tracking-tight">
                        Kamu belum mengajukan penjualan
                    </h2>
                    <p class="mx-auto mt-3 max-w-lg text-xs sm:text-sm text-[#A4AEBB] leading-relaxed">
                        Ingin menjual laptopmu? Sewa lapak untuk memasang satu laptop selama masa sewa, lalu pembeli menghubungimu lewat WhatsApp.
                    </p>

                    <div class="mt-8 flex flex-col items-center justify-center gap-3">
                        <a
                            href="/#sewa-lapak"
                            class="inline-flex items-center justify-center rounded-xl sm:rounded-2xl border-2 border-[#F18A38] bg-transparent px-8 py-3 text-sm font-bold text-[#F18A38] transition hover:bg-[#F18A38]/10 hover:shadow-[0_0_20px_rgba(241,138,56,0.35)]"
                        >
                            Sewa Lapak
                        </a>
                        <Link href="/katalog" class="text-xs sm:text-sm font-semibold text-white hover:underline transition">
                            Jelajahi Katalog
                        </Link>
                    </div>
                </div>

                <!-- STATE 2: MEMILIKI DAFTAR LAPAK (FR-32, FR-34, FR-38) -->
                <div v-else class="space-y-8">
                    <div
                        v-for="lapak in lapaks"
                        :key="lapak.id"
                        class="rounded-3xl border border-white/10 bg-[#0E131F]/90 p-6 sm:p-8 backdrop-blur-xl shadow-xl transition"
                    >
                        <!-- Lapak Header & Meta -->
                        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 border-b border-white/5 pb-6">
                            <div>
                                <div class="flex items-center gap-3">
                                    <h2 class="text-lg sm:text-xl font-bold text-white">
                                        Lapak #{{ lapak.id }} - {{ lapak.plan.nama }}
                                    </h2>
                                    <span
                                        class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-extrabold uppercase tracking-wider"
                                        :class="{
                                            'bg-[#00EFA5]/10 text-[#00EFA5] border border-[#00EFA5]/30': lapak.status === 'aktif',
                                            'bg-amber-500/10 text-amber-300 border border-amber-500/30': lapak.status === 'jeda',
                                            'bg-red-500/10 text-red-300 border border-red-500/30': lapak.status === 'habis' || lapak.status === 'ditutup'
                                        }"
                                    >
                                        {{ lapak.status }}
                                    </span>
                                </div>
                                <p v-if="lapak.status === 'jeda'" class="text-xs text-amber-300/90 mt-1">
                                    Mulai sewa: {{ new Date(lapak.started_at).toLocaleDateString('id-ID') }} &bull; Masa sewa dijeda sementara (tanggal berakhir disesuaikan otomatis setelah listing dipulihkan)
                                </p>
                                <p v-else class="text-xs text-[#A4AEBB] mt-1">
                                    Masa aktif: {{ new Date(lapak.started_at).toLocaleDateString('id-ID') }} s/d {{ new Date(lapak.expires_at).toLocaleDateString('id-ID') }}
                                </p>
                            </div>

                            <!-- Masa Sewa Badge -->
                            <div class="flex items-center gap-3">
                                <div class="text-right">
                                    <span class="block text-[11px] text-[#A4AEBB]">Sisa Masa Sewa:</span>
                                    <span
                                        class="text-sm sm:text-base font-extrabold font-mono"
                                        :class="{
                                            'text-[#00EFA5]': lapak.status === 'aktif' && !lapak.is_expired,
                                            'text-amber-300': lapak.status === 'jeda',
                                            'text-red-400': (lapak.status === 'aktif' && lapak.is_expired) || lapak.status === 'habis' || lapak.status === 'ditutup',
                                        }"
                                    >
                                        <template v-if="lapak.status === 'aktif' && !lapak.is_expired">
                                            {{ lapak.sisa_hari }} Hari Lagi
                                        </template>
                                        <template v-else-if="lapak.status === 'jeda'">
                                            {{ lapak.has_valid_pause ? `${lapak.sisa_hari} Hari Tersisa (Dijeda)` : 'Masa Sewa Dijeda' }}
                                        </template>
                                        <template v-else-if="lapak.status === 'ditutup'">
                                            Lapak Ditutup
                                        </template>
                                        <template v-else>
                                            Masa Sewa Habis
                                        </template>
                                    </span>
                                </div>

                                <a
                                    v-if="lapak.status === 'habis'"
                                    href="/#sewa-lapak"
                                    class="rounded-xl border border-[#00EFA5]/40 bg-[#00EFA5]/10 px-4 py-2 text-xs font-bold text-[#00EFA5] hover:bg-[#00EFA5]/20 transition"
                                >
                                    Beli Lapak Baru
                                </a>
                            </div>
                        </div>

                        <!-- Lapak Body: Active or Moderated (Hidden) Listing -->
                        <div class="mt-6">
                            <h3 class="text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-4">
                                {{ lapak.hidden_listing ? 'Listing Dalam Moderasi Admin' : 'Listing Laptop Aktif di Katalog' }}
                            </h3>

                            <div v-if="lapak.active_listing" class="rounded-2xl border border-white/5 bg-black/40 p-5 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-6">
                                <div class="flex items-center gap-4">
                                    <img
                                        v-if="lapak.active_listing.photos[0]"
                                        :src="lapak.active_listing.photos[0].url"
                                        :alt="lapak.active_listing.judul"
                                        class="h-20 w-24 rounded-xl object-cover border border-white/10"
                                    />
                                    <div v-else class="h-20 w-24 rounded-xl bg-white/5 flex items-center justify-center text-xs text-[#A4AEBB] border border-white/10">
                                        Foto Laptop
                                    </div>

                                    <div>
                                        <div class="flex items-center gap-2">
                                            <span class="inline-flex rounded-md bg-[#00EFA5]/10 px-2 py-0.5 text-[10px] font-bold text-[#00EFA5] border border-[#00EFA5]/20">
                                                Aktif Tayang
                                            </span>
                                            <span class="text-xs text-[#A4AEBB]">{{ lapak.active_listing.brand_nama }} &bull; {{ lapak.active_listing.category_nama }}</span>
                                        </div>
                                        <h4 class="text-base font-bold text-white mt-1">
                                            {{ lapak.active_listing.judul }}
                                        </h4>
                                        <p class="text-sm font-extrabold text-[#00EFA5] font-mono mt-0.5">
                                            {{ lapak.active_listing.harga_formatted }}
                                        </p>
                                        <div class="mt-2 space-y-0.5">
                                            <div class="inline-flex items-center gap-1.5 text-xs font-semibold text-white/90">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5 text-[#00EFA5] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z" />
                                                </svg>
                                                <span>Jumlah Klik WhatsApp: <strong class="font-mono text-[#00EFA5]">{{ lapak.active_listing.inquiries_count ?? 0 }}</strong></span>
                                            </div>
                                            <p class="text-[11px] text-[#A4AEBB]">
                                                Jumlah klik kontak WhatsApp pada listing ini, bukan jumlah transaksi berhasil.
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Actions untuk Listing Aktif (Edit & Tandai Terjual) -->
                                <div class="flex flex-wrap items-center gap-3 w-full sm:w-auto">
                                    <button
                                        v-if="lapak.active_listing.can_edit !== false"
                                        type="button"
                                        @click="openEditModal(lapak.active_listing)"
                                        class="grow sm:grow-0 rounded-xl border border-white/20 bg-white/5 px-4 py-2.5 text-xs font-bold text-white hover:bg-white/10 transition"
                                    >
                                        Edit Spesifikasi
                                    </button>
                                    <button
                                        v-if="lapak.active_listing.can_mark_sold !== false"
                                        type="button"
                                        @click="markAsSold(lapak.active_listing)"
                                        class="grow sm:grow-0 rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-2.5 text-xs font-bold text-amber-300 hover:bg-amber-500/20 transition"
                                    >
                                        Tandai Terjual
                                    </button>
                                </div>
                            </div>

                            <!-- State Listing Tersembunyi oleh Moderasi Admin pada Lapak Jeda (FR-51, FR-52) -->
                            <div v-else-if="lapak.hidden_listing" class="space-y-4">
                                <!-- Banner Informasi Moderasi & Pembekuan Masa Sewa -->
                                <div class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 sm:p-5">
                                    <div class="flex items-start gap-3.5">
                                        <div class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border border-amber-500/30 bg-amber-500/15 text-amber-300">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                            </svg>
                                        </div>

                                        <div class="min-w-0 grow space-y-2">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <h4 class="text-sm font-bold text-amber-200">
                                                    Listing Disembunyikan Sementara oleh Admin
                                                </h4>
                                                <span
                                                    v-if="lapak.hidden_listing.moderation?.has_valid_open_action && lapak.hidden_listing.moderation.kode_alasan"
                                                    class="inline-flex items-center rounded-md border border-rose-500/30 bg-rose-500/15 px-2 py-0.5 text-[11px] font-bold text-rose-300"
                                                >
                                                    Kode {{ lapak.hidden_listing.moderation.kode_alasan }}
                                                </span>
                                                <span
                                                    v-if="lapak.hidden_listing.moderation?.has_valid_open_action && lapak.hidden_listing.moderation.hidden_at_formatted"
                                                    class="text-[11px] text-[#A4AEBB]"
                                                >
                                                    &bull; Disembunyikan {{ lapak.hidden_listing.moderation.hidden_at_formatted }}
                                                </span>
                                            </div>

                                            <p
                                                v-if="lapak.hidden_listing.moderation?.has_valid_open_action && lapak.hidden_listing.moderation.alasan"
                                                class="rounded-xl border border-white/10 bg-black/30 px-3.5 py-2.5 text-xs text-white/95 leading-relaxed whitespace-pre-line"
                                            >
                                                Alasan Moderasi ({{ lapak.hidden_listing.moderation.kode_alasan }}): {{ lapak.hidden_listing.moderation.alasan }}
                                            </p>
                                            <p
                                                v-else
                                                class="rounded-xl border border-white/10 bg-black/30 px-3.5 py-2.5 text-xs text-white/85 leading-relaxed"
                                            >
                                                Listing ini sedang disembunyikan sementara dalam peninjauan moderasi admin. Rincian alasan moderasi belum tersedia atau sedang disinkronkan.
                                            </p>

                                            <p class="text-xs text-[#D5DCE6] leading-relaxed">
                                                Masa sewa lapak Anda saat ini dijeda sehingga sisa durasi sewa tidak berkurang. Selama masa jeda, listing tidak tampil di katalog publik. Anda tetap dapat memeriksa dan memperbaiki spesifikasi atau foto laptop menggunakan tombol <strong class="text-white">Edit Spesifikasi</strong> agar siap ditinjau kembali oleh admin.
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Kartu Pengelolaan Listing Tersembunyi (Hanya Edit Spesifikasi bila eligible; tanpa Terjual/Ganti/Restore sendiri) -->
                                <div class="rounded-2xl border border-amber-500/20 bg-black/40 p-5 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-6">
                                    <div class="flex items-center gap-4">
                                        <img
                                            v-if="lapak.hidden_listing.photos[0]"
                                            :src="lapak.hidden_listing.photos[0].url"
                                            :alt="lapak.hidden_listing.judul"
                                            class="h-20 w-24 rounded-xl object-cover border border-white/10 opacity-85"
                                        />
                                        <div v-else class="h-20 w-24 rounded-xl bg-white/5 flex items-center justify-center text-xs text-[#A4AEBB] border border-white/10">
                                            Foto Laptop
                                        </div>

                                        <div>
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="inline-flex rounded-md bg-rose-500/15 px-2 py-0.5 text-[10px] font-bold text-rose-300 border border-rose-500/30">
                                                    Tersembunyi (Moderasi)
                                                </span>
                                                <span class="text-xs text-[#A4AEBB]">{{ lapak.hidden_listing.brand_nama }} &bull; {{ lapak.hidden_listing.category_nama }}</span>
                                            </div>
                                            <h4 class="text-base font-bold text-white mt-1">
                                                {{ lapak.hidden_listing.judul }}
                                            </h4>
                                            <p class="text-sm font-extrabold text-amber-300 font-mono mt-0.5">
                                                {{ lapak.hidden_listing.harga_formatted }}
                                            </p>
                                            <div class="mt-2 space-y-0.5">
                                                <div class="inline-flex items-center gap-1.5 text-xs font-semibold text-white/90">
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5 text-[#00EFA5] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z" />
                                                    </svg>
                                                    <span>Jumlah Klik WhatsApp: <strong class="font-mono text-[#00EFA5]">{{ lapak.hidden_listing.inquiries_count ?? 0 }}</strong></span>
                                                </div>
                                                <p class="text-[11px] text-[#A4AEBB]">
                                                    Riwayat klik WhatsApp tetap tersimpan aman selama masa jeda moderasi.
                                                </p>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="flex flex-wrap items-center gap-3 w-full sm:w-auto">
                                        <button
                                            v-if="lapak.hidden_listing.can_edit"
                                            type="button"
                                            @click="openEditModal(lapak.hidden_listing)"
                                            class="grow sm:grow-0 rounded-xl border border-amber-400/40 bg-amber-500/15 px-4 py-2.5 text-xs font-bold text-amber-200 hover:bg-amber-500/25 transition"
                                        >
                                            Edit Spesifikasi
                                        </button>
                                        <button
                                            v-if="lapak.hidden_listing.moderation?.appeal?.feature_enabled && lapak.hidden_listing.moderation.appeal.can_submit"
                                            type="button"
                                            @click="openAppealModal(lapak.hidden_listing)"
                                            class="grow sm:grow-0 rounded-xl bg-[#00EFA5] px-4 py-2.5 text-xs font-extrabold text-[#0B101A] hover:bg-[#00d694] transition"
                                        >
                                            Ajukan Banding
                                        </button>
                                    </div>
                                </div>

                                <!-- Panel Status Banding, Countdown Informatif & Riwayat Banding (FR-53..55, FR-57) -->
                                <div
                                    v-if="lapak.hidden_listing.moderation?.has_valid_open_action && lapak.hidden_listing.moderation.appeal?.feature_enabled"
                                    class="rounded-2xl border border-white/10 bg-black/35 p-4 sm:p-5 space-y-4"
                                >
                                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                        <div class="space-y-1">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <h5 class="text-xs font-bold uppercase tracking-wider text-white">
                                                    Status Pengajuan Banding
                                                </h5>
                                                <span
                                                    v-if="lapak.hidden_listing.moderation.appeal.has_pending"
                                                    class="inline-flex items-center rounded-md border border-sky-400/30 bg-sky-500/15 px-2 py-0.5 text-[11px] font-bold text-sky-300"
                                                >
                                                    Menunggu Keputusan Admin
                                                </span>
                                                <span
                                                    v-else-if="lapak.hidden_listing.moderation.appeal.can_submit"
                                                    class="inline-flex items-center rounded-md border border-[#00EFA5]/30 bg-[#00EFA5]/10 px-2 py-0.5 text-[11px] font-bold text-[#00EFA5]"
                                                >
                                                    Dapat Mengajukan Banding
                                                </span>
                                                <span
                                                    v-else
                                                    class="inline-flex items-center rounded-md border border-rose-500/30 bg-rose-500/15 px-2 py-0.5 text-[11px] font-bold text-rose-300"
                                                >
                                                    Pengajuan Tidak Tersedia
                                                </span>
                                            </div>
                                            <p class="text-xs text-[#A4AEBB]">
                                                Kesempatan banding tersisa:
                                                <strong class="font-mono text-white">
                                                    {{ lapak.hidden_listing.moderation.appeal.remaining_attempts }} dari {{ lapak.hidden_listing.moderation.appeal.max_attempts }}
                                                </strong>
                                            </p>
                                        </div>

                                        <!-- Countdown hanya tampil saat menunggu pengajuan penjual, TIDAK saat pending admin -->
                                        <div
                                            v-if="lapak.hidden_listing.moderation.appeal.deadline && !lapak.hidden_listing.moderation.appeal.has_pending"
                                            class="rounded-xl border border-amber-500/30 bg-amber-500/10 px-3.5 py-2.5 text-left sm:text-right"
                                        >
                                            <p class="text-[10px] font-bold uppercase tracking-wider text-amber-300">
                                                Batas Waktu Pengajuan (Informatif)
                                            </p>
                                            <p class="font-mono text-xs font-extrabold text-white mt-0.5">
                                                {{ formatAppealCountdown(lapak.hidden_listing.moderation.appeal.deadline) }}
                                            </p>
                                            <p class="text-[10px] text-[#A4AEBB] mt-0.5">
                                                Tenggat server: {{ lapak.hidden_listing.moderation.appeal.deadline_formatted }}
                                            </p>
                                        </div>
                                        <div
                                            v-else-if="lapak.hidden_listing.moderation.appeal.has_pending"
                                            class="rounded-xl border border-sky-400/25 bg-sky-500/10 px-3.5 py-2.5 text-xs text-sky-200"
                                        >
                                            Banding Anda sedang ditinjau admin. Tidak ada tenggat penutupan selama menunggu keputusan.
                                        </div>
                                    </div>

                                    <!-- Riwayat Banding Read-Only -->
                                    <div v-if="lapak.hidden_listing.moderation.appeal.history.length > 0" class="space-y-2.5 pt-3 border-t border-white/10">
                                        <h6 class="text-[11px] font-bold uppercase tracking-wider text-[#A4AEBB]">
                                            Riwayat Banding ({{ lapak.hidden_listing.moderation.appeal.history.length }})
                                        </h6>
                                        <div
                                            v-for="item in lapak.hidden_listing.moderation.appeal.history"
                                            :key="item.id"
                                            class="rounded-xl border border-white/10 bg-black/30 p-3.5 space-y-2"
                                        >
                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <div class="flex items-center gap-2">
                                                    <span class="text-xs font-bold text-white">Banding #{{ item.nomor_banding }}</span>
                                                    <span
                                                        class="inline-flex rounded-md px-2 py-0.5 text-[10px] font-bold border"
                                                        :class="{
                                                            'border-sky-400/30 bg-sky-500/15 text-sky-300': item.status === 'menunggu',
                                                            'border-[#00EFA5]/30 bg-[#00EFA5]/10 text-[#00EFA5]': item.status === 'diterima',
                                                            'border-rose-500/30 bg-rose-500/15 text-rose-300': item.status === 'ditolak',
                                                        }"
                                                    >
                                                        {{ item.status === 'menunggu' ? 'Menunggu' : item.status === 'diterima' ? 'Diterima' : 'Ditolak' }}
                                                    </span>
                                                </div>
                                                <span class="text-[11px] text-[#A4AEBB]">Diajukan {{ item.submitted_at_formatted }}</span>
                                            </div>
                                            <p class="text-xs text-white/90 whitespace-pre-line leading-relaxed">{{ item.alasan }}</p>
                                            <div v-if="item.has_bukti && item.bukti_url" class="pt-0.5">
                                                <a
                                                    :href="item.bukti_url"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="inline-flex items-center gap-1.5 text-xs font-semibold text-[#00EFA5] hover:underline"
                                                >
                                                    Lihat Bukti Lampiran
                                                </a>
                                            </div>
                                            <div
                                                v-if="item.catatan_admin || item.decided_at_formatted"
                                                class="rounded-lg border border-white/5 bg-white/5 px-3 py-2 text-xs text-[#D5DCE6] space-y-1"
                                            >
                                                <p v-if="item.catatan_admin">
                                                    <strong class="text-white">Catatan Admin:</strong> {{ item.catatan_admin }}
                                                </p>
                                                <p v-if="item.decided_at_formatted" class="text-[11px] text-[#A4AEBB]">
                                                    Diputuskan {{ item.decided_at_formatted }}
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Jika tidak ada listing aktif maupun listing tersembunyi pada lapak ini -->
                            <div v-else class="rounded-2xl border border-dashed border-white/10 bg-black/20 p-6 text-center">
                                <p class="text-xs text-[#A4AEBB]">
                                    Tidak ada laptop yang sedang aktif tayang pada lapak ini.
                                </p>
                            </div>
                        </div>

                        <!-- Riwayat Listing Sebelumnya & Tombol Ganti Laptop (FR-38) -->
                        <div v-if="lapak.history_listings.length > 0" class="mt-6 pt-6 border-t border-white/5">
                            <h3 class="text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-3">
                                Riwayat Laptop Sebelumnya
                            </h3>

                            <div class="space-y-3">
                                <div
                                    v-for="(hist, histIndex) in lapak.history_listings"
                                    :key="hist.id"
                                    class="rounded-xl border border-white/5 bg-black/20 p-4 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4"
                                >
                                    <div>
                                        <div class="flex items-center gap-2">
                                            <span
                                                class="rounded px-2 py-0.5 text-[10px] font-bold uppercase"
                                                :class="{
                                                    'bg-amber-500/15 text-amber-300': hist.status === 'terjual',
                                                    'bg-rose-500/15 text-rose-300': hist.status === 'tersembunyi',
                                                    'bg-white/10 text-white/60': hist.status !== 'terjual' && hist.status !== 'tersembunyi',
                                                }"
                                            >
                                                {{ hist.status }}
                                            </span>
                                            <span class="text-xs font-bold text-white">{{ hist.judul }}</span>
                                        </div>
                                        <p class="text-[11px] text-[#A4AEBB] mt-1">
                                            Harga: {{ hist.harga_formatted }} &bull; Terjual: {{ hist.sold_at ? new Date(hist.sold_at).toLocaleDateString('id-ID') : '-' }} &bull; Jumlah Klik WhatsApp: <span class="font-mono font-semibold text-white/85">{{ hist.inquiries_count ?? 0 }}</span>
                                        </p>
                                    </div>

                                    <!-- Tombol Ganti Laptop (FR-38): Aktif hanya pada listing terjual terbaru saat lapak memenuhi syarat can_replace -->
                                    <div v-if="lapak.can_replace && histIndex === 0 && hist.status === 'terjual'">
                                        <button
                                            type="button"
                                            @click="openReplaceModal(hist)"
                                            class="rounded-xl bg-[#00EFA5] px-4 py-2 text-xs font-extrabold text-[#0B101A] shadow-[0_0_15px_rgba(0,239,165,0.3)] hover:bg-[#00d694] transition"
                                        >
                                            Ganti Laptop Baru (FR-38)
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Card Identitas Profil Mahasiswa Terverifikasi -->
                <div class="mt-8 rounded-2xl border border-orange-500/20 bg-[#0E131F]/90 px-6 py-5 shadow-[0_8px_32px_rgba(241,138,56,0.06)] backdrop-blur-xl">
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-5">
                        <div class="flex items-center gap-3.5">
                            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-[#00EFA5]/15 text-sm font-bold text-[#00EFA5] border border-[#00EFA5]/35">
                                {{ userInitials }}
                            </div>
                            <div>
                                <h3 class="text-sm sm:text-base font-bold text-white tracking-tight">
                                    {{ user?.name }}
                                </h3>
                                <p class="text-xs text-[#A4AEBB]">
                                    Politeknik Negeri Padang
                                </p>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-between sm:justify-end gap-6 sm:gap-10 border-t border-white/5 pt-4 sm:border-0 sm:pt-0">
                            <div>
                                <span class="block text-[11px] font-medium text-[#A4AEBB]">NIM</span>
                                <span class="text-xs sm:text-sm font-bold text-white font-mono">{{ user?.nim }}</span>
                            </div>
                            <div>
                                <span class="block text-[11px] font-medium text-[#A4AEBB]">Program Studi</span>
                                <span class="text-xs sm:text-sm font-bold text-white">{{ prodiName }}</span>
                            </div>
                            <div>
                                <span class="inline-flex items-center gap-1.5 rounded-full border border-[#00EFA5]/30 bg-[#00EFA5]/10 px-3 py-1 text-xs font-semibold text-[#00EFA5]">
                                    ✓ Terverifikasi
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </main>

        <!-- MODAL EDIT SPESIFIKASI LISTING -->
        <div v-if="isEditModalOpen" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm overflow-y-auto">
            <div class="relative w-full max-w-2xl rounded-3xl border border-white/10 bg-[#0E1522] p-6 sm:p-8 shadow-2xl my-8">
                <div class="flex items-center justify-between border-b border-white/10 pb-4 mb-6">
                    <h3 class="text-lg font-bold text-white">Edit Spesifikasi Listing</h3>
                    <button type="button" @click="isEditModalOpen = false" class="text-[#A4AEBB] hover:text-white">&times;</button>
                </div>

                <form @submit.prevent="handleEditSubmit" class="space-y-4">
                    <div
                        v-if="Object.keys(editForm.errors).length > 0"
                        class="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-200 space-y-1"
                    >
                        <p v-for="(errMsg, errKey) in editForm.errors" :key="errKey">
                            {{ errMsg }}
                        </p>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Judul Listing</label>
                        <input v-model="editForm.judul" type="text" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Kategori</label>
                            <select v-model="editForm.category_id" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white">
                                <option v-for="cat in categories" :key="cat.id" :value="cat.id">{{ cat.nama }}</option>
                            </select>
                            <CategoryCompatibilityNotice
                                :specs="editForm"
                                :categories="categories"
                                :brands="brands"
                                @select="(id) => (editForm.category_id = id)"
                            />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Brand</label>
                            <select v-model="editForm.brand_id" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white">
                                <option v-for="br in brands" :key="br.id" :value="br.id">{{ br.nama }}</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Model</label>
                            <input v-model="editForm.model" type="text" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Prosesor</label>
                            <input v-model="editForm.prosesor" type="text" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">RAM (GB)</label>
                            <input v-model.number="editForm.ram_gb" type="number" min="1" max="128" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Penyimpanan</label>
                            <input v-model="editForm.penyimpanan" type="text" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Harga (Rp)</label>
                            <input v-model.number="editForm.harga" type="number" min="100000" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Kondisi Fisik</label>
                            <input v-model="editForm.kondisi" type="text" maxlength="50" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Berat (kg, opsional)</label>
                            <input v-model.number="editForm.berat_kg" type="number" step="0.01" min="0.1" max="9.99" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" />
                        </div>
                        <div class="flex flex-col justify-end gap-2 pb-1">
                            <label class="inline-flex items-center gap-2 text-xs text-white/90">
                                <input v-model="editForm.gpu_dedicated" type="checkbox" class="rounded border-white/20 bg-black/40" />
                                <span>GPU Dedicated</span>
                            </label>
                            <label class="inline-flex items-center gap-2 text-xs text-white/90">
                                <input v-model="editForm.tipe_2in1" type="checkbox" class="rounded border-white/20 bg-black/40" />
                                <span>Tipe 2-in-1 / Layar Sentuh</span>
                            </label>
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Ganti Foto Laptop (Opsional, 1 - 5 berkas gambar)</label>
                        <input type="file" @change="onEditPhotosChange" multiple accept="image/jpeg,image/png,image/webp" class="w-full text-xs text-[#A4AEBB]" />
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Nomor WhatsApp Pembeli Menghubungi</label>
                        <input v-model="editForm.no_wa" type="text" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Deskripsi & Kondisi</label>
                        <textarea v-model="editForm.deskripsi" rows="3" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required></textarea>
                    </div>

                    <div class="flex justify-end gap-3 pt-4 border-t border-white/10">
                        <button type="button" @click="isEditModalOpen = false" class="rounded-xl px-5 py-2.5 text-xs font-bold text-white hover:bg-white/10 transition">Batal</button>
                        <button type="submit" :disabled="editForm.processing" class="rounded-xl bg-[#00EFA5] px-6 py-2.5 text-xs font-extrabold text-[#0B101A] hover:bg-[#00d694] transition">
                            {{ editForm.processing ? 'Menyimpan...' : 'Simpan Perubahan' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- MODAL GANTI LAPTOP (FR-38) -->
        <div v-if="isReplaceModalOpen" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm overflow-y-auto">
            <div class="relative w-full max-w-2xl rounded-3xl border border-[#00EFA5]/30 bg-[#0E1522] p-6 sm:p-8 shadow-2xl my-8">
                <div class="flex items-center justify-between border-b border-white/10 pb-4 mb-6">
                    <div>
                        <h3 class="text-lg font-bold text-white">Pasang Laptop Pengganti (FR-38)</h3>
                        <p class="text-xs text-[#A4AEBB] mt-0.5">Laptop sebelumnya telah terjual. Manfaatkan sisa masa sewa lapak Anda untuk laptop lain.</p>
                    </div>
                    <button type="button" @click="isReplaceModalOpen = false" class="text-[#A4AEBB] hover:text-white">&times;</button>
                </div>

                <form @submit.prevent="handleReplaceSubmit" class="space-y-4">
                    <div>
                        <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Judul Laptop Baru</label>
                        <input v-model="replaceForm.judul" type="text" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" placeholder="Contoh: Lenovo Legion 5 Pro RTX 3060" required />
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Kategori</label>
                            <select v-model="replaceForm.category_id" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white">
                                <option v-for="cat in categories" :key="cat.id" :value="cat.id">{{ cat.nama }}</option>
                            </select>
                            <CategoryCompatibilityNotice
                                :specs="replaceForm"
                                :categories="categories"
                                :brands="brands"
                                @select="(id) => (replaceForm.category_id = id)"
                            />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Brand</label>
                            <select v-model="replaceForm.brand_id" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white">
                                <option v-for="br in brands" :key="br.id" :value="br.id">{{ br.nama }}</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Model</label>
                            <input v-model="replaceForm.model" type="text" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Prosesor</label>
                            <input v-model="replaceForm.prosesor" type="text" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">RAM (GB)</label>
                            <input v-model.number="replaceForm.ram_gb" type="number" min="1" max="128" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Penyimpanan</label>
                            <input v-model="replaceForm.penyimpanan" type="text" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Harga (Rp)</label>
                            <input v-model.number="replaceForm.harga" type="number" min="100000" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Foto Laptop Baru (1 - 5 foto)</label>
                        <input type="file" @change="onReplacePhotosChange" multiple accept="image/*" class="w-full text-xs text-[#A4AEBB]" required />
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Nomor WhatsApp</label>
                        <input v-model="replaceForm.no_wa" type="text" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required />
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Deskripsi Laptop</label>
                        <textarea v-model="replaceForm.deskripsi" rows="3" class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white" required></textarea>
                    </div>

                    <div class="flex justify-end gap-3 pt-4 border-t border-white/10">
                        <button type="button" @click="isReplaceModalOpen = false" class="rounded-xl px-5 py-2.5 text-xs font-bold text-white hover:bg-white/10 transition">Batal</button>
                        <button type="submit" :disabled="replaceForm.processing" class="rounded-xl bg-[#00EFA5] px-6 py-2.5 text-xs font-extrabold text-[#0B101A] hover:bg-[#00d694] transition">
                            {{ replaceForm.processing ? 'Memproses...' : 'Terbitkan Laptop Baru' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal Ajukan Banding (FR-53, FR-54, FR-55) -->
        <div v-if="isAppealModalOpen && appealingListing" class="fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-sm p-4 overflow-y-auto">
            <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-[#121927] p-6 sm:p-8 shadow-2xl my-8">
                <div class="flex items-center justify-between mb-5">
                    <div>
                        <h3 class="text-lg font-extrabold text-white">Ajukan Banding Moderasi</h3>
                        <p class="text-xs text-[#A4AEBB] mt-0.5">
                            {{ appealingListing.judul }}
                        </p>
                    </div>
                    <button type="button" @click="closeAppealModal" :disabled="appealForm.processing" class="text-[#A4AEBB] hover:text-white">&times;</button>
                </div>

                <div
                    v-if="(appealForm.errors as Record<string, string>).appeal || page.props.flash?.error"
                    class="mb-4 rounded-xl border border-rose-500/30 bg-rose-500/15 px-3.5 py-2.5 text-xs text-rose-200"
                >
                    {{ (appealForm.errors as Record<string, string>).appeal || page.props.flash?.error }}
                </div>

                <form @submit.prevent="handleAppealSubmit" class="space-y-4">
                    <div>
                        <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Alasan / Penjelasan Banding</label>
                        <textarea
                            v-model="appealForm.alasan"
                            rows="4"
                            minlength="10"
                            maxlength="2000"
                            placeholder="Jelaskan perbaikan yang sudah dilakukan atau klarifikasi atas alasan moderasi..."
                            class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-2.5 text-xs text-white focus:border-[#00EFA5] focus:outline-none"
                            required
                        ></textarea>
                        <p v-if="appealForm.errors.alasan" class="mt-1 text-[11px] text-rose-300">
                            {{ appealForm.errors.alasan }}
                        </p>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-[#A4AEBB] mb-1">Bukti Pendukung (Opsional)</label>
                        <input
                            type="file"
                            @change="onAppealFileChange"
                            accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf"
                            class="w-full text-xs text-[#A4AEBB]"
                        />
                        <p class="mt-1 text-[11px] text-[#A4AEBB]">
                            Format JPG, PNG, WebP, atau PDF maksimal 5 MB. Disimpan secara privat.
                        </p>
                        <p v-if="appealForm.errors.bukti" class="mt-1 text-[11px] text-rose-300">
                            {{ appealForm.errors.bukti }}
                        </p>
                    </div>

                    <div class="flex justify-end gap-3 pt-4 border-t border-white/10">
                        <button
                            type="button"
                            @click="closeAppealModal"
                            :disabled="appealForm.processing"
                            class="rounded-xl px-5 py-2.5 text-xs font-bold text-white hover:bg-white/10 transition disabled:opacity-50"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            :disabled="appealForm.processing"
                            class="rounded-xl bg-[#00EFA5] px-6 py-2.5 text-xs font-extrabold text-[#0B101A] hover:bg-[#00d694] transition disabled:opacity-50"
                        >
                            {{ appealForm.processing ? 'Mengirim Banding...' : 'Kirim Pengajuan Banding' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Footer -->
        <footer class="relative z-10 border-t border-white/5 py-6 text-center text-xs text-[#A4AEBB]/60">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                &copy; {{ new Date().getFullYear() }} KLiK &bull; Marketplace Laptop Bekas Khusus Sivitas Politeknik Negeri Padang.
            </div>
        </footer>
    </div>
</template>
