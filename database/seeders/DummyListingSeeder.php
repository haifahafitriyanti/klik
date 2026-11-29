<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

class DummyListingSeeder extends Seeder
{
    /**
     * Seeder untuk 5 data laptop dummy agar tampil di katalog, homepage, dan halaman detail KLiK.
     */
    public function run(): void
    {
        // 1. Dapatkan atau buat penjual (mahasiswa terverifikasi KLiK)
        $seller = User::where('role', 'user')
            ->where('status_verifikasi', 'disetujui')
            ->where('is_suspended', false)
            ->first();

        if (! $seller) {
            $seller = User::firstOrCreate(
                ['nim' => '2101092001'],
                [
                    'name' => 'Rizky Ananda',
                    'email' => 'rizky.ananda@student.pnp.ac.id',
                    'password' => Hash::make('password123'),
                    'role' => 'user',
                    'status_mahasiswa' => 'aktif',
                    'status_verifikasi' => 'disetujui',
                    'is_suspended' => false,
                    'angkatan' => 2021,
                    'kode_prodi_nim' => '0109',
                ]
            );

            $seller->update([
                'status_verifikasi' => 'disetujui',
                'is_suspended' => false,
            ]);
        }

        // 2. Dapatkan paket sewa lapak aktif
        $plan = Plan::where('nama', '3 Bulan')->first() ?? Plan::first();

        // 3. Pastikan Brand dan Kategori siap
        $brands = [
            'Lenovo' => Brand::firstOrCreate(['nama' => 'Lenovo']),
            'ASUS' => Brand::firstOrCreate(['nama' => 'ASUS']),
            'Apple' => Brand::firstOrCreate(['nama' => 'Apple']),
            'HP' => Brand::firstOrCreate(['nama' => 'HP']),
            'Acer' => Brand::firstOrCreate(['nama' => 'Acer']),
        ];

        $categories = [
            'Ultrabook' => Category::firstOrCreate(['nama' => 'Ultrabook'], ['prioritas' => 4, 'kriteria' => 'Berat di bawah 1.5 kg']),
            'Laptop Gaming' => Category::firstOrCreate(['nama' => 'Laptop Gaming'], ['prioritas' => 2, 'kriteria' => 'Dedicated GPU']),
            'MacBook' => Category::firstOrCreate(['nama' => 'MacBook'], ['prioritas' => 1, 'kriteria' => 'Merek Apple']),
            'Laptop 2-in-1' => Category::firstOrCreate(['nama' => 'Laptop 2-in-1'], ['prioritas' => 3, 'kriteria' => 'Layar sentuh 360 derajat']),
            'Laptop Standar' => Category::firstOrCreate(['nama' => 'Laptop Standar'], ['prioritas' => 5, 'kriteria' => 'Laptop umum']),
        ];

        // 4. Daftar 5 Laptop Dummy Realistis untuk Civitas Politeknik Negeri Padang
        $dummyLaptops = [
            [
                'judul' => 'Lenovo ThinkPad X1 Carbon Gen 9 i7 16GB 512GB',
                'brand' => $brands['Lenovo'],
                'category' => $categories['Ultrabook'],
                'model' => 'ThinkPad X1 Carbon Gen 9',
                'prosesor' => 'Intel Core i7-1165G7 (4 Core, 8 Thread up to 4.7 GHz)',
                'ram_gb' => 16,
                'penyimpanan' => '512GB M.2 NVMe PCIe SSD',
                'gpu_dedicated' => false,
                'tipe_2in1' => false,
                'berat_kg' => 1.13,
                'harga' => 8500000,
                'kondisi' => 'mulus',
                'deskripsi' => "ThinkPad X1 Carbon Gen 9 mulus terawat, eks pemakaian tugas akhir mahasiswa TI PNP.\nKeyboard empuk khas ThinkPad, baterai awet 5-6 jam pemakaian wajar, layar 14 inci FHD+ IPS jernih 100% sRGB.\nKelengkapan unit + charger ori Type-C 65W. Siap COD di lingkungan kampus PNP Limau Manis.",
                'no_wa' => '081234567890',
            ],
            [
                'judul' => 'ASUS ROG Zephyrus G14 Ryzen 7 RTX 3050 16GB 512GB',
                'brand' => $brands['ASUS'],
                'category' => $categories['Laptop Gaming'],
                'model' => 'ROG Zephyrus G14 GA401QC',
                'prosesor' => 'AMD Ryzen 7 5800HS (8 Core, 16 Thread up to 4.4 GHz)',
                'ram_gb' => 16,
                'penyimpanan' => '512GB NVMe PCIe 3.0 SSD',
                'gpu_dedicated' => true,
                'tipe_2in1' => false,
                'berat_kg' => 1.60,
                'harga' => 11200000,
                'kondisi' => 'seperti_baru',
                'deskripsi' => "ASUS ROG Zephyrus G14 Moonlight White mulus 98% seperti baru.\nSangat bertenaga untuk tugas coding, rendering 3D, dan gaming kampus. Layar 14 inch 144Hz 100% sRGB no dead pixel.\nSuhu adem, dual fan berfungsi normal, kardus dan charger ori lengkap. COD area Gedung PKM PNP atau Gedung TI.",
                'no_wa' => '081234567891',
            ],
            [
                'judul' => 'MacBook Air M1 2020 Space Grey 8GB 256GB SSD',
                'brand' => $brands['Apple'],
                'category' => $categories['MacBook'],
                'model' => 'MacBook Air M1 A2337',
                'prosesor' => 'Apple M1 Chip 8-Core CPU & 7-Core GPU',
                'ram_gb' => 8,
                'penyimpanan' => '256GB Apple Fast SSD',
                'gpu_dedicated' => false,
                'tipe_2in1' => false,
                'berat_kg' => 1.29,
                'harga' => 9400000,
                'kondisi' => 'mulus',
                'deskripsi' => "MacBook Air M1 warna Space Grey ex pemakaian mahasiswi PNP untuk browsing dan presentasi.\nBattery Health 89% dengan Cycle Count 180an masih tahan seharian kuliah tanpa cas.\niCloud aman sudah log out, True Tone dan Touch ID responsif. Bonus softcase kulit dan port adapter Type-C.",
                'no_wa' => '081234567892',
            ],
            [
                'judul' => 'HP Envy x360 13 Touchscreen Ryzen 5 16GB 512GB',
                'brand' => $brands['HP'],
                'category' => $categories['Laptop 2-in-1'],
                'model' => 'Envy x360 13-ay0005AU',
                'prosesor' => 'AMD Ryzen 5 4500U (6 Core, 6 Thread up to 4.0 GHz)',
                'ram_gb' => 16,
                'penyimpanan' => '512GB NVMe M.2 SSD',
                'gpu_dedicated' => false,
                'tipe_2in1' => true,
                'berat_kg' => 1.32,
                'harga' => 7300000,
                'kondisi' => 'pemakaian_wajar',
                'deskripsi' => "Laptop 2-in-1 fleksibel bisa dilipat 360 derajat menjadi mode tablet.\nLayar sentuh IPS Full HD sudah termasuk stylus pen bawaan untuk sketsa dan mencatat kuliah.\nEngsel kokoh, audio Bang & Olufsen kencang dan jernih. Minus lecet pemakaian wajar di bagian bawah bodi.",
                'no_wa' => '081234567893',
            ],
            [
                'judul' => 'Acer Aspire 5 Slim i5 Gen 11 8GB 512GB SSD',
                'brand' => $brands['Acer'],
                'category' => $categories['Laptop Standar'],
                'model' => 'Aspire 5 A514-54',
                'prosesor' => 'Intel Core i5-1135G7 (4 Core, 8 Thread up to 4.2 GHz)',
                'ram_gb' => 8,
                'penyimpanan' => '512GB NVMe SSD',
                'gpu_dedicated' => false,
                'tipe_2in1' => false,
                'berat_kg' => 1.45,
                'harga' => 4950000,
                'kondisi' => 'pemakaian_wajar',
                'deskripsi' => "Laptop harian harga terjangkau sangat pas untuk mahasiswa baru PNP.\nMultitasking dokumen, browsing, dan skripsi lancar dengan Intel Core i5 generasi 11 dan SSD 512GB.\nWindows 11 Home & Office Home Student 2021 bawaan siap pakai. Bisa nego santai saat COD di Gazebo PNP.",
                'no_wa' => '081234567894',
            ],
        ];

        foreach ($dummyLaptops as $index => $data) {
            // Buat lapak aktif untuk masing-masing listing
            $lapak = Lapak::create([
                'user_id' => $seller->id,
                'plan_id' => $plan ? $plan->id : 1,
                'status' => 'aktif',
                'harga_saat_beli' => 40000,
                'durasi_hari' => 90,
                'tc_accepted_at' => Carbon::now()->subDays($index * 2),
                'started_at' => Carbon::now()->subDays($index * 2),
                'expires_at' => Carbon::now()->addDays(90 - ($index * 2)),
            ]);

            // Buat listing laptop
            $listing = Listing::create([
                'lapak_id' => $lapak->id,
                'category_id' => $data['category']->id,
                'brand_id' => $data['brand']->id,
                'judul' => $data['judul'],
                'model' => $data['model'],
                'prosesor' => $data['prosesor'],
                'ram_gb' => $data['ram_gb'],
                'penyimpanan' => $data['penyimpanan'],
                'gpu_dedicated' => $data['gpu_dedicated'],
                'tipe_2in1' => $data['tipe_2in1'],
                'berat_kg' => $data['berat_kg'],
                'harga' => $data['harga'],
                'kondisi' => $data['kondisi'],
                'deskripsi' => $data['deskripsi'],
                'no_wa' => $data['no_wa'],
                'status' => 'aktif',
                'terakhir_dikonfirmasi' => Carbon::now(),
            ]);

            // Tambahkan relasi foto laptop menggunakan aset gambar lokal yang ada
            ListingPhoto::create([
                'listing_id' => $listing->id,
                'path' => '/images/hero-laptop.png',
            ]);
        }
    }
}
