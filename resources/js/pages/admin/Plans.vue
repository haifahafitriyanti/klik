<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import FlashAlert from '@/components/marketplace/FlashAlert.vue';

interface PlanItem {
    id: number;
    nama: string;
    is_custom: boolean;
    durasi_hari: number;
    harga: number;
    harga_per_minggu: number | null;
    is_active: boolean;
}

interface Props {
    plans: PlanItem[];
}

const props = defineProps<Props>();

const editingPlan = ref<PlanItem | null>(null);
const isModalOpen = ref(false);

const form = useForm({
    nama: '',
    harga: 0,
    durasi_hari: 0,
    harga_per_minggu: null as number | null,
    is_active: true,
});

const openEditModal = (p: PlanItem) => {
    editingPlan.value = p;
    form.nama = p.nama;
    form.harga = p.harga;
    form.durasi_hari = p.durasi_hari;
    form.harga_per_minggu = p.harga_per_minggu;
    form.is_active = !!p.is_active;
    isModalOpen.value = true;
};

const handleUpdate = () => {
    if (!editingPlan.value) return;
    form.put(`/admin/paket/${editingPlan.value.id}`, {
        onSuccess: () => {
            isModalOpen.value = false;
            editingPlan.value = null;
        },
    });
};
</script>

<template>
    <Head title="Admin - Kelola Paket Sewa" />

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
                    <Link href="/admin/paket" class="flex items-center gap-3 px-4 py-2.5 rounded-xl text-xs font-bold bg-[#00EFA5]/15 text-[#00EFA5] border border-[#00EFA5]/30">
                        Kelola Paket (FR-63)
                    </Link>
                    <Link href="/admin/kategori-merek" class="flex items-center gap-3 px-4 py-2.5 rounded-xl text-xs font-semibold text-[#A7B1C0] hover:text-white hover:bg-white/5 transition">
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
            <div class="max-w-5xl mx-auto">
                <FlashAlert />

                <div class="mb-8">
                    <h1 class="text-2xl font-extrabold text-white">Kelola Paket Sewa Lapak (FR-63)</h1>
                    <p class="text-xs text-[#A7B1C0] mt-1">
                        Atur harga, durasi, dan status aktif paket sewa lapak. Perubahan harga tidak akan memengaruhi transaksi atau lapak lama.
                    </p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                    <div
                        v-for="p in plans"
                        :key="p.id"
                        class="rounded-3xl border border-[#293443] bg-[#141D2A] p-6 flex flex-col justify-between"
                    >
                        <div>
                            <div class="flex items-center justify-between mb-4">
                                <h3 class="text-lg font-bold text-white">{{ p.nama }}</h3>
                                <span
                                    class="rounded-full px-2.5 py-0.5 text-[10px] font-extrabold uppercase"
                                    :class="p.is_active ? 'bg-[#00EFA5]/10 text-[#00EFA5] border border-[#00EFA5]/30' : 'bg-red-500/10 text-red-300 border border-red-500/30'"
                                >
                                    {{ p.is_active ? 'Aktif' : 'Nonaktif' }}
                                </span>
                            </div>

                            <p class="text-2xl font-black text-[#00EFA5] font-mono mb-2">
                                {{ p.is_custom ? `Rp${(p.harga_per_minggu || 4000).toLocaleString('id-ID')}/minggu` : `Rp${p.harga.toLocaleString('id-ID')}` }}
                            </p>
                            <p class="text-xs text-[#A7B1C0] mb-6">
                                {{ p.is_custom ? 'Durasi fleksibel (1-52 minggu)' : `Durasi sewa: ${p.durasi_hari} Hari` }}
                            </p>
                        </div>

                        <button
                            type="button"
                            @click="openEditModal(p)"
                            class="w-full rounded-xl border border-white/20 bg-white/5 py-2.5 text-xs font-bold text-white hover:bg-white/10 transition"
                        >
                            Edit Konfigurasi Paket
                        </button>
                    </div>
                </div>
            </div>
        </main>

        <!-- Edit Modal -->
        <div v-if="isModalOpen" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm">
            <div class="w-full max-w-md rounded-3xl border border-[#293443] bg-[#141D2A] p-6 shadow-2xl">
                <div class="flex items-center justify-between border-b border-white/10 pb-4 mb-4">
                    <h3 class="text-base font-bold text-white">Edit Paket: {{ editingPlan?.nama }}</h3>
                    <button type="button" @click="isModalOpen = false" class="text-white/60 hover:text-white">&times;</button>
                </div>

                <form @submit.prevent="handleUpdate" class="space-y-4">
                    <div>
                        <label class="block text-xs text-[#A7B1C0] mb-1">Nama Paket</label>
                        <input v-model="form.nama" type="text" class="w-full rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs text-white" required />
                    </div>

                    <div v-if="!editingPlan?.is_custom">
                        <label class="block text-xs text-[#A7B1C0] mb-1">Harga Tetap (Rp)</label>
                        <input v-model.number="form.harga" type="number" min="0" class="w-full rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs text-white" required />
                    </div>

                    <div v-if="!editingPlan?.is_custom">
                        <label class="block text-xs text-[#A7B1C0] mb-1">Durasi (Hari)</label>
                        <input v-model.number="form.durasi_hari" type="number" min="1" class="w-full rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs text-white" required />
                    </div>

                    <div v-if="editingPlan?.is_custom">
                        <label class="block text-xs text-[#A7B1C0] mb-1">Harga per Minggu (Rp)</label>
                        <input v-model.number="form.harga_per_minggu" type="number" min="0" class="w-full rounded-xl border border-[#293443] bg-[#0B1019] px-4 py-2 text-xs text-white" required />
                    </div>

                    <div class="flex items-center gap-2 pt-2">
                        <input v-model="form.is_active" type="checkbox" id="plan_active" class="rounded border-[#293443] bg-[#0B1019] text-[#00EFA5]" />
                        <label for="plan_active" class="text-xs text-white">Paket Aktif & Tayang di Pilihan Sewa</label>
                    </div>

                    <div class="flex justify-end gap-3 pt-4 border-t border-white/10">
                        <button type="button" @click="isModalOpen = false" class="rounded-xl px-4 py-2 text-xs text-white hover:bg-white/5">Batal</button>
                        <button type="submit" :disabled="form.processing" class="rounded-xl bg-[#00EFA5] px-5 py-2 text-xs font-bold text-[#0B1019]">Simpan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
