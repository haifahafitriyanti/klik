<script setup lang="ts">
import { ref, computed } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import CategoryCompatibilityNotice from '@/components/marketplace/CategoryCompatibilityNotice.vue';
import FlashAlert from '@/components/marketplace/FlashAlert.vue';
import MarketplaceNavbar from '@/components/marketplace/MarketplaceNavbar.vue';
import MarketplaceFooter from '@/components/marketplace/MarketplaceFooter.vue';

interface PlanItem {
    id: number;
    nama: string;
    is_custom: boolean;
    durasi_hari: number | null;
    harga: number | null;
    harga_per_minggu: number | null;
    is_active?: boolean;
}

interface CategoryItem {
    id: number;
    nama: string;
    prioritas: number;
    kriteria?: string;
}

interface BrandItem {
    id: number;
    nama: string;
}

interface Props {
    plans: PlanItem[];
    categories: CategoryItem[];
    brands: BrandItem[];
    selectedPlanId?: number;
    initialWeeks?: number;
    tcVersion?: string;
}

const props = withDefaults(defineProps<Props>(), {
    selectedPlanId: 1,
    initialWeeks: 4,
    tcVersion: '',
});

const form = useForm({
    plan_id: props.selectedPlanId || 1,
    custom_weeks: props.initialWeeks || 4,
    judul: '',
    category_id: '' as unknown as number,
    brand_id: '' as unknown as number,
    model: '',
    prosesor: '',
    ram_gb: 8,
    penyimpanan: '',
    gpu_dedicated: false,
    tipe_2in1: false,
    berat_kg: null as number | null,
    kondisi: 'Bekas - Pemakaian Wajar',
    harga: '' as unknown as number,
    deskripsi: '',
    no_wa: '',
    photos: [] as File[],
    syarat_ketentuan: false,
    tc_version: props.tcVersion,
});

const selectedPlan = computed(() => {
    return props.plans.find((p) => p.id === form.plan_id) || props.plans[0];
});

const computedDays = computed(() => {
    if (selectedPlan.value?.is_custom) {
        return (form.custom_weeks || 1) * 7;
    }
    return selectedPlan.value?.durasi_hari || 0;
});

const computedPrice = computed(() => {
    if (selectedPlan.value?.is_custom) {
        const rate = selectedPlan.value?.harga_per_minggu ?? 0;
        return (form.custom_weeks || 1) * rate;
    }
    return selectedPlan.value?.harga || 0;
});

// FR-25: Rekomendasi paket tetap aktif yang lebih hemat & durasi >= paket custom
const recommendedFixedPlan = computed(() => {
    if (!selectedPlan.value?.is_custom) {
        return null;
    }

    const customDays = computedDays.value;
    const customPrice = computedPrice.value;

    let best: PlanItem | null = null;

    for (const plan of props.plans) {
        if (plan.is_custom || plan.is_active === false) {
            continue;
        }

        const planDays = plan.durasi_hari ?? 0;
        const planPrice = plan.harga ?? 0;

        if (planDays < customDays || planPrice >= customPrice) {
            continue;
        }

        if (
            !best ||
            planPrice < (best.harga ?? 0) ||
            (planPrice === (best.harga ?? 0) && planDays > (best.durasi_hari ?? 0))
        ) {
            best = plan;
        }
    }

    if (!best) {
        return null;
    }

    const bestPrice = best.harga ?? 0;

    return {
        id: best.id,
        nama: best.nama,
        durasi_hari: best.durasi_hari ?? 0,
        harga: bestPrice,
        hemat: customPrice - bestPrice,
    };
});

const applyRecommendedPlan = () => {
    if (!recommendedFixedPlan.value) {
        return;
    }

    // Hanya mengubah plan_id saat pengguna menekan tombol; isian laptop & foto sementara tetap dipertahankan
    form.plan_id = recommendedFixedPlan.value.id;
};

const computedEndDate = computed(() => {
    const d = new Date();
    d.setDate(d.getDate() + computedDays.value);
    return d.toLocaleDateString('id-ID', { day: '2-digit', month: 'long', year: 'numeric' });
});

const decrementWeeks = () => {
    if (form.custom_weeks > 1) {
        form.custom_weeks--;
    }
};

const incrementWeeks = () => {
    if (form.custom_weeks < 52) {
        form.custom_weeks++;
    }
};

