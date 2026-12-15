<?php

namespace App\Services;

use App\Models\ClinicSubscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Auto-renewing clinic subscriptions on Razorpay. The app opens checkout for a
 * subscription we create here; the first payment is confirmed by the app (signature
 * check) and every renewal arrives by webhook. Both end up in sync() / recordPayment().
 */
class ClinicSubscriptionService
{
    /** Razorpay statuses after which the subscription no longer renews. */
    private const FINAL_STATUSES = ['halted', 'cancelled', 'completed', 'expired'];

    public function __construct(private RazorpayClient $razorpay)
    {
    }

    /** Creates the Razorpay subscription the app opens checkout with. */
    public function start(User $user, SubscriptionPlan $plan): ClinicSubscription
    {
        $remote = $this->razorpay->createSubscription($plan->razorpay_plan_id, $plan->total_count, [
            'user_id' => (string) $user->id,
            'clinic_id' => (string) ($user->clinic_id ?? ''),
            'plan_id' => (string) $plan->id,
        ]);

        return ClinicSubscription::create([
            'user_id' => $user->id,
            'clinic_id' => $user->clinic_id,
            'plan_id' => $plan->id,
            'razorpay_subscription_id' => $remote['id'],
            'status' => $remote['status'] ?? 'created',
            'payment_status' => 'pending',
            'amount' => $plan->amount,
            'currency' => $plan->currency,
            'auto_renew' => true,
        ]);
    }

    /**
     * The app's confirmation after checkout: the signature proves Razorpay took the
     * payment, then the subscription's dates come from Razorpay itself.
     */
    public function confirmPayment(ClinicSubscription $subscription, string $paymentId, string $signature): ClinicSubscription
    {
        if (! $this->razorpay->isValidPaymentSignature($paymentId, $subscription->razorpay_subscription_id, $signature)) {
            throw new RuntimeException('Payment could not be verified. Please contact support if money was deducted.');
        }

        try {
            $remote = $this->razorpay->fetchSubscription($subscription->razorpay_subscription_id);
        } catch (RuntimeException $e) {
            // The payment is proven; the webhook will correct the dates if this guess is off.
            report($e);
            $remote = ['status' => 'active'];
        }

        return DB::transaction(function () use ($subscription, $paymentId, $remote) {
            $this->recordPayment($subscription, $paymentId, $subscription->amount, $subscription->currency, Carbon::now());
            $this->sync($subscription, $remote);

            return $subscription->fresh(['plan']);
        });
    }

    /** Stops auto-renewal; the paid period runs to its end date. */
    public function stopRenewal(ClinicSubscription $subscription): ClinicSubscription
    {
        $remote = $this->razorpay->cancelSubscription($subscription->razorpay_subscription_id, true);
        $subscription->auto_renew = false;
        $subscription->cancelled_at = Carbon::now();
        $subscription->save();
        $this->sync($subscription, $remote);

        return $subscription->fresh(['plan']);
    }

    /**
     * A Razorpay webhook event. Renewals (subscription.charged) add a payment and move
     * the dates on; other subscription events only update the status.
     */
    public function handleWebhook(string $event, array $payload): void
    {
        $remote = $payload['subscription']['entity'] ?? null;
        if (! is_array($remote) || empty($remote['id'])) {
            return;
        }

        $subscription = ClinicSubscription::where('razorpay_subscription_id', $remote['id'])->first();
        if (! $subscription) {
            return; // not one of ours
        }

        DB::transaction(function () use ($event, $payload, $remote, $subscription) {
            $payment = $payload['payment']['entity'] ?? null;

            if ($event === 'subscription.charged' && is_array($payment) && ! empty($payment['id'])) {
                $this->recordPayment(
                    $subscription,
                    $payment['id'],
                    isset($payment['amount']) ? $payment['amount'] / 100 : $subscription->amount,
                    $payment['currency'] ?? $subscription->currency,
                    isset($payment['created_at']) ? Carbon::createFromTimestamp($payment['created_at']) : Carbon::now()
                );
            }

            if (in_array($event, ['subscription.pending', 'subscription.halted'], true)) {
                $subscription->payment_status = 'failed'; // a renewal charge failed
            }

            $this->sync($subscription, $remote);
        });
    }

    /** Records a payment once (a webhook can repeat) and marks the subscription paid. */
    private function recordPayment(ClinicSubscription $subscription, string $paymentId, float $amount, string $currency, Carbon $paidAt): void
    {
        SubscriptionPayment::firstOrCreate(
            ['razorpay_payment_id' => $paymentId],
            [
                'clinic_subscription_id' => $subscription->id,
                'amount' => $amount,
                'currency' => $currency,
                'status' => 'captured',
                'paid_at' => $paidAt,
            ]
        );

        $subscription->payment_status = 'paid';
        $subscription->last_payment_id = $paymentId;
    }

    /** Copies Razorpay's status and current billing period onto our record. */
    private function sync(ClinicSubscription $subscription, array $remote): void
    {
        if (! empty($remote['status'])) {
            $subscription->status = $remote['status'];
        }

        if (! empty($remote['current_start'])) {
            $subscription->start_date = $subscription->start_date ?? Carbon::createFromTimestamp($remote['current_start']);
        }

        if (! empty($remote['current_end'])) {
            $subscription->end_date = Carbon::createFromTimestamp($remote['current_end']);
        } elseif ($subscription->payment_status === 'paid' && $subscription->end_date === null) {
            // Paid but Razorpay gave no period: one cycle from now.
            $subscription->start_date = $subscription->start_date ?? Carbon::now();
            $subscription->end_date = $subscription->plan->cycleEnd($subscription->start_date);
        }

        if (in_array($subscription->status, self::FINAL_STATUSES, true)) {
            $subscription->auto_renew = false;
            $subscription->cancelled_at = $subscription->cancelled_at ?? ($subscription->status === 'cancelled' ? Carbon::now() : null);
        }

        $subscription->save();
    }
}
