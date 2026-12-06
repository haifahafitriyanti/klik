<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreListingReportRequest;
use App\Models\Listing;
use App\Models\User;
use App\Services\ListingReportService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

class ListingReportController extends Controller
{
    public function __construct(
        protected ListingReportService $listingReportService
    ) {}

    /**
     * Terima pengajuan laporan listing dari pembeli ke antrean admin (PRD FR-44, T-34, T-35).
     */
    public function store(StoreListingReportRequest $request, Listing $listing): RedirectResponse
    {
        /** @var User $reporter */
        $reporter = $request->user();
        $validated = $request->safe()->only(['alasan', 'catatan']);

        try {
            $this->listingReportService->submit(
                $reporter,
                $listing,
                (string) $validated['alasan'],
                isset($validated['catatan']) ? (string) $validated['catatan'] : null
            );
        } catch (DomainException $exception) {
            if ($exception->getMessage() === ListingReportService::DUPLICATE_ACTIVE_REPORT_MESSAGE) {
                throw ValidationException::withMessages([
                    'alasan' => [$exception->getMessage()],
                ]);
            }

            return redirect()
                ->back(302, [], route('catalog.index'))
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->back(302, [], route('catalog.show', $listing))
            ->with('success', 'Laporan listing berhasil dikirim dan akan ditinjau oleh admin.');
    }
}
