<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, EyeOff, Laptop, ShieldAlert } from '@lucide/vue';
import { computed, ref } from 'vue';
import AdminSidebar from '@/components/admin/AdminSidebar.vue';
import HideListingDialog from '@/components/admin/HideListingDialog.vue';
import FlashAlert from '@/components/marketplace/FlashAlert.vue';
import type { ModerationListingItem } from '@/pages/admin/Moderation.vue';
import { index as moderationIndex } from '@/routes/admin/moderation';

const props = defineProps<{
    listing: ModerationListingItem;
    reasonOptions: { code: string; label: string; example: string }[];
    permissions: { can_moderate: boolean };
}>();

const hideDialogOpen = ref(false);
const canHide = computed(
    () => props.permissions.can_moderate && props.listing.eligibility.can_hide
);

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
</script>

<template>
    <div class="min-h-screen bg-[#0B1019] text-[#FFFFFF] flex flex-col lg:flex-row">
        <Head :title="`Admin - Detail Listing: ${listing.judul}`" />

        <AdminSidebar active-page="moderation" />

        <main class="grow min-w-0 p-4 sm:p-8 overflow-y-auto">
            <div class="max-w-4xl mx-auto space-y-6">
                <FlashAlert />

                <div>
                    <Link
                        :href="moderationIndex.url()"
                        class="inline-flex items-center gap-2 text-xs font-semibold text-[#A7B1C0] hover:text-white transition"
                    >
                        <ArrowLeft class="h-4 w-4" />
                        <span>Kembali ke Antrean Moderasi</span>
                    </Link>
                </div>

                <div class="rounded-3xl border border-[#293443] bg-[#141D2A] p-6 space-y-6">
                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4 border-b border-[#293443] pb-4">
                        <div>
                            <h1 class="text-xl font-extrabold text-white">{{ listing.judul }}</h1>
                            <p class="text-xs text-[#A7B1C0] mt-1">
                                {{ listing.brand_name }} • {{ listing.category_name }} •
                                <span class="font-mono font-bold text-[#00EFA5]">{{ listing.harga_formatted }}</span>
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                v-if="canHide"
                                type="button"
                                class="inline-flex items-center gap-1.5 rounded-xl border border-red-500/40 bg-red-500/10 px-3.5 py-1.5 text-xs font-semibold text-red-300 hover:bg-red-500/20 cursor-pointer"
                                @click="hideDialogOpen = true"
                            >
                                <EyeOff class="h-3.5 w-3.5" />
                                <span>Sembunyikan</span>
                            </button>
                            <span class="rounded-full border border-[#293443] bg-[#0B1019] px-3 py-1 text-[11px] font-bold uppercase text-white">
                                Status: {{ listing.status }}
                            </span>
                            <span
                                v-if="listing.lapak"
                                class="rounded-full border border-[#293443] bg-[#0B1019] px-3 py-1 text-[11px] font-bold uppercase text-[#A7B1C0]"
                            >
                                Lapak: {{ listing.lapak.status }}
                            </span>
                        </div>
                    </div>

                    <div
                        v-if="listing.open_moderation_action"
                        class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 space-y-1"
                    >
                        <p class="inline-flex items-center gap-1.5 text-xs font-bold text-amber-300">
                            <ShieldAlert class="h-4 w-4" />
                            <span>Alasan Moderasi Aktif ({{ listing.open_moderation_action.kode_alasan }})</span>
                        </p>
                        <p class="text-xs text-amber-100 whitespace-pre-line">
                            {{ listing.open_moderation_action.alasan }}
                        </p>
                        <p class="text-[11px] text-amber-200/70">
                            Oleh {{ listing.open_moderation_action.admin_name }} • {{ formatDateTime(listing.open_moderation_action.hidden_at) }}
                        </p>
                    </div>

                    <div v-if="listing.photos.length > 0" class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div
                            v-for="photo in listing.photos"
                            :key="photo.id"
                            class="aspect-video overflow-hidden rounded-2xl border border-[#293443] bg-[#0B1019]"
                        >
                            <img :src="photo.url" :alt="listing.judul" class="h-full w-full object-cover" />
                        </div>
                    </div>
                    <div
                        v-else
                        class="rounded-2xl border border-[#293443] bg-[#0B1019] p-8 text-center text-xs text-[#A7B1C0] space-y-2"
                    >
                        <Laptop class="h-7 w-7 mx-auto text-[#A7B1C0]/50" />
                        <p>Tidak ada foto tersedia.</p>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                        <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-4 space-y-2">
                            <p class="font-bold text-white uppercase text-[11px] tracking-wider">Spesifikasi</p>
                            <div class="grid grid-cols-2 gap-y-1.5 text-[#A7B1C0]">
                                <span>Model</span>
                                <span class="text-white">{{ listing.model }}</span>
                                <span>Prosesor</span>
                                <span class="text-white">{{ listing.prosesor }}</span>
                                <span>RAM</span>
                                <span class="text-white">{{ listing.ram_gb }} GB</span>
                                <span>Penyimpanan</span>
                                <span class="text-white">{{ listing.penyimpanan }}</span>
                                <span>Kondisi</span>
                                <span class="text-white">{{ listing.kondisi }}</span>
                                <span>GPU Dedicated</span>
                                <span class="text-white">{{ listing.gpu_dedicated ? 'Ya' : 'Tidak' }}</span>
                                <span>Tipe 2-in-1</span>
                                <span class="text-white">{{ listing.tipe_2in1 ? 'Ya' : 'Tidak' }}</span>
                            </div>
                        </div>

                        <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-4 space-y-2">
                            <p class="font-bold text-white uppercase text-[11px] tracking-wider">Penjual &amp; Masa Sewa</p>
                            <div class="grid grid-cols-2 gap-y-1.5 text-[#A7B1C0]">
                                <span>Nama Penjual</span>
                                <span class="text-white">{{ listing.seller.name }}</span>
                                <span>NIM</span>
                                <span class="text-white font-mono">{{ listing.seller.nim }}</span>
                                <span>Klik WhatsApp</span>
                                <span class="text-white font-mono">{{ listing.inquiries_count }}</span>
                                <span>Sewa Berakhir</span>
                                <span class="text-white">{{ formatDateTime(listing.lapak?.expires_at || null) }}</span>
                                <span>Waktu Jeda</span>
                                <span class="text-white">{{ formatDateTime(listing.lapak?.paused_at || null) }}</span>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-2xl border border-[#293443] bg-[#0B1019] p-4 space-y-1.5">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-[#A7B1C0]">Deskripsi</p>
                        <p class="text-xs text-white/90 whitespace-pre-line leading-relaxed">{{ listing.deskripsi }}</p>
                    </div>
                </div>
            </div>
        </main>

        <HideListingDialog
            v-model:open="hideDialogOpen"
            :listing="listing"
            :reason-options="reasonOptions"
        />
    </div>
</template>
