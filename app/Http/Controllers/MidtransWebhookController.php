<?php

namespace App\Http\Controllers;

use App\Services\PaymentActivationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MidtransWebhookController extends Controller
{
    public function __construct(
        protected PaymentActivationService $activationService
    ) {}

    /**
     * Handle incoming Midtrans notification webhook (FR-20, FR-20b, FR-22).
     * Endpoint ini bebas CSRF dan tanpa auth.
     */
    public function __invoke(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->all();

        $result = $this->activationService->handle($payload);

        return response()->json([
            'message' => $result['message'],
        ], $result['status']);
    }
}
