<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The few Razorpay calls auto-renewing clinic subscriptions need: plans, subscriptions
 * and signature checks. Calls fail fast (short timeouts) and throw RuntimeException
 * with Razorpay's own error description, so callers can show it.
 */
class RazorpayClient
{
    private const BASE_URL = 'https://api.razorpay.com/v1/';
    private const CONNECT_TIMEOUT = 5;
    private const TIMEOUT = 15;

    public function keyId(): string
    {
        return (string) config('services.razorpay.key');
    }

    public function isConfigured(): bool
    {
        return $this->keyId() !== '' && (string) config('services.razorpay.secret') !== '';
    }

    /** "live" for rzp_live_ keys, otherwise "test": plans made in one account don't exist in the other. */
    public function mode(): string
    {
        return str_starts_with($this->keyId(), 'rzp_live_') ? 'live' : 'test';
    }

    /** POST /plans: a plan billed every $interval $period(s); $amount in rupees. */
    public function createPlan(string $name, float $amount, string $currency, string $period, int $interval, ?string $description = null): array
    {
        return $this->post('plans', [
            'period' => $period,
            'interval' => $interval,
            'item' => array_filter([
                'name' => $name,
                'amount' => (int) round($amount * 100), // paise
                'currency' => $currency,
                'description' => $description,
            ], fn ($value) => $value !== null && $value !== ''),
        ]);
    }

    /**
     * POST /subscriptions for a Razorpay plan, renewing for $totalCount cycles. For a trial,
     * $startAt (unix time) delays the first regular charge and $upfrontPaise is charged at
     * checkout as an add-on.
     */
    public function createSubscription(string $razorpayPlanId, int $totalCount, array $notes = [], ?int $startAt = null, int $upfrontPaise = 0, string $upfrontName = 'Trial'): array
    {
        $payload = [
            'plan_id' => $razorpayPlanId,
            'total_count' => $totalCount,
            'quantity' => 1,
            'customer_notify' => 1,
            'notes' => $notes,
        ];

        if ($startAt !== null) {
            $payload['start_at'] = $startAt;
        }

        if ($upfrontPaise > 0) {
            $payload['addons'] = [['item' => ['name' => $upfrontName, 'amount' => $upfrontPaise, 'currency' => 'INR']]];
        }

        return $this->post('subscriptions', $payload);
    }

    public function fetchSubscription(string $subscriptionId): array
    {
        return $this->decode($this->http()->get(self::BASE_URL . 'subscriptions/' . $subscriptionId));
    }

    public function fetchPayment(string $paymentId): array
    {
        return $this->decode($this->http()->get(self::BASE_URL . 'payments/' . $paymentId));
    }

    /** A subscription's invoices (each charge, the upfront fee included), with their payment ids. */
    public function subscriptionInvoices(string $subscriptionId): array
    {
        $response = $this->http()->get(self::BASE_URL . 'invoices', ['subscription_id' => $subscriptionId, 'count' => 100]);

        return $this->decode($response)['items'] ?? [];
    }

    /** Stops renewing; with $atCycleEnd the paid period runs out first. */
    public function cancelSubscription(string $subscriptionId, bool $atCycleEnd = true): array
    {
        return $this->post('subscriptions/' . $subscriptionId . '/cancel', [
            'cancel_at_cycle_end' => $atCycleEnd ? 1 : 0,
        ]);
    }

    /** Checkout's razorpay_signature for a subscription: HMAC-SHA256 of "payment_id|subscription_id". */
    public function isValidPaymentSignature(string $paymentId, string $subscriptionId, string $signature): bool
    {
        $expected = hash_hmac('sha256', $paymentId . '|' . $subscriptionId, (string) config('services.razorpay.secret'));

        return hash_equals($expected, $signature);
    }

    /** X-Razorpay-Signature of a webhook: HMAC-SHA256 of the raw body with the webhook secret. */
    public function isValidWebhookSignature(string $body, string $signature): bool
    {
        $secret = (string) config('services.razorpay.webhook_secret');

        return $secret !== '' && hash_equals(hash_hmac('sha256', $body, $secret), $signature);
    }

    private function post(string $path, array $payload): array
    {
        return $this->decode($this->http()->post(self::BASE_URL . $path, $payload));
    }

    private function http(): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Razorpay is not configured (RAZORPAY_KEY / RAZORPAY_SECRET).');
        }

        return Http::withBasicAuth($this->keyId(), (string) config('services.razorpay.secret'))
            ->acceptJson()
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT);
    }

    private function decode($response): array
    {
        if (! $response->successful()) {
            $message = $response->json('error.description') ?: 'Razorpay request failed (HTTP ' . $response->status() . ').';
            throw new RuntimeException($message);
        }

        return (array) $response->json();
    }
}
