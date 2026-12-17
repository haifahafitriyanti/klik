<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Flag,
    Menu,
    Package,
    Receipt,
    Scale,
    ShieldAlert,
    ShieldCheck,
    Tags,
    X,
} from '@lucide/vue';
import { ref } from 'vue';
import { dashboard as sellerDashboard } from '@/routes';
import { dashboard as adminDashboard } from '@/routes/admin';
import { index as appealsIndex } from '@/routes/admin/appeals';
import { index as categoriesBrandsIndex } from '@/routes/admin/categories_brands';
import { index as moderationIndex } from '@/routes/admin/moderation';
import { index as plansIndex } from '@/routes/admin/plans';
import { index as reportsIndex } from '@/routes/admin/reports';
import { index as transactionsIndex } from '@/routes/admin/transactions';

export type AdminActivePage =
    | 'dashboard'
    | 'moderation'
    | 'appeals'
    | 'reports'
    | 'transactions'
    | 'plans'
    | 'categories_brands';

defineProps<{
    activePage: AdminActivePage;
}>();

const mobileOpen = ref(false);

const closeMobile = () => {
    mobileOpen.value = false;
};

const navItemClass = (isActive: boolean) =>
    isActive
        ? 'flex items-center gap-3 px-4 py-2.5 rounded-xl text-xs font-bold bg-[#00EFA5]/15 text-[#00EFA5] border border-[#00EFA5]/30 transition'
        : 'flex items-center gap-3 px-4 py-2.5 rounded-xl text-xs font-semibold text-[#A7B1C0] hover:text-white hover:bg-white/5 border border-transparent transition';
</script>

<template>
    <div class="shrink-0">
        <!-- Mobile Top Bar -->
        <div
            class="lg:hidden flex items-center justify-between border-b border-[#293443] bg-[#141D2A] px-4 py-3"
        >
            <div class="text-lg font-black text-white tracking-wider">
                KL<span class="text-[#00EFA5]">i</span>K
                <span class="text-[11px] text-[#00EFA5] font-mono">ADMIN</span>
            </div>
            <button
                type="button"
                class="rounded-xl border border-[#293443] bg-[#0B1019] p-2 text-[#A7B1C0] hover:text-white"
                aria-label="Buka navigasi admin"
                @click="mobileOpen = !mobileOpen"
            >
                <X v-if="mobileOpen" class="h-4 w-4" />
                <Menu v-else class="h-4 w-4" />
            </button>
        </div>

        <!-- Mobile Backdrop -->
        <div
            v-if="mobileOpen"
            class="fixed inset-0 z-30 bg-black/70 backdrop-blur-xs lg:hidden"
            @click="closeMobile"
        />

        <!-- Sidebar -->
        <aside
            :class="[
                'fixed inset-y-0 left-0 z-40 w-64 border-r border-[#293443] bg-[#141D2A] p-6 flex flex-col justify-between transition-transform duration-200 lg:static lg:min-h-screen lg:translate-x-0',
                mobileOpen ? 'translate-x-0' : '-translate-x-full',
            ]"
        >
            <div>
                <div class="flex items-center justify-between mb-8">
                    <div class="text-2xl font-black text-white tracking-wider">
                        KL<span class="text-[#00EFA5]">i</span>K
                        <span class="text-xs text-[#00EFA5] font-mono">ADMIN</span>
                    </div>
                    <button
                        type="button"
                        class="lg:hidden text-[#A7B1C0] hover:text-white p-1"
                        aria-label="Tutup navigasi admin"
                        @click="closeMobile"
                    >
                        <X class="h-4 w-4" />
                    </button>
                </div>

                <nav class="space-y-2" aria-label="Navigasi Admin">
                    <Link
                        :href="adminDashboard.url()"
                        :class="navItemClass(activePage === 'dashboard')"
                        @click="closeMobile"
                    >
                        <ShieldCheck class="h-4 w-4 shrink-0" />
                        <span>Validasi Akun</span>
                    </Link>

                    <Link
                        :href="moderationIndex.url()"
                        :class="navItemClass(activePage === 'moderation')"
                        @click="closeMobile"
                    >
                        <ShieldAlert class="h-4 w-4 shrink-0" />
                        <span>Moderasi Listing</span>
                    </Link>

                    <Link
                        :href="appealsIndex.url()"
                        :class="navItemClass(activePage === 'appeals')"
                        @click="closeMobile"
                    >
                        <Scale class="h-4 w-4 shrink-0" />
                        <span>Banding Listing</span>
                    </Link>

                    <Link
                        :href="reportsIndex.url()"
                        :class="navItemClass(activePage === 'reports')"
                        @click="closeMobile"
                    >
                        <Flag class="h-4 w-4 shrink-0" />
                        <span>Laporan Listing</span>
                    </Link>

                    <Link
                        :href="transactionsIndex.url()"
                        :class="navItemClass(activePage === 'transactions')"
                        @click="closeMobile"
                    >
                        <Receipt class="h-4 w-4 shrink-0" />
                        <span>Transaksi (FR-64)</span>
                    </Link>

                    <Link
                        :href="plansIndex.url()"
                        :class="navItemClass(activePage === 'plans')"
                        @click="closeMobile"
                    >
                        <Package class="h-4 w-4 shrink-0" />
                        <span>Kelola Paket (FR-63)</span>
                    </Link>

                    <Link
                        :href="categoriesBrandsIndex.url()"
                        :class="navItemClass(activePage === 'categories_brands')"
                        @click="closeMobile"
                    >
                        <Tags class="h-4 w-4 shrink-0" />
                        <span>Kategori &amp; Merek (FR-65)</span>
                    </Link>
                </nav>
            </div>

            <div class="pt-6 border-t border-[#293443]/60">
                <Link
                    :href="sellerDashboard.url()"
                    class="inline-flex items-center gap-2 text-xs text-[#A7B1C0] hover:text-white hover:underline transition"
                >
                    <ArrowLeft class="h-3.5 w-3.5" />
                    <span>Kembali ke Dashboard Penjual</span>
                </Link>
            </div>
        </aside>
    </div>
</template>
