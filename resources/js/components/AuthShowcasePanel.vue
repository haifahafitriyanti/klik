<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Check } from '@lucide/vue';
import { home } from '@/routes';

const highlights = [
    'Akun terverifikasi oleh admin',
    'COD di lingkungan kampus',
    'Pilihan laptop sesuai kebutuhan',
];
</script>

<template>
    <div
        class="relative hidden flex-col justify-between gap-4 overflow-hidden bg-[#0B0F14] px-8 py-6 lg:sticky lg:top-0 lg:flex lg:h-screen lg:px-10 lg:py-7 xl:px-12 xl:py-8 [@media(max-height:760px)]:gap-2.5 [@media(max-height:760px)]:py-5"
    >
        <!-- Ambient Gradient Background (Amber kanan atas, Teal kiri bawah) -->
        <div
            class="pointer-events-none absolute -top-24 -right-24 h-[460px] w-[460px] rounded-full bg-[#9A5218]/45 blur-[130px]"
        />
        <div
            class="pointer-events-none absolute top-1/3 right-0 h-[360px] w-[320px] rounded-full bg-[#7A3E10]/35 blur-[120px]"
        />
        <div
            class="pointer-events-none absolute -bottom-24 -left-24 h-[480px] w-[480px] rounded-full bg-[#115E46]/55 blur-[130px]"
        />
        <div
            class="pointer-events-none absolute bottom-1/4 -left-16 h-[320px] w-[320px] rounded-full bg-[#0D4A38]/45 blur-[110px]"
        />

        <!-- Bagian Atas: Logo & Headline -->
        <div
            class="relative z-10 shrink-0 space-y-4 xl:space-y-5 [@media(max-height:760px)]:space-y-2.5"
        >
            <!-- Logo KLiK -->
            <Link
                :href="home()"
                class="inline-flex items-center focus-visible:outline-none"
            >
                <img
                    src="/images/logo-klik.png"
                    alt="KLiK"
                    class="-ml-7 h-12 w-auto object-contain xl:-ml-8 xl:h-14"
                />
            </Link>

            <div class="space-y-2">
                <h2
                    class="text-2xl leading-[1.15] font-extrabold tracking-tight text-white lg:text-3xl xl:text-[36px]"
                >
                    Laptop Berkualitas
                    <span class="block text-[#68E39A]">
                        Harga Mahasiswa
                    </span>
                </h2>
                <p class="text-sm text-[#9CA3AF]">
                    Marketplace laptop bekas untuk komunitas PNP
                </p>
            </div>
        </div>

        <!-- Bagian Tengah: Gambar Laptop -->
        <div
            class="relative z-10 flex min-h-0 flex-1 items-center justify-center"
        >
            <img
                src="/images/register-laptop.png"
                alt="Laptop bekas berkualitas di KLiK"
                class="h-full max-h-full w-full max-w-[680px] object-contain drop-shadow-[0_24px_38px_rgba(0,0,0,0.65)]"
            />
        </div>

        <!-- Bagian Bawah: Daftar Keunggulan -->
        <ul
            class="relative z-10 mb-3 shrink-0 space-y-2.5 xl:mb-5 [@media(max-height:760px)]:mb-1 [@media(max-height:760px)]:space-y-2"
        >
            <li
                v-for="item in highlights"
                :key="item"
                class="flex items-center gap-3 text-sm text-[#D1D5DB]"
            >
                <span
                    class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-[#68E39A] text-[#0B0F14]"
                >
                    <Check class="h-3 w-3 stroke-[3]" />
                </span>
                <span>{{ item }}</span>
            </li>
        </ul>
    </div>
</template>
