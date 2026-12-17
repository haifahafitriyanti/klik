<?php

namespace App\Models;

use Database\Factories\ModerationActionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $listing_id
 * @property int $admin_id
 * @property string $kode_alasan
 * @property string $alasan
 * @property Carbon $hidden_at
 * @property Carbon $response_deadline
 * @property Carbon|null $deadline_activated_at
 * @property string $status
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ModerationAction extends Model
{
    /** @use HasFactory<ModerationActionFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'listing_id',
        'admin_id',
        'kode_alasan',
        'alasan',
        'hidden_at',
        'response_deadline',
        'deadline_activated_at',
        'status',
        'resolved_at',
        'resolved_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hidden_at' => 'datetime',
            'response_deadline' => 'datetime',
            'deadline_activated_at' => 'datetime',
            'resolved_at' => 'datetime',
            'resolved_by' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Listing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class, 'listing_id');
    }

    /**
     * Admin yang melakukan tindakan moderasi (pelaku hide).
     *
     * @return BelongsTo<User, $this>
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    /**
     * Admin yang menyelesaikan/memulihkan tindakan moderasi (FR-57, FR-59).
     *
     * @return BelongsTo<User, $this>
     */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * Riwayat pengajuan banding untuk tindakan moderasi ini.
     *
     * @return HasMany<Appeal, $this>
     */
    public function appeals(): HasMany
    {
        return $this->hasMany(Appeal::class, 'moderation_action_id');
    }

    public function isMenunggu(): bool
    {
        return $this->status === 'menunggu';
    }

    public function isBanding(): bool
    {
        return $this->status === 'banding';
    }

    public function isPulih(): bool
    {
        return $this->status === 'pulih';
    }

    public function isHangus(): bool
    {
        return $this->status === 'hangus';
    }

    public function isTanpaBanding(): bool
    {
        return $this->status === 'tanpa_banding';
    }
}
