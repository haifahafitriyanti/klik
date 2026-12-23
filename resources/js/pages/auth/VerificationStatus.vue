<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CheckCircle2,
    Clock,
    FileQuestion,
    Image as ImageIcon,
    LogOut,
    ShieldCheck,
    X,
    XCircle,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AuthShowcasePanel from '@/components/AuthShowcasePanel.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { home, logout } from '@/routes';
import { upload } from '@/routes/verification/ktm';

const props = defineProps<{
    user: {
        name: string;
        nim: string;
        status_verifikasi: 'menunggu' | 'ditolak' | 'disetujui';
        alasan_penolakan: string | null;
        has_ktm: boolean;
    };
    status?: string;
}>();

const form = useForm<{ ktm: File | null }>({
    ktm: null,
});

const previewUrl = ref<string | null>(null);
const fileInputRef = ref<HTMLInputElement | null>(null);
const clientError = ref<string | null>(null);

const verificationState = computed<
    'unsubmitted' | 'pending' | 'rejected' | 'approved'
>(() => {
    if (props.user.status_verifikasi === 'disetujui') {
        return 'approved';
    }
    if (props.user.status_verifikasi === 'ditolak') {
        return 'rejected';
    }
    return props.user.has_ktm ? 'pending' : 'unsubmitted';
});

const statusDescription = computed(() => {
    switch (verificationState.value) {
        case 'unsubmitted':
            return 'Unggah foto KTM Anda untuk memverifikasi identitas civitas akademika PNP.';
        case 'pending':
            return 'Foto KTM Anda telah diterima dan sedang dalam proses verifikasi oleh admin.';
        case 'rejected':
            return 'Pengajuan verifikasi sebelumnya ditolak. Silakan periksa catatan dan unggah ulang foto KTM Anda.';
        case 'approved':
            return 'Akun Anda telah terverifikasi dan siap digunakan untuk bertransaksi di KLiK.';
    }
});

const canUploadKtm = computed(
    () =>
        verificationState.value === 'unsubmitted' ||
        verificationState.value === 'rejected',
);

const handleFileChange = (e: Event) => {
    const target = e.target as HTMLInputElement;
    clientError.value = null;

    if (!target.files || target.files.length === 0) {
        form.ktm = null;
        if (previewUrl.value) {
            URL.revokeObjectURL(previewUrl.value);
            previewUrl.value = null;
        }
        return;
    }

    const file = target.files[0];
    const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];

    if (!allowedTypes.includes(file.type)) {
        clientError.value =
            'Format file tidak didukung. Harap unggah foto dengan format JPG, JPEG, PNG, atau WebP.';
        form.ktm = null;
        target.value = '';
        if (previewUrl.value) {
            URL.revokeObjectURL(previewUrl.value);
            previewUrl.value = null;
        }
        return;
    }

    // Max 5 MB = 5 * 1024 * 1024 bytes
    if (file.size > 5 * 1024 * 1024) {
        clientError.value =
            'Ukuran file terlalu besar. Maksimal ukuran foto KTM adalah 5 MB.';
        form.ktm = null;
        target.value = '';
        if (previewUrl.value) {
            URL.revokeObjectURL(previewUrl.value);
            previewUrl.value = null;
        }
        return;
    }

    form.ktm = file;
    if (previewUrl.value) {
        URL.revokeObjectURL(previewUrl.value);
    }
    previewUrl.value = URL.createObjectURL(file);
};

const removeSelectedFile = () => {
    form.ktm = null;
    clientError.value = null;
    if (fileInputRef.value) {
        fileInputRef.value.value = '';
    }
    if (previewUrl.value) {
        URL.revokeObjectURL(previewUrl.value);
        previewUrl.value = null;
    }
};

const submitKtm = () => {
    if (!form.ktm) {
        clientError.value = 'Silakan pilih foto KTM terlebih dahulu.';
        return;
    }

    form.post(upload.url(), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            removeSelectedFile();
        },
    });
};
</script>

