<script setup lang="ts">
import { ref, computed } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import MarketplaceNavbar from '@/components/marketplace/MarketplaceNavbar.vue';
import MarketplaceFooter from '@/components/marketplace/MarketplaceFooter.vue';
import { dashboard, home } from '@/routes';
import { index as catalogIndex } from '@/routes/catalog';
import { markAsRead as markAsReadRoute, markAllAsRead as markAllAsReadRoute } from '@/routes/notifications';

interface NotificationItem {
    id: number;
    tipe: string;
    ref_id: number | null;
    pesan: string;
    dibaca: boolean;
    action_url?: string | null;
    action_label?: string | null;
    created_at: string;
    created_at_formatted: string;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface Props {
    notifications: {
        data: NotificationItem[];
        links: PaginationLink[];
        total: number;
        current_page: number;
        last_page: number;
    };
    unreadCount: number;
}

const props = defineProps<Props>();

const activeFilter = ref<'all' | 'unread'>('all');
const isMarkingAll = ref(false);
const markingId = ref<number | null>(null);

const filteredNotifications = computed(() => {
    if (activeFilter.value === 'unread') {
        return props.notifications.data.filter((n) => !n.dibaca);
    }
    return props.notifications.data;
});

const markOneAsRead = (id: number) => {
    markingId.value = id;
    router.post(
        markAsReadRoute.url(id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                markingId.value = null;
            },
        }
    );
};

const markAllAsRead = () => {
    isMarkingAll.value = true;
    router.post(
        markAllAsReadRoute.url(),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isMarkingAll.value = false;
            },
        }
    );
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

const getTypeConfig = (tipe: string) => {
    switch (tipe) {
        case 'listing_hidden':
            return {
                label: 'Listing Disembunyikan',
                badgeBg: 'bg-rose-500/15 text-rose-300 border-rose-500/30',
                iconColor: 'text-rose-400',
                glowBg: 'from-rose-500/10',
            };
        case 'listing_restored':
            return {
                label: 'Listing Dipulihkan',
                badgeBg: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
                iconColor: 'text-emerald-400',
                glowBg: 'from-emerald-500/10',
            };
        case 'appeal_result':
            return {
                label: 'Hasil Banding Moderasi',
                badgeBg: 'bg-amber-500/15 text-amber-300 border-amber-500/30',
                iconColor: 'text-amber-400',
                glowBg: 'from-amber-500/10',
            };
        case 'lapak_closed':
            return {
                label: 'Lapak Ditutup',
                badgeBg: 'bg-red-500/15 text-red-300 border-red-500/30',
                iconColor: 'text-red-400',
                glowBg: 'from-red-500/10',
            };
        case 'lapak_expiring':
            return {
                label: 'Pengingat Masa Sewa',
                badgeBg: 'bg-amber-500/15 text-amber-300 border-amber-500/30',
                iconColor: 'text-amber-400',
                glowBg: 'from-amber-500/10',
            };
        default:
            return {
                label: 'Pemberitahuan Sistem',
                badgeBg: 'bg-cyan-500/15 text-cyan-300 border-cyan-500/30',
                iconColor: 'text-cyan-400',
                glowBg: 'from-cyan-500/10',
            };
    }
};
</script>

