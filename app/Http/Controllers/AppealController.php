<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAppealRequest;
use App\Models\Appeal;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\User;
use App\Services\AppealConfigService;
use App\Services\AppealService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class AppealController extends Controller
{
    /**
     * @var array<string, string>
     */
    private const array ALLOWED_MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    public function __construct(
        protected AppealService $appealService,
        protected AppealConfigService $configService
    ) {}

    /**
     * Ajukan banding penjual atas tindakan moderasi listing (FR-53, FR-57).
     */
    public function store(StoreAppealRequest $request, Listing $listing): RedirectResponse
    {
        if (! $this->configService->isEnabled()) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();
        $listing->loadMissing('lapak');

        if (! $listing->lapak instanceof Lapak || ! $this->appealService->canSubmitAsOwner($user, $listing->lapak)) {
            abort(403, 'Akses ditolak. Anda bukan pemilik lapak dari listing ini.');
        }

        $storedPath = null;
        $uploadedFile = $request->file('bukti');

        if ($uploadedFile instanceof UploadedFile) {
            $mime = (string) ($uploadedFile->getMimeType() ?? '');
            $extension = self::ALLOWED_MIME_EXTENSIONS[$mime] ?? null;

            if ($extension === null) {
                return back()->withErrors([
                    'bukti' => 'Bukti banding harus berupa file JPG, PNG, WebP, atau PDF.',
                ]);
            }

            $filename = 'appeal_'.$listing->id.'_'.Str::uuid()->toString().'.'.$extension;
            $stored = $uploadedFile->storeAs('', $filename, 'appeals');

            if ($stored === false) {
                return back()->with('error', 'Gagal menyimpan file bukti banding.');
            }

            $storedPath = $stored;
        }

        try {
            $this->appealService->submit(
                $user,
                $listing,
                (int) $request->validated('moderation_action_id'),
                (string) $request->validated('alasan'),
                $storedPath
            );
        } catch (Throwable $e) {
            if ($storedPath !== null) {
                Storage::disk('appeals')->delete($storedPath);
            }

            if ($e instanceof AuthorizationException) {
                abort(403, $e->getMessage());
            }

            if ($e instanceof DomainException) {
                return back()
                    ->withErrors(['appeal' => $e->getMessage()])
                    ->with('error', $e->getMessage());
            }

            throw $e;
        }

        return back()->with('status', 'Pengajuan banding berhasil dikirim dan sedang menunggu peninjauan administrator.');
    }

    /**
     * Tampilkan file bukti banding privat hanya untuk pemilik lapak terkait atau administrator aktif.
     */
    public function evidence(Request $request, Appeal $appeal): HttpResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user instanceof User || $user->isSuspended()) {
            abort(403, 'Akses ditolak.');
        }

        $appeal->loadMissing('moderationAction.listing.lapak');
        $ownerId = $appeal->moderationAction?->listing?->lapak?->user_id;

        $isAuthorizedAdmin = $user->isAdmin();
        $isAuthorizedOwner = $user->isApproved()
            && $ownerId !== null
            && (int) $ownerId === (int) $user->id;

        if (! $isAuthorizedAdmin && ! $isAuthorizedOwner) {
            abort(403, 'Akses ditolak. Anda tidak memiliki izin melihat bukti banding ini.');
        }

        $path = (string) ($appeal->bukti_path ?? '');
        if ($path === '' || str_contains($path, '..') || str_starts_with($path, '/') || str_starts_with($path, '\\')) {
            abort(404, 'Bukti banding tidak ditemukan.');
        }

        if (! Storage::disk('appeals')->exists($path)) {
            abort(404, 'File bukti banding tidak ditemukan di penyimpanan privat server.');
        }

        $mimeType = (string) (Storage::disk('appeals')->mimeType($path) ?: '');
        $extension = self::ALLOWED_MIME_EXTENSIONS[$mimeType] ?? null;

        if ($extension === null) {
            abort(403, 'Jenis file bukti banding tidak diizinkan untuk ditampilkan.');
        }

        $fileContents = Storage::disk('appeals')->get($path);

        return response($fileContents, 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="bukti_banding_'.$appeal->id.'.'.$extension.'"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
