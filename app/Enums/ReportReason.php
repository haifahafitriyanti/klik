<?php

namespace App\Enums;

/**
 * Sumber tunggal alasan pelaporan listing oleh pembeli (PRD FR-44 & ERD v6).
 */
enum ReportReason: string
{
    case UnavailableOrSold = 'tidak_tersedia';
    case DescriptionMismatch = 'tidak_sesuai';
    case Suspicious = 'mencurigakan';

    /**
     * Label Bahasa Indonesia resmi sesuai PRD FR-44 untuk validasi dan tampilan UI.
     */
    public function label(): string
    {
        return match ($this) {
            self::UnavailableOrSold => 'Tidak tersedia / sudah terjual',
            self::DescriptionMismatch => 'Tidak sesuai deskripsi',
            self::Suspicious => 'Mencurigakan',
        };
    }

    /**
     * Daftar seluruh nilai enum alasan laporan yang sah.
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
     * Daftar opsi terstruktur untuk kebutuhan UI formulir pembeli & antrean admin (Phase 5.2 & 5.3).
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
            ],
            self::cases()
        );
    }
}
