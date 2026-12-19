<?php

namespace App\Services;

use App\Exceptions\SubscriptionVerificationException;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Auto-renewing clinic subscriptions on Razorpay. The app opens checkout for a
 * subscription we create here and reports the result to verify(); renewals arrive by
 * webhook; reconcile() re-reads a subscription from Razorpay for anything missed.
 *
 * Trial: a plan with trial days lets a clinic that has never subscribed start billing
 * only at sign-up + trial days (Razorpay start_at), paying the plan's trial fee now
 * (a Razorpay add-on). The trial counts from the clinic's sign-up, not from purchase.
 */
class ClinicSubscriptionService
{
    /** Razorpay statuses after which the subscription no longer renews. */
    private const FINAL_STATUSES = ['halted', 'cancelled', 'completed', 'expired'];

    /** A subscription in one of these has its mandate set up. */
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
     * retry gets the same payable subscription back instead of a second one.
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
                'razorpay_mode' => $this->razorpay->mode(),
                'status' => $remote['status'] ?? 'created',
                'payment_status' => 'pending',
                'verification_status' => 'unsubmitted',
                'amount' => $plan->amount,
                'currency' => $plan->currency,
                'auto_renew' => true,
                'is_trial' => $offer !== null,
                'trial_end_at' => $offer ? $offer['trial_end'] : null,
            ])->load('plan');
        });
    }

    /**
     * The app's report after checkout. The signature should match payment_id|subscription_id
     * with our key secret; either way Razorpay itself must show this payment on one of this
     * subscription's invoices, captured, for the expected amount, with the mandate set up.
     * A bad signature is only refused (signature_mismatch) when Razorpay doesn't back it.
     * A repeat of an already verified payment returns the same result. Throws
     * SubscriptionVerificationException with a reason code otherwise; the subscription is
     * then left "submitted" so reconcile() can finish it once Razorpay confirms.
     */
    public function verify(ClinicSubscription $subscription, string $paymentId, string $signature): ClinicSubscription
    {
        if ($subscription->verification_status === 'verified' && $subscription->payments()->where('razorpay_payment_id', $paymentId)->exists()) {
            return $subscription->fresh(['plan']);
        }

        if ($subscription->verification_status === 'unsubmitted') {
            $subscription->verification_status = 'submitted';
            $subscription->save();
        }

        $signatureValid = $this->razorpay->isValidPaymentSignature($paymentId, $subscription->razorpay_subscription_id, $signature);

        if (! $signatureValid) {
            // Still ask Razorpay itself (with our secret), as reconcile() would: a real payment on
            // this subscription is confirmed now instead of minutes later. The log shows the cause.
            Log::warning('Razorpay checkout signature did not match; confirming the payment with Razorpay directly.', [
                'clinic_subscription_id' => $subscription->id,
                'razorpay_subscription_id' => $subscription->razorpay_subscription_id,
                'payment_id' => $paymentId,
                'razorpay_mode' => $this->razorpay->mode(),
                'subscription_mode' => $subscription->razorpay_mode,
            ]);
        }

        try {
            $this->confirmWithRazorpay($subscription, $paymentId);
        } catch (SubscriptionVerificationException $e) {
            // Neither the signature nor Razorpay ties this payment to this subscription.
            if (! $signatureValid && $e->reason === 'payment_mismatch') {
                throw new SubscriptionVerificationException(
                    'signature_mismatch',
                    'Payment verification failed: the signature does not match this payment and subscription. If money was deducted it will be confirmed with Razorpay automatically.'
                );
            }

            throw $e;
        }

        return $subscription->fresh(['plan']);
    }

    /**
     * Re-reads a subscription from Razorpay (no app input): records any paid invoice we
     * don't have yet and copies the status and dates. For the scheduled job, the
     * subscriptions:reconcile command and missed webhooks.
     *
     * @return bool whether anything changed
     */
    public function reconcile(ClinicSubscription $subscription): bool
    {
        $before = [$subscription->status, $subscription->payment_status, $subscription->verification_status, $subscription->end_date?->timestamp];

        $remote = $this->razorpay->fetchSubscription($subscription->razorpay_subscription_id);
        $paid = collect($this->razorpay->subscriptionInvoices($subscription->razorpay_subscription_id))
            ->where('status', 'paid')
            ->filter(fn ($invoice) => ! empty($invoice['payment_id']))
            ->sortBy('paid_at');

        DB::transaction(function () use ($subscription, $remote, $paid) {
            foreach ($paid as $invoice) {
                $this->recordPayment($subscription, $invoice['payment_id'], $invoice['amount'] / 100, $invoice['currency'] ?? 'INR',
                    Carbon::createFromTimestamp($invoice['paid_at'] ?? time()), $this->periodFor($subscription, $remote, $invoice));
            }

            if ($paid->isNotEmpty() && in_array($remote['status'] ?? null, self::CONFIRMED_STATUSES, true)) {
                $subscription->verification_status = 'verified';
            }

            $this->sync($subscription, $remote);
        });

        $subscription->refresh();

        return $before !== [$subscription->status, $subscription->payment_status, $subscription->verification_status, $subscription->end_date?->timestamp];
    }

    /** Stops auto-renewal; the paid period (or trial) runs to its end date. */
    public function stopRenewal(ClinicSubscription $subscription): ClinicSubscription
    {
        // In the trial Razorpay holds the mandate (authenticated) but no billing cycle has
        // started, so it can't cancel "at cycle end". Cancel now instead: no charge is taken
        // when the trial ends, and access stays until end_date (the trial end) as it is ours.
        $status = $this->razorpay->fetchSubscription($subscription->razorpay_subscription_id)['status'] ?? $subscription->status;
        $atCycleEnd = ! in_array($status, ['created', 'authenticated'], true);

        $remote = $this->razorpay->cancelSubscription($subscription->razorpay_subscription_id, $atCycleEnd);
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
                    isset($payment['created_at']) ? Carbon::createFromTimestamp($payment['created_at']) : Carbon::now(),
                    $this->periodFor($subscription, $remote, null)
                );
                $subscription->verification_status = 'verified';
            }

            if (in_array($event, ['subscription.pending', 'subscription.halted'], true)) {
                $subscription->payment_status = 'failed'; // a renewal charge failed
            }

            $this->sync($subscription, $remote);
        });
    }

    /**
     * Razorpay's word on the payment the app reported: it must be on one of this
     * subscription's paid invoices, captured, in INR, for the expected amount (the trial
     * fee for a trial, else the plan price), with the subscription's mandate set up.
     */
    private function confirmWithRazorpay(ClinicSubscription $subscription, string $paymentId): void
    {
        try {
            $remote = $this->razorpay->fetchSubscription($subscription->razorpay_subscription_id);
            $invoice = collect($this->razorpay->subscriptionInvoices($subscription->razorpay_subscription_id))->firstWhere('payment_id', $paymentId);
            $payment = $this->razorpay->fetchPayment($paymentId);
        } catch (RuntimeException $e) {
            report($e);
            throw new SubscriptionVerificationException('provider_unavailable', 'Could not reach Razorpay to confirm the payment. It will be confirmed automatically; please check again in a few minutes.', 503);
        }

        if (! $invoice) {
            throw new SubscriptionVerificationException('payment_mismatch', 'This payment does not belong to this subscription.');
        }

        if (! in_array($payment['status'] ?? null, ['captured', 'authorized'], true)) {
            throw new SubscriptionVerificationException('payment_not_captured', 'Razorpay has not completed this payment yet (status: ' . ($payment['status'] ?? 'unknown') . ').');
        }

        $expected = $subscription->is_trial ? (int) round($subscription->plan->trial_fee * 100) : (int) round($subscription->amount * 100);
        if (($payment['currency'] ?? 'INR') !== 'INR' || (int) ($payment['amount'] ?? 0) !== $expected) {
            throw new SubscriptionVerificationException('amount_mismatch', 'The payment amount does not match this plan.');
        }

        if (! in_array($remote['status'] ?? null, self::CONFIRMED_STATUSES, true)) {
            throw new SubscriptionVerificationException('mandate_pending', 'The auto-pay mandate is not set up yet (status: ' . ($remote['status'] ?? 'unknown') . '). It will be confirmed automatically.', 409);
        }

        DB::transaction(function () use ($subscription, $paymentId, $payment, $remote, $invoice) {
            $this->recordPayment($subscription, $paymentId, $payment['amount'] / 100, $payment['currency'] ?? 'INR',
                isset($payment['created_at']) ? Carbon::createFromTimestamp($payment['created_at']) : Carbon::now(),
                $this->periodFor($subscription, $remote, $invoice));
            $subscription->verification_status = 'verified';
            $this->sync($subscription, $remote);
        });
    }

    /**
     * The access period a payment pays for: the trial (now → trial end) for the upfront
     * fee, else Razorpay's billing period for that invoice or the current one.
     *
     * @return array{0: ?Carbon, 1: ?Carbon, 2: bool} [start, end, is_trial]
     */
    private function periodFor(ClinicSubscription $subscription, array $remote, ?array $invoice): array
    {
        $isUpfront = $subscription->is_trial && $subscription->trial_end_at
            && ($invoice === null ? empty($remote['current_start']) : empty($invoice['billing_start']));

        if ($isUpfront) {
            return [$subscription->start_date, $subscription->trial_end_at, true]; // no start yet: recordPayment uses the payment time
        }

        $start = $invoice['billing_start'] ?? $remote['current_start'] ?? null;
        $end = $invoice['billing_end'] ?? $remote['current_end'] ?? null;

        return [$start ? Carbon::createFromTimestamp($start) : null, $end ? Carbon::createFromTimestamp($end) : null, false];
    }

    /** Records a payment once (the webhook, verify and reconcile can all see it) and marks the subscription paid. */
    private function recordPayment(ClinicSubscription $subscription, string $paymentId, float $amount, string $currency, Carbon $paidAt, array $period): void
    {
        [$periodStart, $periodEnd, $isTrial] = $period;
        $periodStart = $periodStart ?? $paidAt;

        SubscriptionPayment::firstOrCreate(
            ['razorpay_payment_id' => $paymentId],
            [
                'clinic_subscription_id' => $subscription->id,
                'amount' => $amount,
                'currency' => $currency,
                'status' => 'captured',
                'paid_at' => $paidAt,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'is_trial' => $isTrial,
            ]
        );

        $subscription->payment_status = 'paid';
        $subscription->last_payment_id = $paymentId;
        $subscription->start_date = $subscription->start_date ?? $periodStart; // access starts when first paid, even if confirmed later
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
