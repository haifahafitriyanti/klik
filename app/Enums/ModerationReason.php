<?php

namespace App\Enums;

/**
 * Sumber tunggal kode dan label resmi alasan moderasi listing (PRD Bagian 9.5 & ERD v6).
 */
enum ModerationReason: string
{
    case NotALaptop = 'M1';
    case MisleadingSpecOrCondition = 'M2';
    case CategoryMismatch = 'M3';
    case UnauthenticPhoto = 'M4';
    case UnreasonableOrPlaceholderPrice = 'M5';
    case ProhibitedContent = 'M6';
    case SuspectedIllegalGoods = 'M7';
    case DuplicateListing = 'M8';

    /**
     * Label resmi alasan hide sesuai PRD Bagian 9.5.
     */
    public function label(): string
    {
        return match ($this) {
            self::NotALaptop => 'Barang bukan laptop',
            self::MisleadingSpecOrCondition => 'Spesifikasi atau kondisi menyesatkan',
            self::CategoryMismatch => 'Kategori tidak sesuai kriteria 9.2',
            self::UnauthenticPhoto => 'Foto bukan barang sebenarnya',
            self::UnreasonableOrPlaceholderPrice => 'Harga tidak wajar atau placeholder',
            self::ProhibitedContent => 'Konten terlarang',
            self::SuspectedIllegalGoods => 'Dugaan barang ilegal atau hasil kejahatan',
            self::DuplicateListing => 'Listing ganda',
        };
    }

    /**
     * Contoh pelanggaran sesuai tabel PRD Bagian 9.5 untuk panduan UI admin.
     */
    public function example(): string
    {
        return match ($this) {
            self::NotALaptop => 'Aksesori, ponsel, komponen lepas',
            self::MisleadingSpecOrCondition => 'Spesifikasi tidak cocok dengan foto atau deskripsi',
            self::CategoryMismatch => 'Laptop tanpa GPU dedicated dicatat sebagai Gaming',
            self::UnauthenticPhoto => 'Foto dari internet atau milik orang lain',
            self::UnreasonableOrPlaceholderPrice => 'Harga Rp1 atau Rp0',
            self::ProhibitedContent => 'Kata kasar, iklan barang lain, ajakan transaksi di luar COD kampus',
            self::SuspectedIllegalGoods => 'Laporan dari pembeli atau temuan admin',
            self::DuplicateListing => 'Laptop yang sama dipasang lebih dari sekali',
        };
    }

    /**
     * Daftar seluruh nilai kode alasan (M1..M8) untuk aturan validasi.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $case): string => $case->value,
            self::cases()
        );
    }

    /**
     * Daftar opsi terstruktur kode alasan untuk kebutuhan UI admin (Prompt 3).
     *
     * @return list<array{code: string, label: string, example: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $case): array => [
                'code' => $case->value,
                'label' => $case->label(),
                'example' => $case->example(),
            ],
            self::cases()
        );
    }
}