<template>
    <Head title="Notifikasi Saya - KLiK Marketplace PNP" />

    <div class="relative min-h-screen bg-gradient-to-b from-[#060A12] via-[#0A101C] to-[#060A12] text-[#F7F9FB] antialiased selection:bg-[#00EFA5] selection:text-[#0B101A] flex flex-col justify-between">
        <!-- Ambient Background Glows -->
        <div class="pointer-events-none absolute top-10 left-1/2 -translate-x-1/2 w-[850px] max-w-full h-[400px] bg-gradient-to-r from-emerald-500/10 via-cyan-500/10 to-transparent blur-[140px] rounded-full" />

        <!-- Header Marketplace Navbar -->
        <MarketplaceNavbar />

        <!-- Main Content -->
        <main class="relative z-10 grow px-6 sm:px-8 lg:px-12 xl:px-16 py-8 sm:py-12">
            <div class="mx-auto w-full max-w-5xl">
                <!-- Breadcrumbs -->
                <nav aria-label="Breadcrumb" class="mb-6 flex items-center gap-2 text-xs text-[#A4AEBB]">
                    <Link :href="home()" class="hover:text-white transition">Beranda</Link>
                    <span>/</span>
                    <Link :href="dashboard()" class="hover:text-white transition">Dashboard</Link>
                    <span>/</span>
                    <span class="text-[#00EFA5] font-semibold">Notifikasi</span>
                </nav>

                <!-- Page Header & Action Controls -->
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-white/10 pb-6 mb-8">
                    <div>
                        <div class="flex items-center gap-3">
                            <h1 class="text-2xl sm:text-3xl font-black text-white tracking-tight">
                                Notifikasi Saya
                            </h1>
                            <span
                                v-if="unreadCount > 0"
                                class="inline-flex items-center rounded-full bg-rose-500/20 px-2.5 py-0.5 text-xs font-bold text-rose-300 border border-rose-500/40"
                            >
                                {{ unreadCount }} Belum Dibaca
                            </span>
                        </div>
                        <p class="mt-1 text-xs sm:text-sm text-[#A4AEBB]">
                            Riwayat pembaruan status lapak, moderasi listing laptop, dan catatan akun KLiK Anda.
                        </p>
                    </div>

                    <!-- Mark All As Read Button -->
                    <button
                        v-if="unreadCount > 0"
                        type="button"
                        :disabled="isMarkingAll"
                        @click="markAllAsRead"
                        class="self-start sm:self-auto inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-xs font-semibold text-white/90 hover:bg-[#00EFA5]/15 hover:border-[#00EFA5]/40 hover:text-[#00EFA5] transition disabled:opacity-50"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                        </svg>
                        <span>{{ isMarkingAll ? 'Memproses...' : 'Tandai Semua Dibaca' }}</span>
                    </button>
                </div>

                <!-- Tabs Filter: Semua vs Belum Dibaca -->
                <div class="flex items-center gap-2 mb-6">
                    <button
                        type="button"
                        @click="activeFilter = 'all'"
                        class="rounded-xl px-4 py-2 text-xs font-bold transition"
                        :class="activeFilter === 'all' ? 'bg-[#00EFA5] text-[#0B101A] shadow-[0_0_15px_rgba(0,239,165,0.3)]' : 'border border-white/10 bg-white/5 text-[#A4AEBB] hover:text-white hover:bg-white/10'"
                    >
                        Semua ({{ notifications.total }})
                    </button>
                    <button
                        type="button"
                        @click="activeFilter = 'unread'"
                        class="rounded-xl px-4 py-2 text-xs font-bold transition flex items-center gap-1.5"
                        :class="activeFilter === 'unread' ? 'bg-[#00EFA5] text-[#0B101A] shadow-[0_0_15px_rgba(0,239,165,0.3)]' : 'border border-white/10 bg-white/5 text-[#A4AEBB] hover:text-white hover:bg-white/10'"
                    >
                        <span>Belum Dibaca</span>
                        <span
                            v-if="unreadCount > 0"
                            class="rounded-full px-1.5 py-0.2 text-[10px] font-bold"
                            :class="activeFilter === 'unread' ? 'bg-[#0B101A] text-[#00EFA5]' : 'bg-rose-500 text-white'"
                        >
                            {{ unreadCount }}
                        </span>
                    </button>
                </div>

                <!-- Notification List -->
                <div v-if="filteredNotifications.length > 0" class="space-y-3">
                    <article
                        v-for="item in filteredNotifications"
                        :key="item.id"
                        class="relative rounded-2xl border transition overflow-hidden p-5 sm:p-6 backdrop-blur-xl"
                        :class="item.dibaca ? 'border-white/5 bg-[#0C121D]/60 hover:bg-[#0C121D]/90' : 'border-[#00EFA5]/30 bg-[#0E1624]/90 shadow-[0_4px_20px_rgba(0,0,0,0.3)] hover:border-[#00EFA5]/50'"
                    >
                        <div class="flex items-start justify-between gap-4">
                            <!-- Left: Icon & Content -->
                            <div class="flex items-start gap-4 grow">
                                <!-- Type Icon -->
                                <div
                                    class="shrink-0 flex h-10 w-10 sm:h-11 sm:w-11 items-center justify-center rounded-2xl border bg-gradient-to-br"
                                    :class="[getTypeConfig(item.tipe).badgeBg, getTypeConfig(item.tipe).glowBg]"
                                >
                                    <!-- Warning / Hidden -->
                                    <svg v-if="item.tipe === 'listing_hidden'" xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" :class="getTypeConfig(item.tipe).iconColor" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                    </svg>
                                    <!-- Restored -->
                                    <svg v-else-if="item.tipe === 'listing_restored'" xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" :class="getTypeConfig(item.tipe).iconColor" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <!-- Appeal Result -->
                                    <svg v-else-if="item.tipe === 'appeal_result'" xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" :class="getTypeConfig(item.tipe).iconColor" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 6l3 1m0 0l-3 9a5.002 5.002 0 006.001 0M6 7l3 9M6 7l6-2m6 2l3-1m-3 1l-3 9a5.002 5.002 0 006.001 0M18 7l3 9m-3-9l-6-2m0-2v2m0 16V5m0 16H9m3 0h3" />
                                    </svg>
                                    <!-- Lapak Closed -->
                                    <svg v-else-if="item.tipe === 'lapak_closed'" xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" :class="getTypeConfig(item.tipe).iconColor" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636" />
                                    </svg>
                                    <!-- Default Bell -->
                                    <svg v-else xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" :class="getTypeConfig(item.tipe).iconColor" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                                    </svg>
                                </div>

                                <!-- Body -->
                                <div class="grow">
                                    <div class="flex flex-wrap items-center gap-2 mb-1.5">
                                        <span
                                            class="inline-block rounded-md border px-2 py-0.5 text-[11px] font-bold"
                                            :class="getTypeConfig(item.tipe).badgeBg"
                                        >
                                            {{ getTypeConfig(item.tipe).label }}
                                        </span>
                                        <span class="text-[11px] text-[#A4AEBB]/70">
                                            {{ item.created_at }} ({{ item.created_at_formatted }})
                                        </span>
                                    </div>

                                    <p class="text-xs sm:text-sm text-white/90 leading-relaxed font-normal whitespace-pre-line">
                                        {{ item.pesan }}
                                    </p>

                                    <div v-if="item.action_url" class="mt-3">
                                        <Link
                                            :href="item.action_url"
                                            class="inline-flex items-center gap-1.5 text-xs font-semibold text-[#00EFA5] hover:text-[#00d694] transition"
                                        >
                                            <span>{{ item.action_label ?? 'Buka Dashboard Penjual' }}</span>
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6" />
                                            </svg>
                                        </Link>
                                    </div>
                                </div>
                            </div>

                            <!-- Right: Status & Action -->
                            <div class="shrink-0 flex flex-col items-end gap-2 pt-1">
                                <!-- Unread Indicator -->
                                <div v-if="!item.dibaca" class="flex items-center gap-1.5">
                                    <span class="h-2 w-2 rounded-full bg-[#00EFA5] animate-pulse" />
                                    <span class="text-[10px] font-bold text-[#00EFA5] uppercase tracking-wider">Baru</span>
                                </div>

                                <!-- Mark As Read Button -->
                                <button
                                    v-if="!item.dibaca"
                                    type="button"
                                    :disabled="markingId === item.id"
                                    @click="markOneAsRead(item.id)"
                                    class="rounded-lg border border-white/10 bg-white/5 px-2.5 py-1 text-[11px] font-medium text-white/70 hover:bg-[#00EFA5]/15 hover:text-[#00EFA5] hover:border-[#00EFA5]/30 transition disabled:opacity-50"
                                >
                                    {{ markingId === item.id ? '...' : 'Tandai Dibaca' }}
                                </button>
                                <span v-else class="text-[10px] text-white/40">
                                    Sudah Dibaca
                                </span>
                            </div>
                        </div>
                    </article>
                </div>

                <!-- Empty State -->
                <div
                    v-else
                    class="rounded-3xl border border-white/5 bg-[#0C121D]/60 p-12 text-center backdrop-blur-xl"
                >
                    <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl border border-white/10 bg-white/5 text-[#A4AEBB] mb-4">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                        </svg>
                    </div>
                    <h3 class="text-base sm:text-lg font-bold text-white">
                        {{ activeFilter === 'unread' ? 'Tidak Ada Notifikasi Baru' : 'Belum Ada Notifikasi' }}
                    </h3>
                    <p class="mt-1.5 text-xs sm:text-sm text-[#A4AEBB] max-w-md mx-auto">
                        {{ activeFilter === 'unread' ? 'Semua notifikasi Anda sudah dibaca. Anda dapat melihat seluruh riwayat dengan memilih tab "Semua".' : 'Pemberitahuan aktivitas sewa lapak, tindakan moderasi, dan hasil banding Anda akan ditampilkan di sini.' }}
                    </p>
                    <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
                        <Link
                            :href="dashboard()"
                            class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-xs font-semibold text-white hover:bg-white/10 transition"
                        >
                            Buka Dashboard
                        </Link>
                        <Link
                            :href="catalogIndex()"
                            class="rounded-xl bg-[#00EFA5] px-4 py-2 text-xs font-bold text-[#0B101A] hover:bg-[#00d694] transition shadow-[0_0_15px_rgba(0,239,165,0.3)]"
                        >
                            Jelajahi Katalog
                        </Link>
                    </div>
                </div>

                <!-- Pagination Links -->
                <div v-if="notifications.links && notifications.links.length > 3" class="mt-8 flex justify-center gap-1.5">
                    <template v-for="(link, idx) in notifications.links" :key="idx">
                        <Link
                            v-if="link.url"
                            :href="link.url"
                            class="rounded-lg px-3 py-1.5 text-xs font-semibold transition"
                            :class="link.active ? 'bg-[#00EFA5] text-[#0B101A]' : 'border border-white/10 bg-white/5 text-[#A4AEBB] hover:bg-white/10 hover:text-white'"
                        >
                            {{ formatPaginationLabel(link.label) }}
                        </Link>
                        <span
                            v-else
                            class="rounded-lg px-3 py-1.5 text-xs text-[#A4AEBB]/40 cursor-not-allowed"
                        >
                            {{ formatPaginationLabel(link.label) }}
                        </span>
                    </template>
                </div>
            </div>
        </main>

        <!-- Footer -->
        <MarketplaceFooter />
    </div>
</template>
