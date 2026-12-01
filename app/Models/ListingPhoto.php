<?php

namespace App\Models;

use Database\Factories\ListingPhotoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property int $listing_id
 * @property string $path
 * @property Carbon|null $created_at
 */
class ListingPhoto extends Model
{
    /** @use HasFactory<ListingPhotoFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'listing_id',
        'path',
    ];

    /**
     * @return BelongsTo<Listing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class, 'listing_id');
    }

    /**
     * Hasilkan URL publik yang aman untuk foto listing ini.
     */
    public function publicUrl(): ?string
    {
        return self::resolvePublicUrl($this->path);
    }

    /**
     * Normalisasi path foto listing ke URL publik sesuai disk 'public' Laravel.
     * Menjaga kompatibilitas URL penuh, path seeder (/images/...), menghindari prefix ganda,
     * serta menolak eksposur path privat (KTM, foto sementara checkout, path traversal).
     */
    public static function resolvePublicUrl(?string $path): ?string
    {
        $normalized = trim((string) $path);
        if ($normalized === '') {
            return null;
        }

        $trimmedLeading = ltrim($normalized, '/');

        if (
            str_contains($trimmedLeading, '..')
            || str_starts_with($trimmedLeading, 'ktm/')
            || str_starts_with($trimmedLeading, 'temp_listing_photos/')
            || str_starts_with($trimmedLeading, 'private/')
        ) {
            return null;
        }

        if (preg_match('#^https?://#i', $normalized) === 1) {
            return $normalized;
        }

        if (str_starts_with($normalized, '/')) {
            return $normalized;
        }

        if (str_starts_with($trimmedLeading, 'storage/')) {
            return '/'.$trimmedLeading;
        }

        if (str_starts_with($trimmedLeading, 'listing_photos/')) {
            return Storage::disk('public')->url($trimmedLeading);
        }

        return $normalized;
    }
}