// Photo Upload State & Preview
const photoPreviews = ref<string[]>([]);
const photoError = ref<string | null>(null);

const handlePhotoUpload = (e: Event) => {
    const target = e.target as HTMLInputElement;
    if (!target.files) return;

    photoError.value = null;
    const files = Array.from(target.files);

    if (form.photos.length + files.length > 5) {
        photoError.value = 'Maksimal 5 foto laptop.';
        return;
    }

    for (const file of files) {
        if (!file.type.match(/^image\/(jpeg|jpg|png|webp)$/)) {
            photoError.value = 'Format foto harus berupa JPG, PNG, atau WebP.';
            return;
        }
        if (file.size > 2 * 1024 * 1024) {
            photoError.value = `Ukuran foto ${file.name} melebihi 2MB.`;
            return;
        }

        form.photos.push(file);
        const reader = new FileReader();
        reader.onload = (event) => {
            if (event.target?.result) {
                photoPreviews.value.push(event.target.result as string);
            }
        };
        reader.readAsDataURL(file);
    }

    target.value = '';
};

const removePhoto = (index: number) => {
    form.photos.splice(index, 1);
    photoPreviews.value.splice(index, 1);
};

const submitCheckout = () => {
    form.post('/sewa-lapak/checkout', {
        forceFormData: true,
        preserveScroll: true,
    });
};
</script>

