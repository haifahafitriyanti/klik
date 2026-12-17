<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { ArrowLeft, CheckCircle2, ExternalLink, FileText, XCircle } from '@lucide/vue';
import { computed, ref } from 'vue';
import { decide as decideAppealRoute } from '@/actions/App/Http/Controllers/Admin/AdminAppealController';
import AdminSidebar from '@/components/admin/AdminSidebar.vue';
import FlashAlert from '@/components/marketplace/FlashAlert.vue';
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

const props = defineProps<{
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

const page = usePage<{
    flash?: { success?: string; error?: string };
}>();

const canShowDecisionActions = computed(
    () =>
        props.feature_enabled &&
        props.appeal.status === 'menunggu' &&
        props.moderation?.status === 'banding',
);

const isDecisionModalOpen = ref(false);
const snapshotAppealId = ref<number>(0);
const snapshotActionId = ref<number>(0);
const decisionForm = useForm({
    decision: 'diterima' as 'diterima' | 'ditolak',
    moderation_action_id: 0,
    catatan_admin: '',
});

const openDecisionModal = (decision: 'diterima' | 'ditolak') => {
    if (!canShowDecisionActions.value || !props.moderation) {
        return;
    }
    snapshotAppealId.value = props.appeal.id;
    snapshotActionId.value = props.moderation.id;
    decisionForm.clearErrors();
    decisionForm.decision = decision;
    decisionForm.moderation_action_id = props.moderation.id;
    decisionForm.catatan_admin = '';
    isDecisionModalOpen.value = true;
};

const closeDecisionModal = () => {
    if (decisionForm.processing) {
        return;
    }
    isDecisionModalOpen.value = false;
    decisionForm.clearErrors();
};

const handleDecisionSubmit = () => {
    if (decisionForm.processing || snapshotAppealId.value <= 0) {
        return;
    }

    decisionForm.moderation_action_id = snapshotActionId.value;
    decisionForm.post(decideAppealRoute.url(snapshotAppealId.value), {
        preserveScroll: true,
        onSuccess: () => {
            const hasFlashSuccess = Boolean(page.props.flash?.success);
            const hasFlashError = Boolean(page.props.flash?.error);
            const hasFormErrors = Object.keys(decisionForm.errors).length > 0;

            if (hasFlashSuccess && !hasFlashError && !hasFormErrors) {
                isDecisionModalOpen.value = false;
                decisionForm.reset('catatan_admin');
            }
        },
    });
};
</script>

<template>
    <div class="min-h-screen bg-[#0B1019] text-[#E6ECF5] flex flex-col lg:flex-row">
        <Head :title="`Inspeksi Banding #${appeal.nomor_banding} — Admin KLiK`" />

        <AdminSidebar active-page="appeals" />

        <main class="flex-1 min-w-0 p-4 sm:p-6 lg:p-8 space-y-6">
            <FlashAlert
                v-if="page.props.flash?.success"
                type="success"
                :message="page.props.flash.success"
            />
            <FlashAlert
                v-if="page.props.flash?.error && !isDecisionModalOpen"
                type="error"
                :message="page.props.flash.error"
            />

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

                    <div v-if="canShowDecisionActions" class="flex flex-wrap items-center gap-3 pt-4 border-t border-white/10">
                        <button
                            type="button"
                            @click="openDecisionModal('diterima')"
                            class="inline-flex items-center gap-2 rounded-xl bg-[#00EFA5] px-4 py-2.5 text-xs font-extrabold text-[#0B1019] hover:bg-[#00d694] transition"
                        >
                            <CheckCircle2 class="h-4 w-4" />
                            <span>Terima Banding</span>
                        </button>
                        <button
                            type="button"
                            @click="openDecisionModal('ditolak')"
                            class="inline-flex items-center gap-2 rounded-xl border border-rose-500/40 bg-rose-500/15 px-4 py-2.5 text-xs font-bold text-rose-200 hover:bg-rose-500/25 transition"
                        >
                            <XCircle class="h-4 w-4" />
                            <span>Tolak Banding</span>
                        </button>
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

        <!-- Dialog Keputusan Banding Administrator (FR-54..57, FR-62, FR-70) -->
        <div
            v-if="isDecisionModalOpen"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-sm p-4 overflow-y-auto"
        >
            <div class="w-full max-w-lg rounded-3xl border border-[#293443] bg-[#141D2A] p-6 sm:p-8 shadow-2xl space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-lg font-extrabold text-white">
                        {{ decisionForm.decision === 'diterima' ? 'Konfirmasi Terima Banding' : 'Konfirmasi Tolak Banding' }}
                    </h3>
                    <button
                        type="button"
                        @click="closeDecisionModal"
                        :disabled="decisionForm.processing"
                        class="text-[#A7B1C0] hover:text-white"
                    >
                        &times;
                    </button>
                </div>

                <!-- Ringkasan Dampak Keputusan -->
                <div
                    class="rounded-xl border p-3.5 text-xs leading-relaxed"
                    :class="
                        decisionForm.decision === 'diterima'
                            ? 'border-[#00EFA5]/30 bg-[#00EFA5]/10 text-[#D5DCE6]'
                            : 'border-rose-500/30 bg-rose-500/10 text-rose-200'
                    "
                >
                    <p v-if="decisionForm.decision === 'diterima'">
                        Banding #{{ appeal.nomor_banding }} akan <strong>diterima</strong>. Listing &amp; lapak kembali aktif, masa sewa digeser sesuai durasi jeda aktual, dan notifikasi <code>appeal_result</code> dikirim ke penjual.
                    </p>
                    <p v-else-if="appeal.nomor_banding < 3">
                        Banding #{{ appeal.nomor_banding }} akan <strong>ditolak</strong>. Tindakan moderasi kembali berstatus <code>menunggu</code> dan penjual mendapatkan tenggat waktu baru untuk mengajukan banding berikutnya.
                    </p>
                    <div v-else class="space-y-1.5">
                        <p>
                            Ini adalah <strong>banding ke-3 (terakhir)</strong>. Penolakan akan menutup lapak secara permanen (<code>ditutup</code>, sisa sewa hangus tanpa refund, <code>paused_at</code> dipertahankan sebagai histori) apabila syarat FR-27 terpenuhi.
                        </p>
                        <p v-if="lapak && !lapak.has_adequate_tc_version" class="font-bold text-amber-300">
                            Peringatan FR-27: Lapak ini adalah lapak lama tanpa persetujuan T&amp;C versi terbaru sehingga penutupan permanen akan diblokir oleh sistem.
                        </p>
                    </div>
                </div>

                <div
                    v-if="actor_separation?.warning"
                    class="rounded-xl border border-amber-500/30 bg-amber-500/10 px-3.5 py-2.5 text-xs text-amber-200"
                >
                    {{ actor_separation.warning }}
                </div>

                <div
                    v-if="decisionForm.errors.decision || page.props.flash?.error"
                    class="rounded-xl border border-rose-500/40 bg-rose-500/15 px-3.5 py-2.5 text-xs text-rose-200"
                >
                    {{ decisionForm.errors.decision || page.props.flash?.error }}
                </div>

                <form @submit.prevent="handleDecisionSubmit" class="space-y-4">
                    <div>
                        <label class="block text-xs font-semibold text-[#A7B1C0] mb-1">
                            {{ decisionForm.decision === 'ditolak' ? 'Alasan Penolakan (Wajib, minimal 10 karakter)' : 'Catatan Keputusan (Opsional)' }}
                        </label>
                        <textarea
                            v-model="decisionForm.catatan_admin"
                            rows="4"
                            maxlength="1000"
                            :required="decisionForm.decision === 'ditolak'"
                            placeholder="Tuliskan catatan atau alasan keputusan secara jelas..."
                            class="w-full rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2.5 text-xs text-white focus:border-[#00EFA5] focus:outline-none"
                        ></textarea>
                        <p v-if="decisionForm.errors.catatan_admin" class="mt-1 text-[11px] text-rose-300">
                            {{ decisionForm.errors.catatan_admin }}
                        </p>
                    </div>

                    <div class="flex justify-end gap-3 pt-4 border-t border-white/10">
                        <button
                            type="button"
                            @click="closeDecisionModal"
                            :disabled="decisionForm.processing"
                            class="rounded-xl px-4 py-2.5 text-xs font-bold text-white hover:bg-white/10 transition disabled:opacity-50"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            :disabled="decisionForm.processing"
                            class="rounded-xl px-5 py-2.5 text-xs font-extrabold transition disabled:opacity-50"
                            :class="
                                decisionForm.decision === 'diterima'
                                    ? 'bg-[#00EFA5] text-[#0B1019] hover:bg-[#00d694]'
                                    : 'bg-rose-500 text-white hover:bg-rose-600'
                            "
                        >
                            {{ decisionForm.processing ? 'Memproses...' : decisionForm.decision === 'diterima' ? 'Konfirmasi Terima' : 'Konfirmasi Tolak' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
