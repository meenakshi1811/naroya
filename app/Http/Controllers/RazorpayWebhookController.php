<?php

namespace App\Http\Controllers;

use App\Services\ClinicSubscriptionService;
use App\Services\RazorpayClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/razorpay/webhook: Razorpay's subscription events (renewals, failed charges,
 * cancellation). Set this URL and RAZORPAY_WEBHOOK_SECRET in the Razorpay Dashboard.
 */
class RazorpayWebhookController extends Controller
{
    public function __invoke(Request $request, RazorpayClient $razorpay, ClinicSubscriptionService $subscriptions): JsonResponse
    {
        $body = $request->getContent();

        if (! $razorpay->isValidWebhookSignature($body, (string) $request->header('X-Razorpay-Signature'))) {
            Log::warning('Razorpay webhook rejected: bad signature.');

            return response()->json(['message' => 'Invalid signature'], 400);
        }

        $event = (string) $request->input('event');

        if (str_starts_with($event, 'subscription.')) {
            // Razorpay resends an event until we answer 200; its id makes the repeat a no-op.
            $subscriptions->handleWebhook((string) $request->header('X-Razorpay-Event-Id'), $event, (array) $request->input('payload', []));
        }

        return response()->json(['message' => 'ok'], 200);
    }
}
