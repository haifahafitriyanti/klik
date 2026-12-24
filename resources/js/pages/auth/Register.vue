<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import AuthShowcasePanel from '@/components/AuthShowcasePanel.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { home, login } from '@/routes';
import { store } from '@/routes/register';

const statusMahasiswa = ref<'aktif' | 'alumni'>('aktif');
const agreeKtm = ref(false);
</script>

<template>
    <Head title="Daftar Akun - KLiK Marketplace Laptop Mahasiswa PNP" />

    <div
        class="min-h-screen w-full bg-[#0E1117] text-[#F7F9FB] antialiased selection:bg-[#68E39A] selection:text-[#0B0F14]"
    >
        <div class="grid min-h-screen w-full grid-cols-1 lg:grid-cols-2">
            <!-- Sisi Kiri: Branding, Headline, Showcase Laptop, & Keunggulan -->
            <AuthShowcasePanel />

            <!-- Sisi Kanan: Form Registrasi -->
            <div
                class="flex min-h-screen flex-col items-center justify-center bg-[#0E1117] px-5 py-6 sm:px-10 lg:px-12 xl:px-16"
            >
                <!-- Header Mobile (hanya tampil di layar kecil) -->
                <div
                    class="mb-6 flex w-full max-w-[440px] items-center justify-between lg:hidden"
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
                    <div class="mb-5 space-y-1">
                        <h1
                            class="text-2xl font-bold tracking-tight text-white sm:text-[26px]"
                        >
                            Buat akun KLiK
                        </h1>
                        <p class="text-sm text-[#9CA3AF]">
                            Daftarkan akunmu untuk mulai jual beli laptop di
                            KLiK.
                        </p>
                    </div>

                    <!-- Form Registrasi -->
                    <Form
                        v-bind="store.form()"
                        :reset-on-success="['password', 'password_confirmation']"
                        v-slot="{ errors, processing }"
                        class="flex flex-col gap-3.5"
                    >
                        <!-- 1. NIM -->
                        <div class="grid gap-1">
                            <Label
                                for="nim"
                                class="text-xs font-medium text-[#E5E7EB]"
                            >
                                NIM
                            </Label>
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
                                placeholder="Masukkan NIM"
                                data-test="register-nim-input"
                                class="h-10 rounded-lg border-[#2B313C] bg-[#181D26] px-3.5 text-sm text-white placeholder:text-[#6B7280] focus-visible:border-[#68E39A] focus-visible:ring-1 focus-visible:ring-[#68E39A]"
                            />
                            <p class="text-[11px] leading-tight text-[#6B7280]">
                                10 digit angka sesuai KTM
                            </p>
                            <InputError :message="errors.nim" />
                        </div>

                        <!-- 2. Nama lengkap -->
                        <div class="grid gap-1">
                            <Label
                                for="name"
                                class="text-xs font-medium text-[#E5E7EB]"
                            >
                                Nama lengkap
                            </Label>
                            <Input
                                id="name"
                                type="text"
                                name="name"
                                required
                                :tabindex="2"
                                autocomplete="name"
                                placeholder="Masukkan nama lengkap"
                                data-test="register-name-input"
                                class="h-10 rounded-lg border-[#2B313C] bg-[#181D26] px-3.5 text-sm text-white placeholder:text-[#6B7280] focus-visible:border-[#68E39A] focus-visible:ring-1 focus-visible:ring-[#68E39A]"
                            />
                            <InputError :message="errors.name" />
                        </div>

                        <!-- 3. Status di PNP -->
                        <div class="grid gap-1">
                            <Label class="text-xs font-medium text-[#E5E7EB]">
                                Status di PNP
                            </Label>
                            <div class="grid grid-cols-2 gap-3">
                                <label
                                    class="flex h-10 cursor-pointer items-center gap-2.5 rounded-lg border px-3.5 transition-colors"
                                    :class="
                                        statusMahasiswa === 'aktif'
                                            ? 'border-[#68E39A] bg-[#14221E] text-white'
                                            : 'border-[#2B313C] bg-[#181D26] text-[#D1D5DB] hover:border-[#3B4252]'
                                    "
                                >
                                    <input
                                        v-model="statusMahasiswa"
                                        type="radio"
                                        name="status_mahasiswa"
                                        value="aktif"
                                        :tabindex="3"
                                        class="sr-only"
                                    />
                                    <span
                                        class="flex h-4 w-4 shrink-0 items-center justify-center rounded-full border transition-colors"
                                        :class="
                                            statusMahasiswa === 'aktif'
                                                ? 'border-[#68E39A]'
                                                : 'border-[#6B7280]'
                                        "
                                    >
                                        <span
                                            v-if="statusMahasiswa === 'aktif'"
                                            class="h-2 w-2 rounded-full bg-[#68E39A]"
                                        />
                                    </span>
                                    <span class="text-xs font-medium">
                                        Mahasiswa Aktif
                                    </span>
                                </label>

                                <label
                                    class="flex h-10 cursor-pointer items-center gap-2.5 rounded-lg border px-3.5 transition-colors"
                                    :class="
                                        statusMahasiswa === 'alumni'
                                            ? 'border-[#68E39A] bg-[#14221E] text-white'
                                            : 'border-[#2B313C] bg-[#181D26] text-[#D1D5DB] hover:border-[#3B4252]'
                                    "
                                >
                                    <input
                                        v-model="statusMahasiswa"
                                        type="radio"
                                        name="status_mahasiswa"
                                        value="alumni"
                                        :tabindex="3"
                                        class="sr-only"
                                    />
                                    <span
                                        class="flex h-4 w-4 shrink-0 items-center justify-center rounded-full border transition-colors"
                                        :class="
                                            statusMahasiswa === 'alumni'
                                                ? 'border-[#68E39A]'
                                                : 'border-[#6B7280]'
                                        "
                                    >
                                        <span
                                            v-if="statusMahasiswa === 'alumni'"
                                            class="h-2 w-2 rounded-full bg-[#68E39A]"
                                        />
                                    </span>
                                    <span class="text-xs font-medium">
                                        Alumni PNP
                                    </span>
                                </label>
                            </div>
                            <InputError :message="errors.status_mahasiswa" />
                        </div>

                        <!-- 4. Alamat email -->
                        <div class="grid gap-1">
                            <Label
                                for="email"
                                class="text-xs font-medium text-[#E5E7EB]"
                            >
                                Alamat email
                            </Label>
                            <Input
                                id="email"
                                type="email"
                                name="email"
                                :tabindex="4"
                                autocomplete="email"
                                placeholder="nama@email.com"
                                data-test="register-email-input"
                                class="h-10 rounded-lg border-[#2B313C] bg-[#181D26] px-3.5 text-sm text-white placeholder:text-[#6B7280] focus-visible:border-[#68E39A] focus-visible:ring-1 focus-visible:ring-[#68E39A]"
                            />
                            <InputError :message="errors.email" />
                        </div>

                        <!-- 5. Kata sandi & Konfirmasi kata sandi (2 kolom) -->
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div class="grid gap-1">
                                <Label
                                    for="password"
                                    class="text-xs font-medium text-[#E5E7EB]"
                                >
                                    Kata sandi
                                </Label>
                                <PasswordInput
                                    id="password"
                                    name="password"
                                    required
                                    :tabindex="5"
                                    autocomplete="new-password"
                                    placeholder="Masukkan kata sandi"
                                    data-test="register-password-input"
                                    class="h-10 rounded-lg border-[#2B313C] bg-[#181D26] px-3.5 text-sm text-white placeholder:text-[#6B7280] focus-visible:border-[#68E39A] focus-visible:ring-1 focus-visible:ring-[#68E39A]"
                                />
                                <InputError :message="errors.password" />
                            </div>

                            <div class="grid gap-1">
                                <Label
                                    for="password_confirmation"
                                    class="text-xs font-medium text-[#E5E7EB]"
                                >
                                    Konfirmasi kata sandi
                                </Label>
                                <PasswordInput
                                    id="password_confirmation"
                                    name="password_confirmation"
                                    required
                                    :tabindex="6"
                                    autocomplete="new-password"
                                    placeholder="Ulangi kata sandi"
                                    data-test="register-password-confirmation-input"
                                    class="h-10 rounded-lg border-[#2B313C] bg-[#181D26] px-3.5 text-sm text-white placeholder:text-[#6B7280] focus-visible:border-[#68E39A] focus-visible:ring-1 focus-visible:ring-[#68E39A]"
                                />
                                <InputError
                                    :message="errors.password_confirmation"
                                />
                            </div>
                        </div>

                        <!-- 6. Persetujuan KTM -->
                        <Label
                            for="agree_ktm"
                            class="inline-flex cursor-pointer items-center gap-2.5 text-xs font-normal text-[#9CA3AF]"
                        >
                            <Checkbox
                                id="agree_ktm"
                                v-model="agreeKtm"
                                required
                                :tabindex="7"
                                class="border-[#3B4252] bg-[#181D26] data-[state=checked]:border-[#71E8AD] data-[state=checked]:bg-[#71E8AD] data-[state=checked]:text-[#0B0F14]"
                            />
                            <span>
                                Saya menyetujui penggunaan KTM untuk keperluan
                                verifikasi akun.
                            </span>
                        </Label>

                        <!-- 7. Tombol Submit -->
                        <Button
                            type="submit"
                            class="mt-1 flex h-10 w-full cursor-pointer items-center justify-center gap-2 rounded-lg bg-[#68E39A] text-sm font-semibold text-[#0B0F14] transition-colors hover:bg-[#57D98E] disabled:cursor-not-allowed disabled:opacity-50"
                            :tabindex="8"
                            :disabled="processing"
                            data-test="register-submit-button"
                        >
                            <Spinner v-if="processing" />
                            Daftar sekarang
                        </Button>
                    </Form>

                    <!-- Link Masuk -->
                    <p class="mt-4 text-center text-xs text-[#9CA3AF]">
                        Sudah punya akun?
                        <Link
                            :href="login()"
                            class="ml-1 font-medium text-[#68E39A] transition-colors hover:underline"
                        >
                            Masuk
                        </Link>
                    </p>
                </div>
            </div>
        </div>
    </div>
</template>
