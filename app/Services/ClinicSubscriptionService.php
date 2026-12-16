<?php

namespace App\Services;

use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Auto-renewing clinic subscriptions on Razorpay. The app opens checkout for a
 * subscription we create here; the first payment is confirmed by the app (signature,
 * then Razorpay's own payment and mandate status) and every renewal arrives by webhook.
 *
 * Trial: a plan with trial days lets a clinic that has never subscribed start billing
 * only at sign-up + trial days (Razorpay start_at), paying the plan's trial fee now
 * (a Razorpay add-on). The trial counts from the clinic's sign-up, not from purchase.
 */
class ClinicSubscriptionService
{
    /** Razorpay statuses after which the subscription no longer renews. */
    private const FINAL_STATUSES = ['halted', 'cancelled', 'completed', 'expired'];

    /** A subscription in one of these has its mandate set up and the first payment taken. */
    private const CONFIRMED_STATUSES = ['authenticated', 'active'];

    public function __construct(private RazorpayClient $razorpay)
    {
    }

    /**
     * The trial this clinic can still take on this plan, or null: the plan offers one,
     * the clinic has never paid for a subscription, and sign-up + trial days is ahead.
     *
     * @return array{trial_days: int, upfront_paise: int, trial_end: Carbon}|null
     */
    public function trialOffer(?Clinic $clinic, SubscriptionPlan $plan): ?array
    {
        if (! $clinic || $plan->trial_days < 1) {
            return null;
        }

        $trialEnd = $clinic->created_at->copy()->addDays($plan->trial_days);

        // Razorpay needs start_at a little in the future; a trial ending within the hour isn't worth it.
        if ($trialEnd->lte(Carbon::now()->addHour())) {
            return null;
        }

        $alreadyPaid = ClinicSubscription::where('clinic_id', $clinic->id)->where('payment_status', '!=', 'pending')->exists();

        return $alreadyPaid ? null : [
            'trial_days' => $plan->trial_days,
            'upfront_paise' => (int) round($plan->trial_fee * 100),
            'trial_end' => $trialEnd,
        ];
    }

    /**
     * The Razorpay subscription the app opens checkout with. One at a time per clinic: a
     * retry gets the same pending subscription back instead of a second one.
     */
    public function start(User $user, SubscriptionPlan $plan): ClinicSubscription
    {
        return DB::transaction(function () use ($user, $plan) {
            $clinic = Clinic::whereKey($user->clinic_id)->lockForUpdate()->first();
            $offer = $this->trialOffer($clinic, $plan);

            $pending = ClinicSubscription::with('plan')
                ->where('clinic_id', $clinic->id)
                ->where('plan_id', $plan->id)
                ->where('payment_status', 'pending')
                ->where('status', 'created')
                ->where('is_trial', $offer !== null)
                ->latest('id')
                ->first();

            // Reuse only if it still has the same terms (the trial end can't move).
            if ($pending && ($offer === null || $pending->trial_end_at?->equalTo($offer['trial_end']))) {
                return $pending;
            }

            $remote = $this->razorpay->createSubscription(
                $plan->razorpay_plan_id,
                $plan->total_count,
                [
                    'user_id' => (string) $user->id,
                    'clinic_id' => (string) $clinic->id,
                    'plan_id' => (string) $plan->id,
                ],
                $offer ? $offer['trial_end']->getTimestamp() : null,
                $offer ? $offer['upfront_paise'] : 0,
                $plan->name . ' trial'
            );

            return ClinicSubscription::create([
                'user_id' => $user->id,
                'clinic_id' => $clinic->id,
                'plan_id' => $plan->id,
                'razorpay_subscription_id' => $remote['id'],
                'status' => $remote['status'] ?? 'created',
                'payment_status' => 'pending',
                'amount' => $plan->amount,
                'currency' => $plan->currency,
                'auto_renew' => true,
                'is_trial' => $offer !== null,
                'trial_end_at' => $offer ? $offer['trial_end'] : null,
            ])->load('plan');
        });
    }

    /**
     * The app's confirmation after checkout. The signature proves the checkout came from
     * Razorpay; access starts only once Razorpay itself reports the payment taken and the
     * subscription's mandate set up.
     */
    public function confirmPayment(ClinicSubscription $subscription, string $paymentId, string $signature): ClinicSubscription
    {
        if (! $this->razorpay->isValidPaymentSignature($paymentId, $subscription->razorpay_subscription_id, $signature)) {
            throw new RuntimeException('Payment could not be verified. Please contact support if money was deducted.');
        }

        try {
            $payment = $this->razorpay->fetchPayment($paymentId);
            $remote = $this->razorpay->fetchSubscription($subscription->razorpay_subscription_id);
        } catch (RuntimeException $e) {
            report($e);
            throw new RuntimeException('Could not confirm the payment with Razorpay right now. Please try again in a minute.');
        }

        if (! in_array($payment['status'] ?? null, ['captured', 'authorized'], true)) {
            throw new RuntimeException('Razorpay has not completed this payment (status: ' . ($payment['status'] ?? 'unknown') . ').');
        }

        if (! in_array($remote['status'] ?? null, self::CONFIRMED_STATUSES, true)) {
            throw new RuntimeException('The subscription mandate is not set up yet (status: ' . ($remote['status'] ?? 'unknown') . '). Please try again in a minute.');
        }

        return DB::transaction(function () use ($subscription, $paymentId, $payment, $remote) {
            $this->recordPayment(
                $subscription,
                $paymentId,
                isset($payment['amount']) ? $payment['amount'] / 100 : $subscription->amount,
                $payment['currency'] ?? $subscription->currency,
                isset($payment['created_at']) ? Carbon::createFromTimestamp($payment['created_at']) : Carbon::now()
            );
            $this->sync($subscription, $remote);

            return $subscription->fresh(['plan']);
        });
    }

    /** Stops auto-renewal; the paid period (or trial) runs to its end date. */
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
     * A Razorpay webhook event, applied once per event id. Renewals (subscription.charged)
     * add a payment and move the dates on; other subscription events update the status.
     */
    public function handleWebhook(string $eventId, string $event, array $payload): void
    {
        $remote = $payload['subscription']['entity'] ?? null;
        if (! is_array($remote) || empty($remote['id'])) {
            return;
        }

        $subscription = ClinicSubscription::with('plan')->where('razorpay_subscription_id', $remote['id'])->first();
        if (! $subscription) {
            return; // not one of ours
        }

        DB::transaction(function () use ($eventId, $event, $payload, $remote, $subscription) {
            if ($eventId !== '') {
                try {
                    DB::table('razorpay_webhook_events')->insert(['event_id' => $eventId, 'event' => $event, 'created_at' => Carbon::now()]);
                } catch (QueryException) {
                    return; // already applied
                }
            }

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

    /** Records a payment once and marks the subscription paid. */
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

    /**
     * Copies Razorpay's status and access period onto our record. Paid periods come from
     * current_start/current_end; during a trial there is none yet, and access runs until
     * the first regular charge (start_at).
     */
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
            $subscription->start_date = $subscription->start_date ?? Carbon::now();
            $trialEnd = $subscription->trial_end_at
                ?? (! empty($remote['start_at']) && $remote['start_at'] > time() ? Carbon::createFromTimestamp($remote['start_at']) : null);

            // Trial: until the first regular charge. Otherwise one billing cycle.
            $subscription->end_date = $trialEnd ?? $subscription->plan->cycleEnd($subscription->start_date);
        }

        if (in_array($subscription->status, self::FINAL_STATUSES, true)) {
            $subscription->auto_renew = false;
            $subscription->cancelled_at = $subscription->cancelled_at ?? ($subscription->status === 'cancelled' ? Carbon::now() : null);
        }

        $subscription->save();
    }
}
