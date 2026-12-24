<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { Lock, User } from '@lucide/vue';
import AuthShowcasePanel from '@/components/AuthShowcasePanel.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { home, register } from '@/routes';
import { store } from '@/routes/login';
import { request } from '@/routes/password';

defineProps<{
    status?: string;
    canResetPassword: boolean;
}>();
</script>

<template>
    <Head title="Masuk - KLiK Marketplace Laptop Mahasiswa PNP" />

    <div
        class="min-h-screen w-full bg-[#0E1117] text-[#F7F9FB] antialiased selection:bg-[#71E8AD] selection:text-[#0B0F14]"
    >
        <div class="grid min-h-screen w-full grid-cols-1 lg:grid-cols-2">
            <!-- Sisi Kiri: Panel Autentikasi Bersama KLiK -->
            <AuthShowcasePanel />

            <!-- Sisi Kanan: Form Login -->
            <div
                class="flex min-h-screen flex-col items-center justify-center bg-[#0E1117] px-5 py-6 sm:px-10 lg:px-12 xl:px-16"
            >
                <!-- Header Mobile -->
                <div
                    class="mb-8 flex w-full max-w-[440px] items-center justify-between lg:hidden"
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
                        class="text-xs text-[#9CA3AF] transition-colors hover:text-white"
                    >
                        &larr; Beranda
                    </Link>
                </div>

                <div class="w-full max-w-[440px]">
                    <!-- Judul & Subjudul -->
                    <div class="mb-7 space-y-1.5">
                        <h1
                            class="text-2xl font-bold tracking-tight text-white sm:text-[28px]"
                        >
                            Selamat Datang di KLiK
                        </h1>
                        <p class="text-sm text-[#9CA3AF]">
                            Masuk untuk mencari laptop siap pakai
                        </p>
                    </div>

                    <!-- Flash Status Message jika ada -->
                    <div
                        v-if="status"
                        class="mb-5 rounded-xl border border-[#71E8AD]/30 bg-[#71E8AD]/10 p-3 text-center text-xs font-semibold text-[#71E8AD]"
                    >
                        {{ status }}
                    </div>

                    <!-- Form Login -->
                    <Form
                        v-bind="store.form()"
                        :reset-on-success="['password']"
                        v-slot="{ errors, processing }"
                        class="flex flex-col gap-4"
                    >
                        <!-- 1. Nomor Induk Mahasiswa (NIM) -->
                        <div class="grid gap-1.5">
                            <Label
                                for="nim"
                                class="text-xs font-medium text-[#E5E7EB]"
                            >
                                Nomor Induk Mahasiswa (NIM)
                            </Label>
                            <div class="relative">
                                <User
                                    class="pointer-events-none absolute top-1/2 left-3.5 h-4 w-4 -translate-y-1/2 text-[#6B7280]"
                                />
                                <Input
                                    id="nim"
                                    type="text"
                                    name="nim"
                                    inputmode="numeric"
                                    pattern="[0-9]{10}"
                                    maxlength="10"
                                    required
                                    v-focus
                                    :tabindex="1"
                                    autocomplete="username"
                                    placeholder="Masukkan 10 digit NIM"
                                    data-test="nim-input"
                                    class="h-11 rounded-lg border-[#2B313C] bg-[#181D26] pr-3.5 pl-10 text-sm text-white placeholder:text-[#6B7280] focus-visible:border-[#71E8AD] focus-visible:ring-1 focus-visible:ring-[#71E8AD]"
                                />
                            </div>
                            <InputError :message="errors.nim" />
                        </div>

                        <!-- 2. Password -->
                        <div class="grid gap-1.5">
                            <Label
                                for="password"
                                class="text-xs font-medium text-[#E5E7EB]"
                            >
                                Password
                            </Label>
                            <div class="relative">
                                <Lock
                                    class="pointer-events-none absolute top-1/2 left-3.5 z-10 h-4 w-4 -translate-y-1/2 text-[#6B7280]"
                                />
                                <PasswordInput
                                    id="password"
                                    name="password"
                                    required
                                    :tabindex="2"
                                    autocomplete="current-password"
                                    placeholder="••••••••"
                                    data-test="password-input"
                                    class="h-11 rounded-lg border-[#2B313C] bg-[#181D26] pr-10 pl-10 text-sm text-white placeholder:text-[#6B7280] focus-visible:border-[#71E8AD] focus-visible:ring-1 focus-visible:ring-[#71E8AD]"
                                />
                            </div>
                            <InputError :message="errors.password" />
                        </div>

                        <!-- 3. Ingat saya & Lupa Password -->
                        <div class="space-y-2 pt-0.5">
                            <Label
                                for="remember"
                                class="inline-flex cursor-pointer items-center gap-2.5 text-xs text-[#9CA3AF]"
                            >
                                <Checkbox
                                    id="remember"
                                    name="remember"
                                    :tabindex="3"
                                    class="border-[#3B4252] bg-[#181D26] data-[state=checked]:border-[#71E8AD] data-[state=checked]:bg-[#71E8AD] data-[state=checked]:text-[#0B0F14]"
                                />
                                <span>Ingat saya</span>
                            </Label>

                            <div
                                v-if="canResetPassword"
                                class="flex justify-end"
                            >
                                <Link
                                    :href="request()"
                                    class="text-xs font-medium text-[#71E8AD] transition-colors hover:underline"
                                    :tabindex="5"
                                >
                                    Lupa Password?
                                </Link>
                            </div>
                        </div>

                        <!-- 4. Tombol Masuk -->
                        <Button
                            type="submit"
                            class="mt-1 flex h-12 w-full cursor-pointer items-center justify-center gap-2 rounded-lg bg-[#71E8AD] text-sm font-semibold text-[#0B0F14] transition-colors hover:bg-[#5FD99D] disabled:cursor-not-allowed disabled:opacity-50"
                            :tabindex="4"
                            :disabled="processing"
                            data-test="login-button"
                        >
                            <Spinner v-if="processing" />
                            Masuk
                        </Button>
                    </Form>

                    <!-- Link Daftar -->
                    <p class="mt-6 text-center text-xs text-[#9CA3AF]">
                        Belum punya akun?
                        <Link
                            :href="register()"
                            class="ml-1 font-medium text-[#71E8AD] transition-colors hover:underline"
                        >
                            Daftar sekarang
                        </Link>
                    </p>
                </div>
            </div>
        </div>
    </div>
</template>