<template>
    <Head title="Sewa Lapak & Pasang Listing Laptop - KLiK PNP" />

    <div class="min-h-screen flex flex-col bg-[#060A12] text-[#F7F9FB]">
        <MarketplaceNavbar />

        <!-- Breadcrumb Header -->
        <div class="border-b border-white/5 bg-[#060A12]/80 py-4 backdrop-blur-md">
            <div class="mx-auto w-full max-w-[1600px] px-6 sm:px-8 lg:px-12 xl:px-16">
                <nav class="flex items-center gap-2 text-xs font-medium text-[#A4AEBB]">
                    <Link href="/" class="transition hover:text-[#00EFA5]">Beranda</Link>
                    <span class="text-white/30">/</span>
                    <a href="/#sewa-lapak" class="transition hover:text-[#00EFA5]">Sewa Lapak</a>
                    <span class="text-white/30">/</span>
                    <span class="text-[#00EFA5] font-semibold">Form Checkout Listing</span>
                </nav>
            </div>
        </div>

        <main class="grow py-10 sm:py-16">
            <div class="mx-auto w-full max-w-[1400px] px-6 sm:px-8 lg:px-12">
                <FlashAlert />

                <!-- Page Title -->
                <div class="text-center max-w-3xl mx-auto mb-12">
                    <span class="inline-flex items-center gap-2 rounded-full border border-[#00EFA5]/30 bg-[#00EFA5]/10 px-3.5 py-1 text-xs font-bold text-[#00EFA5] backdrop-blur-md">
                        <span class="h-2 w-2 rounded-full bg-[#00EFA5] animate-pulse" />
                        Lapak Digital Terverifikasi KLiK
                    </span>
                    <h1 class="mt-4 text-3xl font-black tracking-tight text-white sm:text-4xl lg:text-5xl">
                        Sewa Lapak &amp; Pasang Listing
                    </h1>
                    <p class="mt-3 text-sm sm:text-base text-[#A4AEBB] leading-relaxed">
                        Pilih paket sewa lapak dan lengkapi spesifikasi laptop bekas yang ingin kamu jual. Listing laptop akan otomatis aktif segera setelah pembayaran terverifikasi.
                    </p>
                </div>

                <form @submit.prevent="submitCheckout" class="space-y-10">
                    <!-- SECTION 1: PILIHAN PAKET SEWA (FR-12, FR-20, FR-24) -->
                    <div class="rounded-3xl border border-white/10 bg-[#0E1522]/90 p-6 sm:p-10 backdrop-blur-md shadow-2xl">
                        <div class="flex items-center justify-between border-b border-white/5 pb-4 mb-6">
                            <div>
                                <h2 class="text-xl font-bold text-white tracking-tight flex items-center gap-2.5">
                                    <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-[#00EFA5]/15 text-[#00EFA5] text-sm font-extrabold border border-[#00EFA5]/30">
                                        1
                                    </span>
                                    Pilih Paket Sewa Lapak
                                </h2>
                                <p class="text-xs sm:text-sm text-[#A4AEBB] mt-1">
                                    Satu lapak menampung 1 listing aktif. Pilihan paket menentukan lama masa tayang listing kamu.
                                </p>
                            </div>
                            <span class="text-xs font-semibold text-[#00EFA5] bg-[#00EFA5]/10 border border-[#00EFA5]/25 rounded-full px-3 py-1 hidden sm:inline-block">
                                0% Komisi Transaksi
                            </span>
                        </div>

                        <!-- 3 Pilihan Paket Radio Cards -->
                        <div class="grid grid-cols-1 gap-5 md:grid-cols-3">
                            <label
                                v-for="plan in plans"
                                :key="plan.id"
                                class="relative flex flex-col justify-between rounded-2xl border p-5 sm:p-6 cursor-pointer transition-all duration-200"
                                :class="form.plan_id === plan.id
                                    ? 'border-[#00EFA5] bg-[#00EFA5]/10 shadow-[0_0_30px_rgba(0,239,165,0.15)] ring-1 ring-[#00EFA5]'
                                    : 'border-white/10 bg-black/40 hover:border-white/30 hover:bg-white/5'"
                            >
                                <div class="flex items-start justify-between">
                                    <div>
                                        <div class="flex items-center gap-2">
                                            <input
                                                type="radio"
                                                v-model="form.plan_id"
                                                :value="plan.id"
                                                class="h-4 w-4 text-[#00EFA5] focus:ring-[#00EFA5] border-white/20 bg-black/50"
                                            />
                                            <span class="text-lg font-bold text-white">{{ plan.nama }}</span>
                                        </div>
                                        <p class="mt-2 text-xs text-[#A4AEBB]">
                                            <template v-if="!plan.is_custom">
                                                Durasi {{ plan.durasi_hari }} hari ({{ Math.round((plan.durasi_hari || 0) / 30) }} bulan)
                                            </template>
                                            <template v-else>
                                                Durasi fleksibel per minggu
                                            </template>
                                        </p>
                                    </div>
                                    <span v-if="plan.nama === '5 Bulan'" class="rounded-full bg-[#F18A38] px-2 py-0.5 text-[10px] font-black text-black uppercase">
                                        Favorit
                                    </span>
                                </div>

                                <div class="mt-6 pt-4 border-t border-white/5">
                                    <template v-if="!plan.is_custom">
                                        <div class="text-2xl font-black text-white">
                                            Rp{{ (plan.harga || 0).toLocaleString('id-ID') }}
                                        </div>
                                        <div class="text-[11px] text-[#A4AEBB] mt-0.5">
                                            Sekitar Rp{{ Math.round((plan.harga || 0) / (plan.durasi_hari || 1)) }}/hari
                                        </div>
                                    </template>
                                    <template v-else>
                                        <div class="text-2xl font-black text-white">
                                            Rp{{ (plan.harga_per_minggu ?? 0).toLocaleString('id-ID') }}
                                        </div>
                                        <div class="text-[11px] text-[#A4AEBB] mt-0.5">
                                            Per minggu (1 s/d 52 minggu)
                                        </div>
                                    </template>
                                </div>
                            </label>
                        </div>

                        <!-- Selector Minggu jika Paket Custom Dipilih -->
                        <div v-if="selectedPlan?.is_custom" class="mt-6 rounded-2xl border border-[#00EFA5]/30 bg-[#00EFA5]/5 p-5 transition-all">
                            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div>
                                    <span class="text-sm font-bold text-white">Tentukan Durasi Paket Custom:</span>
                                    <p class="text-xs text-[#A4AEBB] mt-0.5">
                                        Pilih antara 1 sampai 52 minggu sesuai kebutuhan perkuliahanmu.
                                    </p>
                                </div>
                                <div class="flex items-center gap-3">
                                    <button
                                        type="button"
                                        @click="decrementWeeks"
                                        :disabled="form.custom_weeks <= 1"
                                        class="flex h-10 w-10 items-center justify-center rounded-xl border border-white/20 bg-black/60 text-lg font-bold text-white transition hover:border-[#00EFA5] hover:text-[#00EFA5] disabled:opacity-30 disabled:cursor-not-allowed"
                                    >
                                        −
                                    </button>
                                    <div class="w-24 text-center">
                                        <span class="text-xl font-extrabold text-[#00EFA5]">{{ form.custom_weeks }}</span>
                                        <span class="text-xs text-[#A4AEBB] block">Minggu</span>
                                    </div>
                                    <button
                                        type="button"
                                        @click="incrementWeeks"
                                        :disabled="form.custom_weeks >= 52"
                                        class="flex h-10 w-10 items-center justify-center rounded-xl border border-white/20 bg-black/60 text-lg font-bold text-white transition hover:border-[#00EFA5] hover:text-[#00EFA5] disabled:opacity-30 disabled:cursor-not-allowed"
                                    >
                                        +
                                    </button>
                                </div>
                            </div>

                            <div class="mt-4">
                                <input
                                    type="range"
                                    v-model.number="form.custom_weeks"
                                    min="1"
                                    max="52"
                                    class="h-2 w-full cursor-pointer appearance-none rounded-lg bg-white/20 accent-[#00EFA5]"
                                />
                                <div class="mt-1 flex justify-between text-[11px] text-[#A4AEBB]">
                                    <span>1 Minggu</span>
                                    <span>26 Minggu</span>
                                    <span>52 Minggu</span>
                                </div>
                            </div>

                            <!-- FR-25: Banner Rekomendasi Paket Tetap Lebih Hemat -->
                            <div
                                v-if="recommendedFixedPlan"
                                class="mt-5 rounded-2xl border border-[#00EFA5]/40 bg-[#0A1D16]/90 p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4"
                            >
                                <div class="space-y-1">
                                    <div class="flex items-center gap-2 text-xs font-extrabold text-[#00EFA5]">
                                        <span>Rekomendasi Lebih Hemat: Paket {{ recommendedFixedPlan.nama }}</span>
                                    </div>
                                    <p class="text-xs text-[#D3DCE6] leading-relaxed">
                                        Dengan memilih <strong>Paket {{ recommendedFixedPlan.nama }}</strong> ({{ recommendedFixedPlan.durasi_hari }} hari, Rp{{ recommendedFixedPlan.harga.toLocaleString('id-ID') }}), kamu mendapatkan durasi lebih panjang dan <strong>hemat Rp{{ recommendedFixedPlan.hemat.toLocaleString('id-ID') }}</strong> dibanding custom {{ form.custom_weeks }} minggu.
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    @click="applyRecommendedPlan"
                                    class="shrink-0 rounded-xl bg-[#00EFA5] px-4 py-2.5 text-xs font-extrabold text-[#0B101A] shadow-[0_0_15px_rgba(0,239,165,0.3)] transition hover:bg-[#00d694]"
                                >
                                    Pilih Paket {{ recommendedFixedPlan.nama }}
                                </button>
                            </div>
                        </div>

                        <!-- Live Summary Box -->
                        <div class="mt-6 flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-white/10 bg-black/50 p-4 sm:p-5">
                            <div class="space-y-0.5">
                                <span class="text-xs text-[#A4AEBB]">Ringkasan Paket:</span>
                                <div class="text-base font-bold text-white">
                                    {{ selectedPlan?.nama }} • {{ computedDays }} Hari Sewa
                                </div>
                                <div class="text-xs text-[#A4AEBB]">
                                    Estimasi masa aktif hingga: <strong class="text-[#00EFA5]">{{ computedEndDate }}</strong>
                                </div>
                            </div>
                            <div class="text-right">
                                <span class="text-xs text-[#A4AEBB] block">Total Biaya Sewa:</span>
                                <span class="text-2xl sm:text-3xl font-black text-[#00EFA5]">
                                    Rp{{ computedPrice.toLocaleString('id-ID') }}
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- SECTION 2: FORM SPESIFIKASI LAPTOP (FR-30) -->
                    <div class="rounded-3xl border border-white/10 bg-[#0E1522]/90 p-6 sm:p-10 backdrop-blur-md shadow-2xl space-y-8">
                        <div class="border-b border-white/5 pb-4">
                            <h2 class="text-xl font-bold text-white tracking-tight flex items-center gap-2.5">
                                <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-[#00EFA5]/15 text-[#00EFA5] text-sm font-extrabold border border-[#00EFA5]/30">
                                    2
                                </span>
                                Spesifikasi Laptop (FR-30)
                            </h2>
                            <p class="text-xs sm:text-sm text-[#A4AEBB] mt-1">
                                Berikan informasi lengkap dan akurat agar calon pembeli dapat menilai kondisi laptop dengan tepat.
                            </p>
                        </div>

                        <!-- Row 1: Judul Listing -->
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                Judul Listing Laptop <span class="text-rose-400">*</span>
                            </label>
                            <input
                                type="text"
                                v-model="form.judul"
                                placeholder="Contoh: Lenovo ThinkPad T480 Core i5 RAM 16GB SSD 512GB Mulus Siap Pakai"
                                maxlength="150"
                                class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-3 text-sm text-white placeholder-[#505D70] transition focus:border-[#00EFA5] focus:outline-none focus:ring-1 focus:ring-[#00EFA5]"
                            />
                            <div v-if="form.errors.judul" class="mt-1.5 text-xs text-rose-400">
                                {{ form.errors.judul }}
                            </div>
                        </div>

                        <!-- Row 2: Kategori & Merek -->
                        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <div>
                                <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                    Kategori Laptop <span class="text-rose-400">*</span>
                                </label>
                                <select
                                    v-model="form.category_id"
                                    class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-3 text-sm text-white transition focus:border-[#00EFA5] focus:outline-none focus:ring-1 focus:ring-[#00EFA5]"
                                >
                                    <option value="" disabled class="bg-[#0E1522] text-[#A4AEBB]">Pilih Kategori</option>
                                    <option v-for="cat in categories" :key="cat.id" :value="cat.id" class="bg-[#0E1522] text-white">
                                        {{ cat.nama }} ({{ cat.kriteria }})
                                    </option>
                                </select>
                                <div v-if="form.errors.category_id" class="mt-1.5 text-xs text-rose-400">
                                    {{ form.errors.category_id }}
                                </div>
                                <CategoryCompatibilityNotice
                                    :specs="form"
                                    :categories="categories"
                                    :brands="brands"
                                    @select="(id) => (form.category_id = id)"
                                />
                            </div>

                            <div>
                                <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                    Merek Laptop <span class="text-rose-400">*</span>
                                </label>
                                <select
                                    v-model="form.brand_id"
                                    class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-3 text-sm text-white transition focus:border-[#00EFA5] focus:outline-none focus:ring-1 focus:ring-[#00EFA5]"
                                >
                                    <option value="" disabled class="bg-[#0E1522] text-[#A4AEBB]">Pilih Merek</option>
                                    <option v-for="brand in brands" :key="brand.id" :value="brand.id" class="bg-[#0E1522] text-white">
                                        {{ brand.nama }}
                                    </option>
                                </select>
                                <div v-if="form.errors.brand_id" class="mt-1.5 text-xs text-rose-400">
                                    {{ form.errors.brand_id }}
                                </div>
                            </div>
                        </div>

                        <!-- Row 3: Model & Prosesor -->
                        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <div>
                                <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                    Model / Seri Laptop <span class="text-rose-400">*</span>
                                </label>
                                <input
                                    type="text"
                                    v-model="form.model"
                                    placeholder="Contoh: ThinkPad T480 / ROG Strix G15"
                                    maxlength="100"
                                    class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-3 text-sm text-white placeholder-[#505D70] transition focus:border-[#00EFA5] focus:outline-none focus:ring-1 focus:ring-[#00EFA5]"
                                />
                                <div v-if="form.errors.model" class="mt-1.5 text-xs text-rose-400">
                                    {{ form.errors.model }}
                                </div>
                            </div>

                            <div>
                                <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                    Prosesor (CPU) <span class="text-rose-400">*</span>
                                </label>
                                <input
                                    type="text"
                                    v-model="form.prosesor"
                                    placeholder="Contoh: Intel Core i5-8350U / Ryzen 5 5600H"
                                    maxlength="100"
                                    class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-3 text-sm text-white placeholder-[#505D70] transition focus:border-[#00EFA5] focus:outline-none focus:ring-1 focus:ring-[#00EFA5]"
                                />
                                <div v-if="form.errors.prosesor" class="mt-1.5 text-xs text-rose-400">
                                    {{ form.errors.prosesor }}
                                </div>
                            </div>
                        </div>

                        <!-- Row 4: RAM & Penyimpanan & Berat -->
                        <div class="grid grid-cols-1 gap-6 sm:grid-cols-3">
                            <div>
                                <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                    RAM (GB) <span class="text-rose-400">*</span>
                                </label>
                                <input
                                    type="number"
                                    v-model.number="form.ram_gb"
                                    min="1"
                                    max="128"
                                    placeholder="Contoh: 8 atau 16"
                                    class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-3 text-sm text-white placeholder-[#505D70] transition focus:border-[#00EFA5] focus:outline-none focus:ring-1 focus:ring-[#00EFA5]"
                                />
                                <div v-if="form.errors.ram_gb" class="mt-1.5 text-xs text-rose-400">
                                    {{ form.errors.ram_gb }}
                                </div>
                            </div>

                            <div>
                                <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                    Penyimpanan <span class="text-rose-400">*</span>
                                </label>
                                <input
                                    type="text"
                                    v-model="form.penyimpanan"
                                    placeholder="Contoh: 512 GB NVMe SSD"
                                    maxlength="50"
                                    class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-3 text-sm text-white placeholder-[#505D70] transition focus:border-[#00EFA5] focus:outline-none focus:ring-1 focus:ring-[#00EFA5]"
                                />
                                <div v-if="form.errors.penyimpanan" class="mt-1.5 text-xs text-rose-400">
                                    {{ form.errors.penyimpanan }}
                                </div>
                            </div>

                            <div>
                                <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                    Berat (Kg) <span class="text-white/40">(Opsional)</span>
                                </label>
                                <input
                                    type="number"
                                    step="0.01"
                                    v-model.number="form.berat_kg"
                                    placeholder="Contoh: 1.45"
                                    class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-3 text-sm text-white placeholder-[#505D70] transition focus:border-[#00EFA5] focus:outline-none focus:ring-1 focus:ring-[#00EFA5]"
                                />
                                <div v-if="form.errors.berat_kg" class="mt-1.5 text-xs text-rose-400">
                                    {{ form.errors.berat_kg }}
                                </div>
                            </div>
                        </div>

                        <!-- Row 5: Fitur Khusus (GPU Dedicated & 2-in-1) -->
                        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <div class="rounded-2xl border border-white/10 bg-black/40 p-4">
                                <label class="flex items-center gap-3 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        v-model="form.gpu_dedicated"
                                        class="h-5 w-5 rounded text-[#00EFA5] focus:ring-[#00EFA5] border-white/20 bg-black/50"
                                    />
                                    <div>
                                        <span class="text-sm font-bold text-white block">Kartu Grafis Dedicated (dGPU)</span>
                                        <span class="text-xs text-[#A4AEBB]">Centang jika laptop memiliki NVIDIA GeForce / AMD Radeon dedicated</span>
                                    </div>
                                </label>
                            </div>

                            <div class="rounded-2xl border border-white/10 bg-black/40 p-4">
                                <label class="flex items-center gap-3 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        v-model="form.tipe_2in1"
                                        class="h-5 w-5 rounded text-[#00EFA5] focus:ring-[#00EFA5] border-white/20 bg-black/50"
                                    />
                                    <div>
                                        <span class="text-sm font-bold text-white block">Tipe 2-in-1 / Touchscreen</span>
                                        <span class="text-xs text-[#A4AEBB]">Centang jika layar dapat dilipat 360° atau dilepas menjadi tablet</span>
                                    </div>
                                </label>
                            </div>
                        </div>

                        <!-- Row 6: Kondisi & Harga -->
                        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <div>
                                <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                    Kondisi Fisik Laptop <span class="text-rose-400">*</span>
                                </label>
                                <select
                                    v-model="form.kondisi"
                                    class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-3 text-sm text-white transition focus:border-[#00EFA5] focus:outline-none focus:ring-1 focus:ring-[#00EFA5]"
                                >
                                    <option value="Bekas - Mulus (90%-99%)" class="bg-[#0E1522]">Bekas - Mulus (90%-99%)</option>
                                    <option value="Bekas - Pemakaian Wajar" class="bg-[#0E1522]">Bekas - Pemakaian Wajar</option>
                                    <option value="Bekas - Ada Minus Ringan" class="bg-[#0E1522]">Bekas - Ada Minus Ringan</option>
                                </select>
                                <div v-if="form.errors.kondisi" class="mt-1.5 text-xs text-rose-400">
                                    {{ form.errors.kondisi }}
                                </div>
                            </div>

                            <div>
                                <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                    Harga Jual Laptop (Rp) <span class="text-rose-400">*</span>
                                </label>
                                <input
                                    type="number"
                                    v-model.number="form.harga"
                                    placeholder="Contoh: 4500000"
                                    min="100000"
                                    step="50000"
                                    class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-3 text-sm text-white placeholder-[#505D70] transition focus:border-[#00EFA5] focus:outline-none focus:ring-1 focus:ring-[#00EFA5]"
                                />
                                <div v-if="form.errors.harga" class="mt-1.5 text-xs text-rose-400">
                                    {{ form.errors.harga }}
                                </div>
                            </div>
                        </div>

                        <!-- Row 7: Nomor WhatsApp Penjual -->
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                Nomor WhatsApp Penjual (COD Kampus) <span class="text-rose-400">*</span>
                            </label>
                            <input
                                type="tel"
                                v-model="form.no_wa"
                                placeholder="Contoh: 081234567890 atau +6281234567890"
                                maxlength="20"
                                class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-3 text-sm text-white placeholder-[#505D70] transition focus:border-[#00EFA5] focus:outline-none focus:ring-1 focus:ring-[#00EFA5]"
                            />
                            <p class="mt-1.5 text-xs text-[#A4AEBB]">
                                Pembeli terverifikasi akan langsung menghubungi nomor WhatsApp ini untuk janjian COD di area kampus PNP.
                            </p>
                            <div v-if="form.errors.no_wa" class="mt-1.5 text-xs text-rose-400">
                                {{ form.errors.no_wa }}
                            </div>
                        </div>

                        <!-- Row 8: Deskripsi -->
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                Deskripsi Kelengkapan &amp; Catatan <span class="text-rose-400">*</span>
                            </label>
                            <textarea
                                v-model="form.deskripsi"
                                rows="4"
                                placeholder="Jelaskan riwayat pemakaian, kelengkapan (charger/tas/kotak), kesehatan baterai, serta minus fisik bila ada..."
                                class="w-full rounded-xl border border-white/10 bg-black/40 px-4 py-3 text-sm text-white placeholder-[#505D70] transition focus:border-[#00EFA5] focus:outline-none focus:ring-1 focus:ring-[#00EFA5]"
                            />
                            <div v-if="form.errors.deskripsi" class="mt-1.5 text-xs text-rose-400">
                                {{ form.errors.deskripsi }}
                            </div>
                        </div>

                        <!-- Row 9: Upload Foto Laptop (FR-30, max 5 foto, max 2MB) -->
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-[#A4AEBB] mb-2">
                                Foto Fisik Laptop (1 s/d 5 Foto) <span class="text-rose-400">*</span>
                            </label>

                            <div class="rounded-2xl border-2 border-dashed border-white/20 bg-black/30 p-6 text-center hover:border-[#00EFA5]/50 transition">
                                <input
                                    type="file"
                                    id="photo-input"
                                    multiple
                                    accept="image/jpeg,image/png,image/webp"
                                    @change="handlePhotoUpload"
                                    class="hidden"
                                />
                                <label for="photo-input" class="cursor-pointer flex flex-col items-center justify-center">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-10 w-10 text-[#00EFA5]/70 mb-3" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                    <span class="text-sm font-bold text-white hover:text-[#00EFA5] transition">
                                        Klik untuk memilih foto laptop
                                    </span>
                                    <span class="text-xs text-[#A4AEBB] mt-1">
                                        Format: JPG, PNG, atau WebP (Maksimal 2MB per foto, 1 s/d 5 gambar)
                                    </span>
                                </label>
                            </div>

                            <div v-if="photoError" class="mt-2 text-xs text-rose-400">
                                {{ photoError }}
                            </div>
                            <div v-if="form.errors.photos" class="mt-2 text-xs text-rose-400">
                                {{ form.errors.photos }}
                            </div>

                            <!-- Preview Thumbnails -->
                            <div v-if="photoPreviews.length > 0" class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-5">
                                <div
                                    v-for="(preview, idx) in photoPreviews"
                                    :key="idx"
                                    class="relative group aspect-square rounded-xl overflow-hidden border border-white/20 bg-black/60"
                                >
                                    <img :src="preview" alt="Preview foto laptop" class="w-full h-full object-cover" />
                                    <button
                                        type="button"
                                        @click="removePhoto(idx)"
                                        class="absolute top-1.5 right-1.5 h-6 w-6 rounded-full bg-rose-600/90 text-white text-xs flex items-center justify-center opacity-0 group-hover:opacity-100 transition shadow"
                                        title="Hapus foto"
                                    >
                                        ✕
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- SECTION 3: SYARAT & KETENTUAN (FR-27) -->
                    <div class="rounded-3xl border border-white/10 bg-[#0E1522]/90 p-6 sm:p-8 backdrop-blur-md shadow-2xl">
                        <div class="border-b border-white/5 pb-3 mb-4">
                            <h3 class="text-base font-bold text-white flex items-center gap-2">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-[#F18A38]" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                Syarat &amp; Ketentuan Sewa Lapak KLiK (FR-27)
                            </h3>
                        </div>

                        <div class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs text-amber-200 leading-relaxed mb-6">
                            <strong class="font-bold text-white block mb-1">Perhatian Khusus Kebijakan Moderasi:</strong>
                            Sesuai ketentuan PRD FR-27, Anda memahami bahwa <strong>sisa masa sewa lapak akan hangus dan tidak dapat dikembalikan (tanpa pengembalian dana)</strong> apabila lapak ditutup secara permanen oleh administrator akibat pelanggaran ketentuan yang tidak diperbaiki setelah batas waktu pengajuan banding terlewati maupun setelah pengajuan banding ketiga ditolak.
                        </div>

                        <ul class="text-xs text-[#A4AEBB] space-y-2 mb-6 list-disc list-inside">
                            <li>Setiap sewa lapak hanya berlaku untuk 1 listing laptop aktif sekaligus.</li>
                            <li>Batas waktu penyelesaian pembayaran transaksi adalah <strong>30 menit</strong> sejak checkout diajukan.</li>
                            <li>Transaksi pembayaran diproses melalui simulasi Midtrans Sandbox secara aman.</li>
                            <li>Pertemuan jual-beli (COD) wajib dilakukan di kawasan lingkungan kampus Politeknik Negeri Padang.</li>
                        </ul>

                        <label class="flex items-start gap-3 p-3 rounded-xl border border-white/10 bg-black/40 cursor-pointer hover:border-[#00EFA5]/40 transition">
                            <input
                                type="checkbox"
                                v-model="form.syarat_ketentuan"
                                class="mt-0.5 h-4 w-4 rounded text-[#00EFA5] focus:ring-[#00EFA5] border-white/20 bg-black/50"
                            />
                            <span class="text-xs font-semibold text-white">
                                Saya telah membaca, memahami, dan menyetujui seluruh Syarat &amp; Ketentuan Sewa Lapak KLiK di atas. <span class="text-rose-400">*</span>
                            </span>
                        </label>
                        <div v-if="form.errors.syarat_ketentuan" class="mt-2 text-xs text-rose-400">
                            {{ form.errors.syarat_ketentuan }}
                        </div>
                        <div v-if="form.errors.tc_version" class="mt-2 text-xs text-rose-400">
                            Syarat &amp; ketentuan telah diperbarui. Muat ulang halaman untuk menyetujui versi terbaru.
                        </div>
                    </div>

                    <!-- SUBMIT BUTTON -->
                    <div class="flex flex-col sm:flex-row items-center justify-between gap-4 pt-4">
                        <Link
                            href="/#sewa-lapak"
                            class="text-xs font-semibold text-[#A4AEBB] hover:text-white transition"
                        >
                            ← Kembali ke Pilihan Paket
                        </Link>

                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="w-full sm:w-auto inline-flex items-center justify-center gap-3 rounded-full bg-gradient-to-r from-[#0ff0c6] to-[#31d59c] px-10 py-4 text-sm font-extrabold text-[#04120e] shadow-[0_0_25px_rgba(15,240,198,0.35)] transition-all hover:scale-105 hover:brightness-110 disabled:opacity-50 disabled:cursor-not-allowed"
                        >
                            <svg v-if="form.processing" class="animate-spin h-4 w-4 text-[#04120e]" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z" />
                            </svg>
                            <span>Lanjut ke Pembayaran (Rp{{ computedPrice.toLocaleString('id-ID') }})</span>
                        </button>
                    </div>
                </form>
            </div>
        </main>

        <MarketplaceFooter />
    </div>
</template>
