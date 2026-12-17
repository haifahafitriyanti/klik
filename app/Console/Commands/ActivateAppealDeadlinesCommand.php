<?php

namespace App\Console\Commands;

use App\Models\Appeal;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Services\AppealConfigService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class ActivateAppealDeadlinesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'klik:cutover-banding {--dry-run : Pratinjau kandidat cutover tanpa mengubah data}';

    /**
     * @var string
     */
    protected $description = 'Aktivasi tenggat banding secara idempoten untuk moderasi lama yang memenuhi syarat (FR-55, FR-58, FR-83).';

    public function __construct(
        protected AppealConfigService $configService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $rawCutoverAt = config('klik.appeal.cutover_at');
        if (! is_string($rawCutoverAt) || trim($rawCutoverAt) === '') {
            $this->error('KLIK_APPEAL_CUTOVER_AT belum dikonfigurasi. Tetapkan timestamp aktivasi eksplisit terlebih dahulu.');

            return Command::FAILURE;
        }

        try {
            $cutoverAt = Carbon::parse($rawCutoverAt);
        } catch (Throwable) {
            $this->error('Format KLIK_APPEAL_CUTOVER_AT tidak valid.');

            return Command::FAILURE;
        }

        $isDryRun = (bool) $this->option('dry-run');
        $now = Carbon::now();
        $effectiveActivatedAt = $cutoverAt->greaterThan($now) ? $cutoverAt : $now;
        $newDeadline = Carbon::instance($this->configService->calculateDeadline($effectiveActivatedAt));

        $candidateQuery = ModerationAction::query()
            ->where('status', 'menunggu')
            ->whereNull('resolved_at')
            ->whereNull('deadline_activated_at')
            ->where('hidden_at', '<=', $cutoverAt)
            ->whereDoesntHave('appeals')
            ->whereHas('listing', function ($lq): void {
                $lq->where('status', 'tersembunyi')
                    ->whereHas('lapak', function ($lapakQ): void {
                        $lapakQ->where('status', 'jeda')
                            ->whereNotNull('paused_at')
                            ->where('tc_version', AppealConfigService::CURRENT_TC_VERSION);
                    });
            })
            ->orderBy('id');

        if ($isDryRun) {
            $candidateIds = $candidateQuery->pluck('id');
            $this->info("[DRY-RUN] Ditemukan {$candidateIds->count()} tindakan moderasi eligible untuk cutover (deadline baru: {$newDeadline->toDateTimeString()}).");
            if ($candidateIds->isNotEmpty()) {
                $this->line('ID kandidat: '.$candidateIds->implode(', '));
            }

            return Command::SUCCESS;
        }

        $activatedCount = 0;

        $candidateQuery->chunkById(100, function ($actions) use ($cutoverAt, $effectiveActivatedAt, $newDeadline, &$activatedCount): void {
            foreach ($actions as $action) {
                DB::transaction(function () use ($action, $cutoverAt, $effectiveActivatedAt, $newDeadline, &$activatedCount): void {
                    $listingId = $action->listing_id;
                    $lapakId = Listing::query()->whereKey($listingId)->value('lapak_id');
                    if ($lapakId === null) {
                        return;
                    }

                    // Urutan lock kanonik: Lapak -> Listing -> ModerationAction -> Appeal
                    /** @var Lapak|null $lockedLapak */
                    $lockedLapak = Lapak::query()->whereKey($lapakId)->lockForUpdate()->first();
                    /** @var Listing|null $lockedListing */
                    $lockedListing = Listing::query()->whereKey($listingId)->lockForUpdate()->first();
                    /** @var ModerationAction|null $lockedAction */
                    $lockedAction = ModerationAction::query()->whereKey($action->id)->lockForUpdate()->first();

                    if (
                        ! $lockedLapak instanceof Lapak
                        || ! $lockedListing instanceof Listing
                        || ! $lockedAction instanceof ModerationAction
                        || (int) $lockedListing->lapak_id !== (int) $lockedLapak->id
                    ) {
                        return;
                    }

                    $hasAppeals = Appeal::query()
                        ->where('moderation_action_id', $lockedAction->id)
                        ->lockForUpdate()
                        ->exists();

                    if (
                        $hasAppeals
                        || $lockedAction->status !== 'menunggu'
                        || $lockedAction->resolved_at !== null
                        || $lockedAction->deadline_activated_at !== null
                        || $lockedAction->hidden_at->greaterThan($cutoverAt)
                        || $lockedListing->status !== 'tersembunyi'
                        || $lockedLapak->status !== 'jeda'
                        || $lockedLapak->paused_at === null
                        || ! $this->configService->hasAdequateTcVersion($lockedLapak->tc_version)
                    ) {
                        return;
                    }

                    // Hanya perbarui response_deadline dan deadline_activated_at; jangan sentuh hidden_at, paused_at, expires_at
                    $lockedAction->update([
                        'response_deadline' => $newDeadline,
                        'deadline_activated_at' => $effectiveActivatedAt,
                    ]);

                    $activatedCount++;
                });
            }
        });

        $this->info("Cutover selesai: {$activatedCount} tindakan moderasi diaktifkan (deadline: {$newDeadline->toDateTimeString()}).");

        return Command::SUCCESS;
    }
}
