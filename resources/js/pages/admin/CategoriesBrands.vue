<script setup lang="ts">
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import FlashAlert from '@/components/marketplace/FlashAlert.vue';

interface CategoryItem {
    id: number;
    nama: string;
    prioritas: number;
    kriteria: string | null;
    listings_count: number;
}

interface BrandItem {
    id: number;
    nama: string;
    listings_count: number;
}

interface Props {
    categories: CategoryItem[];
    brands: BrandItem[];
}

const props = defineProps<Props>();

// State Modal Kategori
const isCategoryModalOpen = ref(false);
const editingCategory = ref<CategoryItem | null>(null);
const categoryForm = useForm({
    nama: '',
    prioritas: 1,
    kriteria: '',
});

const openCreateCategory = () => {
    editingCategory.value = null;
    categoryForm.reset();
    isCategoryModalOpen.value = true;
};

const openEditCategory = (c: CategoryItem) => {
    editingCategory.value = c;
    categoryForm.nama = c.nama;
    categoryForm.prioritas = c.prioritas;
    categoryForm.kriteria = c.kriteria || '';
    isCategoryModalOpen.value = true;
};

const submitCategory = () => {
    if (editingCategory.value) {
        categoryForm.put(`/admin/kategori/${editingCategory.value.id}`, {
            onSuccess: () => (isCategoryModalOpen.value = false),
        });
    } else {
        categoryForm.post('/admin/kategori', {
            onSuccess: () => (isCategoryModalOpen.value = false),
        });
    }
};

const deleteCategory = (c: CategoryItem) => {
    if (c.listings_count > 0) {
        alert('Kategori tidak dapat dihapus karena masih digunakan oleh listing laptop.');
        return;
    }
    if (confirm(`Yakin ingin menghapus kategori "${c.nama}"?`)) {
        router.delete(`/admin/kategori/${c.id}`);
    }
};

// State Modal Merek
const isBrandModalOpen = ref(false);
const editingBrand = ref<BrandItem | null>(null);
const brandForm = useForm({
    nama: '',
});

const openCreateBrand = () => {
    editingBrand.value = null;
    brandForm.reset();
    isBrandModalOpen.value = true;
};

const openEditBrand = (b: BrandItem) => {
    editingBrand.value = b;
    brandForm.nama = b.nama;
    isBrandModalOpen.value = true;
};

const submitBrand = () => {
    if (editingBrand.value) {
        brandForm.put(`/admin/merek/${editingBrand.value.id}`, {
            onSuccess: () => (isBrandModalOpen.value = false),
        });
    } else {
        brandForm.post('/admin/merek', {
            onSuccess: () => (isBrandModalOpen.value = false),
        });
    }
};

const deleteBrand = (b: BrandItem) => {
    if (b.listings_count > 0) {
        alert('Merek tidak dapat dihapus karena masih digunakan oleh listing laptop.');
        return;
    }
    if (confirm(`Yakin ingin menghapus merek "${b.nama}"?`)) {
        router.delete(`/admin/merek/${b.id}`);
    }
};
</script>

