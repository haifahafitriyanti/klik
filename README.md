<div align="center">

# KLiK - Marketplace Laptop Bekas Internal Kampus

**Platform jual-beli laptop bekas terstruktur khusus mahasiswa Politeknik Negeri Padang (PNP) dengan verifikasi NIM & KTM, sistem sewa lapak prabayar via Midtrans, dan transaksi COD di lingkungan kampus.**

[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net/)
[![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white)](https://laravel.com/)
[![Inertia.js](https://img.shields.io/badge/Inertia.js-v3-9553E9?style=flat-square&logo=inertia&logoColor=white)](https://inertiajs.com/)
[![Vue.js](https://img.shields.io/badge/Vue.js-3.5-4FC08D?style=flat-square&logo=vuedotjs&logoColor=white)](https://vuejs.org/)
[![TypeScript](https://img.shields.io/badge/TypeScript-5-3178C6?style=flat-square&logo=typescript&logoColor=white)](https://www.typescriptlang.org/)
[![Tailwind CSS](https://img.shields.io/badge/Tailwind_CSS-v4-06B6D4?style=flat-square&logo=tailwindcss&logoColor=white)](https://tailwindcss.com/)
[![Midtrans](https://img.shields.io/badge/Midtrans-Snap_Sandbox-002855?style=flat-square)](https://midtrans.com/)
[![Pest](https://img.shields.io/badge/Pest-v5-F28D1A?style=flat-square)](https://pestphp.com/)

</div>

---

## Tentang Proyek

Jual-beli laptop bekas antarmahasiswa selama ini banyak dilakukan melalui pesan siaran di grup WhatsApp. Cara tersebut membuat postingan cepat tenggelam oleh obrolan lain, spesifikasi dan harga tidak terstruktur, status ketersediaan barang tidak jelas, serta minim verifikasi identitas penjual.

**KLiK** hadir sebagai marketplace internal kampus Politeknik Negeri Padang (PNP) untuk mengatasi masalah tersebut melalui empat pilar utama:

1. **Katalog terstruktur dan mudah difilter**: Setiap listing laptop memiliki spesifikasi baku (kategori fisik, merek, prosesor, RAM, penyimpanan, kondisi, harga, dan galeri foto).
2. **Verifikasi mahasiswa berbasis NIM dan KTM**: Pengguna mendaftar menggunakan NIM dan mengunggah foto KTM untuk diverifikasi oleh administrator sebelum dapat menghubungi penjual atau menyewa lapak.
3. **Sistem sewa lapak prabayar**: Penjual menyewa slot lapak melalui pembayaran Midtrans (mode sandbox) sehingga listing tetap terkelola dan memiliki masa tayang yang jelas.
4. **Transaksi COD di kampus**: KLiK tidak menahan dana transaksi antarpengguna. Pembeli menghubungi penjual melalui WhatsApp, memeriksa kondisi laptop secara langsung di kampus, lalu membayar di tempat.

---

## Technology Stack

| Lapisan | Teknologi | Keterangan |
| :--- | :--- | :--- |
| **Backend** | PHP 8.3+, Laravel 13, Laravel Fortify, Laravel Wayfinder | Monolith modern, autentikasi berbasis NIM, dan typed route generation |
| **Frontend** | Inertia.js v3, Vue 3.5, TypeScript 5, Vite 8 | SPA tanpa kompleksitas API terpisah dengan TypeScript end-to-end |
| **UI & Styling** | Tailwind CSS v4, Reka UI, Lucide Vue, Vue Sonner | Komponen aksesibel, desain responsif, dan notifikasi toast |
| **Payment Gateway** | Midtrans PHP SDK (`midtrans/midtrans-php`) | Integrasi Snap (QRIS & e-wallet) dengan webhook verification dan rekonsiliasi |
| **Testing & QA** | Pest 5, Larastan (PHPStan), Laravel Pint, `vue-tsc` | Feature & unit test, static analysis PHP, type-checking Vue, dan code formatting |

---

## Fitur Berdasarkan Peran

### 1. Pengunjung & Pembeli (Mahasiswa / Alumni PNP)
- **Eksplorasi katalog publik**: Melihat daftar laptop bekas dan halaman detail spesifikasi tanpa harus login.
- **Filter dan pencarian terstruktur**: Menyaring listing berdasarkan kategori fisik (Laptop Standar, Ultrabook, Laptop 2-in-1, Laptop Gaming, MacBook), merek, kondisi, dan kata kunci.
- **Kontak penjual via WhatsApp**: Tombol kontak WhatsApp hanya tersedia bagi akun mahasiswa yang sudah login dan disetujui verifikasinya untuk melindungi privasi nomor penjual.
- **Pelaporan listing**: Pembeli terverifikasi dapat melaporkan listing bermasalah dengan validasi satu laporan aktif per pelapor per listing.
- **Notifikasi dalam aplikasi**: Menerima pembaruan status akun, laporan, dan aktivitas terkait langsung di halaman notifikasi.

### 2. Penjual (Penyewa Lapak)
- **Registrasi & pengajuan ulang verifikasi**: Mendaftar dengan NIM dan unggah KTM. Jika pengajuan ditolak, pengguna dapat memperbaiki data dan mengunggah ulang KTM pada akun yang sama.
- **Sewa lapak prabayar**: Memilih paket sewa, mengisi detail spesifikasi serta foto laptop, lalu menyelesaikan pembayaran melalui Midtrans Snap.
- **Dashboard penjual**: Memantau seluruh lapak aktif, sisa masa sewa, dan status listing dalam satu halaman.
- **Manajemen listing**: Memperbarui informasi laptop, menandai laptop sebagai terjual, serta mengganti unit laptop baru pada slot lapak yang masa aktifnya masih berjalan.
- **Pengingat masa sewa**: Menerima notifikasi otomatis menjelang masa aktif lapak berakhir.

### 3. Administrator
- **Verifikasi akun mahasiswa**: Meninjau foto KTM yang diunggah pendaftar, lalu menyetujui atau menolak aktivasi akun.
- **Moderasi listing**: Menyembunyikan listing yang melanggar ketentuan beserta alasannya, serta menampilkan kembali listing apabila diperlukan.
- **Antrean laporan pengguna**: Meninjau dan memperbarui status laporan yang masuk dari pembeli.
- **Daftar transaksi & tinjauan manual**: Memantau riwayat pembayaran sewa lapak, termasuk transaksi yang ditandai perlu tinjauan manual (`perlu_tinjauan`) akibat pembayaran terlambat atau ketidaksesuaian nominal.
- **Manajemen data master**: Mengelola konfigurasi paket sewa, kategori fisik laptop, dan daftar merek.

---

## Model Bisnis

Pendapatan platform KLiK berasal sepenuhnya dari **biaya sewa lapak prabayar**, bukan dari komisi transaksi antarpengguna.

- **Satu lapak = satu slot laptop aktif**: Setiap lapak berlaku untuk menayangkan satu unit laptop selama masa paket berjalan.
- **Bebas ganti unit saat terjual**: Apabila laptop terjual sebelum masa sewa berakhir, penjual dapat menggantinya dengan laptop lain pada lapak yang sama tanpa biaya tambahan.
- **Tanpa perpanjangan otomatis**: Durasi maksimum satu lapak adalah 1 tahun (52 minggu). Jika masa aktif habis, penjual membeli lapak baru.
- **Transaksi COD**: Pembayaran jual-beli laptop dilakukan langsung antara pembeli dan penjual di kampus setelah inspeksi fisik.

| Paket Sewa | Durasi | Harga | Keterangan |
| :--- | :--- | :--- | :--- |
| **3 Bulan** | 90 hari | Rp40.000 | Paket standar untuk penjualan reguler |
| **5 Bulan** | 150 hari | Rp65.000 | Paket jangka menengah dengan biaya harian lebih hemat |
| **Custom** | 1 - 52 minggu | Rp4.000 / minggu | Durasi fleksibel, nominal dihitung otomatis saat checkout |

---

## Application Preview

### Landing Page

<p align="center">
  <img src="assets/screenshots/landing-page.png" alt="Landing Page KLiK" width="100%" />
  <br>
  <em>Halaman utama KLiK yang memperkenalkan marketplace laptop bekas internal Politeknik Negeri Padang.</em>
</p>

### Eksplorasi Katalog & Detail Produk

<table>
  <tr>
    <td width="50%" align="center" valign="top">
      <img src="assets/screenshots/catalog.png" alt="Katalog Laptop KLiK" width="100%" />
      <br>
      <strong>Katalog Laptop & Filter</strong>
      <br>
      <sub>Pencarian dan filter terstruktur berdasarkan kategori, merek, kondisi, dan harga.</sub>
    </td>
    <td width="50%" align="center" valign="top">
      <img src="assets/screenshots/listing-detail.png" alt="Detail Listing Laptop KLiK" width="100%" />
      <br>
      <strong>Detail Spesifikasi Listing</strong>
      <br>
      <sub>Galeri foto, spesifikasi baku laptop, status lapak, serta kontak WhatsApp terverifikasi.</sub>
    </td>
  </tr>
</table>

### Sewa Lapak & Manajemen Penjual

<table>
  <tr>
    <td width="50%" align="center" valign="top">
      <img src="assets/screenshots/rental-plans.png" alt="Paket Sewa Lapak KLiK" width="100%" />
      <br>
      <strong>Pilihan Paket Sewa Lapak</strong>
      <br>
      <sub>Pilihan paket 3 Bulan, 5 Bulan, dan Custom mingguan dengan kalkulasi biaya otomatis.</sub>
    </td>
    <td width="50%" align="center" valign="top">
      <img src="assets/screenshots/rental-checkout.png" alt="Checkout Sewa Lapak KLiK" width="100%" />
      <br>
      <strong>Checkout & Pembayaran Midtrans</strong>
      <br>
      <sub>Pengisian detail unit laptop dan pembayaran prabayar melalui Midtrans Snap Sandbox.</sub>
    </td>
  </tr>
  <tr>
    <td width="50%" align="center" valign="top">
      <img src="assets/screenshots/seller-dashboard.png" alt="Dashboard Penjual KLiK" width="100%" />
      <br>
      <strong>Dashboard Penjual</strong>
      <br>
      <sub>Pantau lapak aktif, sisa masa sewa, pembaruan unit, status terjual, dan riwayat banding.</sub>
    </td>
    <td width="50%" align="center" valign="top">
      <img src="assets/screenshots/admin-dashboard.png" alt="Panel Administrator KLiK" width="100%" />
      <br>
      <strong>Panel Administrator</strong>
      <br>
      <sub>Verifikasi KTM mahasiswa, moderasi listing, antrean laporan, banding, dan data master.</sub>
    </td>
  </tr>
</table>

### Autentikasi & Verifikasi Mahasiswa

<table>
  <tr>
    <td width="50%" align="center" valign="top">
      <img src="assets/screenshots/auth-login.png" alt="Halaman Login KLiK" width="100%" />
      <br>
      <strong>Halaman Login (NIM)</strong>
      <br>
      <sub>Masuk menggunakan Nomor Induk Mahasiswa (NIM) dan kata sandi akun terdaftar.</sub>
    </td>
    <td width="50%" align="center" valign="top">
      <img src="assets/screenshots/auth-register.png" alt="Halaman Registrasi KLiK" width="100%" />
      <br>
      <strong>Registrasi & Unggah KTM</strong>
      <br>
      <sub>Pendaftaran mahasiswa PNP dilengkapi unggah foto KTM untuk proses verifikasi admin.</sub>
    </td>
  </tr>
</table>

---

## Arsitektur Sistem

KLiK menggunakan arsitektur **server-driven SPA monolith** dengan Laravel 13, Inertia.js v3, dan Vue 3. Logika bisnis penting dipisahkan ke dalam layer `App\Services` agar mudah diuji dan tetap konsisten antara alur HTTP, webhook pembayaran, dan perintah Artisan.

```mermaid
flowchart TD
    User["Pengguna (Browser Desktop / Mobile)"] -->|HTTP / Inertia v3| WebRoutes["Laravel 13 Router & Middleware\n(auth, approved, admin, process_time_events)"]

    WebRoutes --> AuthLayer["Laravel Fortify\n(Login NIM & Verifikasi KTM)"]
    WebRoutes --> PublicCtrl["Home & Catalog Controllers\n(Katalog, Detail, Kontak WA, Laporan)"]
    WebRoutes --> SellerCtrl["Seller & Rental Controllers\n(Dashboard, Kelola Listing, Checkout)"]
    WebRoutes --> AdminCtrl["Admin Controllers\n(Verifikasi, Moderasi, Laporan, Master Data)"]

    SellerCtrl --> PricingSvc["PlanPricingService"]
    SellerCtrl --> MidtransSvc["MidtransService"]
    PublicCtrl --> ReportSvc["ListingReportService"]
    AdminCtrl --> ModSvc["ModerationService"]

    MidtransSvc <-->|Snap Token & Status API| MidtransAPI["Midtrans Sandbox API"]
    MidtransAPI -->|POST /webhook/midtrans| WebhookCtrl["MidtransWebhookController"]
    WebhookCtrl --> ActivationSvc["PaymentActivationService\n(Aktivasi Lapak & Listing)"]

    Scheduler["Artisan: klik:proses-waktu\n(Idempoten)"] -->|Rekonsiliasi, Expire Lapak,\nBersih Foto Yatim, Pengingat| ActivationSvc
    Scheduler --> NotifSvc["NotificationService"]
    ModSvc --> NotifSvc

    AuthLayer --> DB[("Database\n(MySQL / SQLite)")]
    PublicCtrl --> DB
    SellerCtrl --> DB
    AdminCtrl --> DB
    ActivationSvc --> DB
    NotifSvc --> DB
    SellerCtrl --> Storage[("Local Storage\n(KTM & Foto Listing)")]
```

---

## Panduan Instalasi

### Prasyarat

- **PHP** `>= 8.3` dengan ekstensi standar Laravel (`pdo`, `mbstring`, `openssl`, `fileinfo`, `bcmath`)
- **Composer** `>= 2.x`
- **Node.js** `>= 20.x` dan **npm**
- **Database**: MySQL 8+ atau SQLite (default `.env.example` menggunakan SQLite)

### Langkah Instalasi Lokal

1. **Clone repositori dan masuk ke direktori proyek**
   ```bash
   git clone <url-repositori-anda> klik
   cd klik
   ```

2. **Install dependency PHP dan JavaScript**
   ```bash
   composer install
   npm install
   ```

3. **Salin file konfigurasi lingkungan dan generate application key**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

4. **Konfigurasi database dan Midtrans di `.env`**
   Sesuaikan koneksi database (`DB_CONNECTION`, `DB_DATABASE`, dll.) serta kredensial Midtrans Sandbox:
   ```env
   MIDTRANS_SERVER_KEY=your-sandbox-server-key
   MIDTRANS_CLIENT_KEY=your-sandbox-client-key
   MIDTRANS_MERCHANT_ID=your-merchant-id
   MIDTRANS_IS_PRODUCTION=false
   KLIK_PAYMENT_MODE=midtrans
   ```

5. **Jalankan migrasi dan seeder data master**
   Seeder memasukkan data master KLiK secara idempoten (Jurusan, Kode Prodi, Paket Sewa, Merek, dan Kategori):
   ```bash
   php artisan migrate --seed
   ```
   *(Opsional)* Buat symbolic link storage untuk akses foto listing:
   ```bash
   php artisan storage:link
   ```

6. **Buat akun Administrator pertama**
   Gunakan perintah Artisan interaktif khusus lingkungan lokal:
   ```bash
   php artisan klik:create-admin
   ```

7. **Jalankan server pengembangan**
   Anda dapat menjalankan server Laravel, queue listener, dan Vite sekaligus menggunakan:
   ```bash
   composer run dev
   ```
   Atau secara terpisah:
   ```bash
   php artisan serve
   npm run dev
   ```

8. **Menjalankan proses berbasis waktu (opsional saat pengujian)**
   Untuk memicu rekonsiliasi transaksi pending, pembersihan foto yatim, kedaluwarsa lapak, dan pengingat masa sewa secara manual:
   ```bash
   php artisan klik:proses-waktu
   ```

---

## Testing & Quality Assurance

Proyek ini dilengkapi dengan automated test menggunakan **Pest 5**, static analysis PHP menggunakan **Larastan**, type-checking frontend dengan **vue-tsc**, serta code formatting menggunakan **Laravel Pint**.

| Perintah | Fungsi |
| :--- | :--- |
| `php artisan test --compact` | Menjalankan seluruh suite Feature dan Unit test (Pest 5) |
| `composer run types:check` | Menjalankan static analysis PHP menggunakan Larastan |
| `npm run types:check` | Memeriksa tipe TypeScript dan komponen Vue (`vue-tsc --noEmit`) |
| `composer run lint` | Memformat kode PHP sesuai standar Laravel Pint |
| `composer run lint:check` | Memverifikasi formatting kode PHP tanpa mengubah file |
| `composer run ci:check` | Menjalankan seluruh rangkaian cek kualitas (Vue types, Pint, Larastan, dan Pest) |

Cakupan pengujian utama pada direktori `tests/Feature` dan `tests/Unit` meliputi:
- Autentikasi NIM, registrasi, verifikasi KTM, dan alur pengajuan ulang akun ditolak.
- Katalog publik, filter listing, kompatibilitas kategori, kontak WhatsApp, dan pelaporan listing.
- Checkout sewa lapak, perhitungan harga paket (`PlanPricingService`), pembayaran Midtrans Snap, pembatalan transaksi, dan validasi webhook.
- Dashboard penjual, manajemen listing, moderasi admin, antrean laporan, dan pemrosesan kejadian berbasis waktu (`klik:proses-waktu`).

---

## Development Roadmap

### Sudah Diimplementasikan (Baseline PRD v0.6)
- [x] Autentikasi berbasis NIM + kata sandi dan verifikasi KTM oleh administrator
- [x] Alur pengajuan ulang verifikasi pada akun yang ditolak
- [x] Katalog laptop bekas publik dengan filter terstruktur dan halaman detail
- [x] Kontak penjual via WhatsApp khusus akun terverifikasi
- [x] Sistem sewa lapak prabayar (3 Bulan, 5 Bulan, Custom) dengan Midtrans Snap Sandbox & Webhook
- [x] Dashboard penjual (kelola listing, tandai terjual, ganti laptop pada lapak aktif)
- [x] Panel administrator (verifikasi akun, moderasi listing, antrean laporan, transaksi, master paket/kategori/merek)
- [x] Pemrosesan kejadian berbasis waktu secara idempoten (`klik:proses-waktu`) dan notifikasi dalam aplikasi

### Rencana Pengembangan Lanjutan
- [ ] Aktivasi akun Midtrans mode produksi dan integrasi penjadwal cron di server produksi
- [ ] Alur pengajuan dan peninjauan banding moderasi secara penuh di antarmuka pengguna
- [ ] Konfirmasi ketersediaan laptop berkala untuk menjaga kesegaran listing berdurasi panjang
- [ ] Ekspansi notifikasi lintas kanal (email / WhatsApp gateway) untuk pengingat masa sewa dan status verifikasi

---

## Lisensi

Proyek ini dikembangkan sebagai bagian dari proyek gabungan mata kuliah Kewirausahaan dan E-Commerce di Politeknik Negeri Padang (PNP) dan menggunakan lisensi [MIT](https://opensource.org/licenses/MIT).