<template>
    <Head
        title="Status Verifikasi Akun - KLiK Marketplace Laptop Mahasiswa PNP"
    />

    <div
        class="min-h-screen w-full bg-[#101319] text-[#F8FAFC] antialiased selection:bg-[#71E8AD] selection:text-[#101319]"
    >
        <div class="grid min-h-screen w-full grid-cols-1 lg:grid-cols-2">
            <!-- Sisi Kiri: Panel Autentikasi Bersama KLiK -->
            <AuthShowcasePanel />

            <!-- Sisi Kanan: Status Verifikasi & Unggah KTM -->
            <div
                class="flex min-h-screen flex-col items-center justify-center bg-[#101319] px-5 py-6 sm:px-10 lg:px-12 xl:px-16"
            >
                <!-- Header Mobile -->
                <div
                    class="mb-6 flex w-full max-w-[480px] items-center justify-between lg:hidden"
                >
                    <Link
                        :href="home()"
                        class="inline-flex items-center focus-visible:outline-none"
                    >
                        <img
                            src="/images/logo-klik.png"
                            alt="KLiK"
                            class="-ml-6 h-11 w-auto object-contain"
                        />
                    </Link>
                    <Link
                        :href="home()"
                        class="text-xs text-[#A3A9B4] transition-colors hover:text-[#F8FAFC]"
                    >
                        &larr; Beranda
                    </Link>
                </div>

                <!-- Konten Utama (Referensi lebar 480px) -->
                <div class="w-full max-w-[480px] space-y-5">
                    <!-- Badge, Judul, & Deskripsi -->
                    <div class="space-y-2.5">
                        <div
                            class="inline-flex items-center gap-1.5 rounded-full border border-[#71E8AD]/30 bg-[#71E8AD]/10 px-3 py-1 text-xs font-semibold text-[#71E8AD]"
                        >
                            <ShieldCheck class="h-3.5 w-3.5 shrink-0" />
                            <span>Verifikasi Identitas Kampus</span>
                        </div>

                        <div class="space-y-1">
                            <h1
                                class="text-2xl font-bold tracking-tight text-[#F8FAFC] sm:text-[28px]"
                            >
                                Status Verifikasi Akun
                            </h1>
                            <p class="text-sm leading-relaxed text-[#A3A9B4]">
                                {{ statusDescription }}
                            </p>
                        </div>
                    </div>

                    <!-- Flash Notification -->
                    <div
                        v-if="status"
                        class="flex items-start gap-2.5 rounded-xl border border-[#71E8AD]/30 bg-[#71E8AD]/10 p-3.5 text-xs font-medium text-[#71E8AD]"
                    >
                        <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
                        <span class="leading-relaxed">{{ status }}</span>
                    </div>

                    <!-- Card Informasi Pengguna -->
                    <div
                        class="rounded-xl border border-[#303640] bg-[#1C212A] p-4 space-y-3"
                    >
                        <div class="flex items-center justify-between gap-4 text-sm">
                            <span class="text-[#A3A9B4]">Nama</span>
                            <span class="truncate font-semibold text-[#F8FAFC]">
                                {{ user.name }}
                            </span>
                        </div>

                        <div class="flex items-center justify-between gap-4 text-sm">
                            <span class="text-[#A3A9B4]">NIM</span>
                            <span
                                class="font-mono font-semibold tracking-wide text-[#F8FAFC]"
                            >
                                {{ user.nim }}
                            </span>
                        </div>

                        <div
                            class="flex items-center justify-between gap-4 border-t border-[#303640] pt-3"
                        >
                            <span class="text-sm text-[#A3A9B4]">
                                Status Akun
                            </span>

                            <!-- Belum Mengunggah KTM (Slate/Abu-abu) -->
                            <span
                                v-if="verificationState === 'unsubmitted'"
                                class="inline-flex items-center gap-1.5 rounded-full border border-slate-500/30 bg-slate-500/15 px-3 py-1 text-xs font-semibold text-slate-300"
                            >
                                <FileQuestion class="h-3.5 w-3.5" />
                                Belum Mengunggah KTM
                            </span>

                            <!-- Menunggu Verifikasi (Amber) -->
                            <span
                                v-else-if="verificationState === 'pending'"
                                class="inline-flex items-center gap-1.5 rounded-full border border-amber-500/30 bg-amber-500/15 px-3 py-1 text-xs font-semibold text-amber-300"
                            >
                                <Clock class="h-3.5 w-3.5" />
                                Menunggu Verifikasi
                            </span>

                            <!-- Verifikasi Ditolak (Merah) -->
                            <span
                                v-else-if="verificationState === 'rejected'"
                                class="inline-flex items-center gap-1.5 rounded-full border border-rose-500/30 bg-rose-500/15 px-3 py-1 text-xs font-semibold text-rose-300"
                            >
                                <XCircle class="h-3.5 w-3.5" />
                                Verifikasi Ditolak
                            </span>

                            <!-- Terverifikasi (Hijau) -->
                            <span
                                v-else
                                class="inline-flex items-center gap-1.5 rounded-full border border-[#71E8AD]/30 bg-[#71E8AD]/15 px-3 py-1 text-xs font-semibold text-[#71E8AD]"
                            >
                                <CheckCircle2 class="h-3.5 w-3.5" />
                                Terverifikasi
                            </span>
                        </div>
                    </div>

                    <!-- Info Menunggu Verifikasi (Sudah Unggah KTM) -->
                    <div
                        v-if="verificationState === 'pending'"
                        class="space-y-2 rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs text-amber-200"
                    >
                        <div class="flex items-center gap-2 font-semibold text-amber-300">
                            <Clock class="h-4 w-4 shrink-0" />
                            <span>KTM Anda Sedang Diverifikasi oleh Admin PNP</span>
                        </div>
                        <p class="leading-relaxed text-amber-200/90">
                            Dokumen KTM Anda telah berhasil diterima dan sedang dalam antrean pemeriksaan tim administrator KLiK pada hari kerja (Senin &ndash; Jumat).
                        </p>
                        <p class="font-medium text-amber-300">
                            Fitur sewa lapak dan pasang listing laptop akan aktif otomatis setelah akun disetujui.
                        </p>
                    </div>

                    <!-- Info Verifikasi Ditolak -->
                    <div
                        v-if="verificationState === 'rejected'"
                        class="space-y-2.5 rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-xs text-rose-200"
                    >
                        <div class="flex items-center gap-2 font-semibold text-rose-300">
                            <AlertTriangle class="h-4 w-4 shrink-0" />
                            <span>Pengajuan Verifikasi Sebelumnya Ditolak</span>
                        </div>
                        <div
                            class="space-y-1 rounded-[10px] border border-rose-500/20 bg-rose-950/50 p-3"
                        >
                            <span class="font-semibold text-rose-300">
                                Alasan Penolakan:
                            </span>
                            <p class="font-medium text-[#F8FAFC]">
                                {{
                                    user.alasan_penolakan ||
                                    'Dokumen KTM tidak memenuhi persyaratan keaslian atau tidak terbaca dengan jelas.'
                                }}
                            </p>
                        </div>
                    </div>

                    <!-- Area Unggah Foto KTM (Belum Unggah atau Ditolak) -->
                    <form
                        v-if="canUploadKtm"
                        @submit.prevent="submitKtm"
                        class="space-y-4"
                    >
                        <div class="space-y-2">
                            <div class="flex items-baseline justify-between gap-2">
                                <label class="text-sm font-semibold text-[#F8FAFC]">
                                    {{
                                        verificationState === 'rejected'
                                            ? 'Unggah Ulang Foto KTM'
                                            : 'Unggah Foto KTM'
                                    }}
                                </label>
                                <span class="text-xs text-[#A3A9B4]">
                                    JPG, PNG, WebP &bull; Maks. 5 MB
                                </span>
                            </div>

                            <!-- Drop / File Input Box -->
                            <div
                                v-if="!previewUrl"
                                class="group flex cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed border-[#303640] bg-[#1C212A]/60 px-5 py-6 text-center transition-colors hover:border-[#71E8AD]/60 hover:bg-[#1C212A]"
                                @click="fileInputRef?.click()"
                            >
                                <div
                                    class="mb-2.5 flex h-11 w-11 items-center justify-center rounded-[10px] border border-[#303640] bg-[#101319] text-[#A3A9B4] transition-colors group-hover:border-[#71E8AD]/40 group-hover:text-[#71E8AD]"
                                >
                                    <ImageIcon class="h-5 w-5" />
                                </div>
                                <p
                                    class="text-sm font-semibold text-[#F8FAFC] transition-colors group-hover:text-[#71E8AD]"
                                >
                                    Pilih file foto KTM dari perangkat Anda
                                </p>
                                <p class="mt-1 text-xs text-[#A3A9B4]">
                                    Pastikan nama, NIM, dan logo PNP terlihat jelas tanpa buram
                                </p>
                                <input
                                    ref="fileInputRef"
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    class="hidden"
                                    @change="handleFileChange"
                                />
                            </div>

                            <!-- Pratinjau Foto KTM -->
                            <div v-else class="space-y-2">
                                <div
                                    class="relative overflow-hidden rounded-xl border border-[#303640] bg-[#1C212A] p-2"
                                >
                                    <img
                                        :src="previewUrl"
                                        alt="Pratinjau Foto KTM"
                                        class="max-h-48 w-full rounded-[10px] object-contain"
                                    />
                                    <button
                                        type="button"
                                        @click="removeSelectedFile"
                                        class="absolute top-3.5 right-3.5 flex h-8 w-8 cursor-pointer items-center justify-center rounded-full bg-[#101319]/85 text-[#F8FAFC] transition-colors hover:bg-rose-600"
                                        title="Hapus dan pilih ulang"
                                    >
                                        <X class="h-4 w-4" />
                                    </button>
                                </div>
                                <p
                                    class="text-center font-mono text-xs text-[#A3A9B4]"
                                >
                                    {{ form.ktm?.name }} ({{
                                        (
                                            (form.ktm?.size || 0) /
                                            1024 /
                                            1024
                                        ).toFixed(2)
                                    }}
                                    MB)
                                </p>
                            </div>

                            <InputError :message="clientError || form.errors.ktm" />
                        </div>

                        <!-- Tombol Kirim Foto KTM (Tinggi 48px) -->
                        <Button
                            type="submit"
                            class="flex h-12 w-full cursor-pointer items-center justify-center gap-2 rounded-xl bg-[#71E8AD] text-sm font-semibold text-[#101319] transition-colors hover:bg-[#5FD99D] disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="form.processing || !form.ktm"
                        >
                            <Spinner v-if="form.processing" />
                            <span>
                                {{
                                    form.processing
                                        ? 'Mengunggah...'
                                        : verificationState === 'rejected'
                                          ? 'Kirim Ulang Foto KTM'
                                          : 'Kirim Foto KTM'
                                }}
                            </span>
                        </Button>
                    </form>

                    <!-- Divider -->
                    <div class="border-t border-[#303640]" />

                    <!-- Tombol Keluar dari Akun (Outline + Ikon Logout, Tinggi 48px) -->
                    <Link
                        :href="logout.url()"
                        method="post"
                        as="button"
                        class="flex h-12 w-full cursor-pointer items-center justify-center gap-2 rounded-xl border border-[#303640] bg-transparent text-sm font-semibold text-[#F8FAFC] transition-colors hover:border-[#A3A9B4]/60 hover:bg-[#1C212A]"
                    >
                        <LogOut class="h-4 w-4 text-[#A3A9B4]" />
                        <span>Keluar dari Akun</span>
                    </Link>
                </div>
            </div>
        </div>
    </div>
</template>