<template>
    <Head title="Admin - Kategori & Merek KLiK" />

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
                    <Link href="/admin/transaksi" class="flex items-center gap-3 px-4 py-2.5 rounded-xl text-xs font-semibold text-[#A7B1C0] hover:text-white hover:bg-white/5 transition">
                        Transaksi (FR-64)
                    </Link>
                    <Link href="/admin/paket" class="flex items-center gap-3 px-4 py-2.5 rounded-xl text-xs font-semibold text-[#A7B1C0] hover:text-white hover:bg-white/5 transition">
                        Kelola Paket (FR-63)
                    </Link>
                    <Link href="/admin/kategori-merek" class="flex items-center gap-3 px-4 py-2.5 rounded-xl text-xs font-bold bg-[#00EFA5]/15 text-[#00EFA5] border border-[#00EFA5]/30">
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
            <div class="max-w-6xl mx-auto space-y-10">
                <FlashAlert />

                <!-- Section Kategori -->
                <div>
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h2 class="text-xl font-bold text-white">Kelola Kategori Laptop</h2>
                            <p class="text-xs text-[#A7B1C0]">Kategori digunakan pembeli untuk memfilter laptop berdasarkan kebutuhan.</p>
                        </div>
                        <button type="button" @click="openCreateCategory" class="rounded-xl bg-[#00EFA5] px-4 py-2 text-xs font-bold text-[#0B1019]">
                            + Tambah Kategori
                        </button>
                    </div>

                    <div class="rounded-3xl border border-[#293443] bg-[#141D2A] overflow-hidden">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-[#0B1019] text-[#A7B1C0] uppercase text-[10px] tracking-wider border-b border-[#293443]">
                                <tr>
                                    <th class="p-4">Prioritas</th>
                                    <th class="p-4">Nama Kategori</th>
                                    <th class="p-4">Kriteria</th>
                                    <th class="p-4">Listing Terpakai</th>
                                    <th class="p-4 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[#293443]">
                                <tr v-for="c in categories" :key="c.id" class="hover:bg-white/5">
                                    <td class="p-4 font-mono text-white">{{ c.prioritas }}</td>
                                    <td class="p-4 font-bold text-white">{{ c.nama }}</td>
                                    <td class="p-4 text-[#A7B1C0] max-w-sm truncate">{{ c.kriteria || '-' }}</td>
                                    <td class="p-4">
                                        <span class="rounded bg-white/10 px-2 py-0.5 text-[10px] font-bold text-white">
                                            {{ c.listings_count }} listing
                                        </span>
                                    </td>
                                    <td class="p-4 text-right space-x-2">
                                        <button type="button" @click="openEditCategory(c)" class="text-[#00EFA5] hover:underline">Edit</button>
                                        <button
                                            type="button"
                                            @click="deleteCategory(c)"
                                            :disabled="c.listings_count > 0"
                                            class="text-red-400 hover:underline disabled:opacity-30 disabled:cursor-not-allowed"
                                        >
                                            Hapus
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Section Merek -->
                <div>
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h2 class="text-xl font-bold text-white">Kelola Merek / Brand Laptop</h2>
                            <p class="text-xs text-[#A7B1C0]">Daftar merek laptop yang tersedia pada form pasang listing.</p>
                        </div>
                        <button type="button" @click="openCreateBrand" class="rounded-xl bg-[#00EFA5] px-4 py-2 text-xs font-bold text-[#0B1019]">
                            + Tambah Merek
                        </button>
                    </div>

                    <div class="rounded-3xl border border-[#293443] bg-[#141D2A] overflow-hidden">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-[#0B1019] text-[#A7B1C0] uppercase text-[10px] tracking-wider border-b border-[#293443]">
                                <tr>
                                    <th class="p-4">ID</th>
                                    <th class="p-4">Nama Merek</th>
                                    <th class="p-4">Listing Terpakai</th>
                                    <th class="p-4 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[#293443]">
                                <tr v-for="b in brands" :key="b.id" class="hover:bg-white/5">
                                    <td class="p-4 font-mono text-[#A7B1C0]">#{{ b.id }}</td>
                                    <td class="p-4 font-bold text-white">{{ b.nama }}</td>
                                    <td class="p-4">
                                        <span class="rounded bg-white/10 px-2 py-0.5 text-[10px] font-bold text-white">
                                            {{ b.listings_count }} listing
                                        </span>
                                    </td>
                                    <td class="p-4 text-right space-x-2">
                                        <button type="button" @click="openEditBrand(b)" class="text-[#00EFA5] hover:underline">Edit</button>
                                        <button
                                            type="button"
                                            @click="deleteBrand(b)"
                                            :disabled="b.listings_count > 0"
                                            class="text-red-400 hover:underline disabled:opacity-30 disabled:cursor-not-allowed"
                                        >
                                            Hapus
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </main>

        <!-- Category Modal -->
        <div v-if="isCategoryModalOpen" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm">
            <div class="w-full max-w-md rounded-3xl border border-[#293443] bg-[#141D2A] p-6 shadow-2xl">
                <div class="flex items-center justify-between border-b border-white/10 pb-4 mb-4">
                    <h3 class="text-base font-bold text-white">{{ editingCategory ? 'Edit Kategori' : 'Tambah Kategori Baru' }}</h3>
                    <button type="button" @click="isCategoryModalOpen = false" class="text-white/60 hover:text-white">&times;</button>
                </div>
                <form @submit.prevent="submitCategory" class="space-y-4">
                    <div>
                        <label class="block text-xs text-[#A7B1C0] mb-1">Nama Kategori</label>
                        <input v-model="categoryForm.nama" type="text" class="w-full rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs text-white" required />
                    </div>
                    <div>
                        <label class="block text-xs text-[#A7B1C0] mb-1">Prioritas Tampilan</label>
                        <input v-model.number="categoryForm.prioritas" type="number" min="1" class="w-full rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs text-white" required />
                    </div>
                    <div>
                        <label class="block text-xs text-[#A7B1C0] mb-1">Kriteria</label>
                        <textarea v-model="categoryForm.kriteria" rows="2" class="w-full rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs text-white"></textarea>
                    </div>
                    <div class="flex justify-end gap-3 pt-4 border-t border-white/10">
                        <button type="button" @click="isCategoryModalOpen = false" class="rounded-xl px-4 py-2 text-xs text-white hover:bg-white/5">Batal</button>
                        <button type="submit" :disabled="categoryForm.processing" class="rounded-xl bg-[#00EFA5] px-5 py-2 text-xs font-bold text-[#0B1019]">Simpan</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Brand Modal -->
        <div v-if="isBrandModalOpen" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm">
            <div class="w-full max-w-md rounded-3xl border border-[#293443] bg-[#141D2A] p-6 shadow-2xl">
                <div class="flex items-center justify-between border-b border-white/10 pb-4 mb-4">
                    <h3 class="text-base font-bold text-white">{{ editingBrand ? 'Edit Merek' : 'Tambah Merek Baru' }}</h3>
                    <button type="button" @click="isBrandModalOpen = false" class="text-white/60 hover:text-white">&times;</button>
                </div>
                <form @submit.prevent="submitBrand" class="space-y-4">
                    <div>
                        <label class="block text-xs text-[#A7B1C0] mb-1">Nama Merek / Brand</label>
                        <input v-model="brandForm.nama" type="text" class="w-full rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs text-white" required />
                    </div>
                    <div class="flex justify-end gap-3 pt-4 border-t border-white/10">
                        <button type="button" @click="isBrandModalOpen = false" class="rounded-xl px-4 py-2 text-xs text-white hover:bg-white/5">Batal</button>
                        <button type="submit" :disabled="brandForm.processing" class="rounded-xl bg-[#00EFA5] px-5 py-2 text-xs font-bold text-[#0B1019]">Simpan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
