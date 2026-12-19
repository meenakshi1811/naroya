<?php

namespace App\Http\Controllers;

use App\Exceptions\SubscriptionVerificationException;
use App\Models\ClinicSubscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\ClinicSubscriptionService;
use App\Services\RazorpayClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Doctor-app APIs for a clinic's auto-renewing Razorpay subscription:
 * list plans → create (get a Razorpay subscription_id) → pay in Razorpay checkout →
 * verify → read details. Renewals arrive by webhook; subscriptions:reconcile catches up.
 */
class SubscriptionController extends Controller
{
    public function __construct(
        private ClinicSubscriptionService $subscriptions,
        private RazorpayClient $razorpay
    ) {
    }

    /**
     * GET /api/subscription/plans: the plans on sale, as a list in data. A plan whose
     * trial the clinic can still take carries trial_days and upfront_paise.
     */
    public function plans(Request $request): JsonResponse
    {
        $clinic = $request->user()->clinic;

        $plans = $this->plansOnSale()
            ->orderBy('amount')
            ->get()
            ->map(fn (SubscriptionPlan $plan) => $plan->toApi($this->subscriptions->trialOffer($clinic, $plan)))
            ->values();

        return $this->success($plans);
    }

    /**
     * POST /api/subscription/create with plan_id: creates the Razorpay subscription and
     * returns what Razorpay checkout needs (key and subscription_id). A retry returns the
     * same payable subscription.
     */
    public function create(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->ownerCheck($user)) {
            return $denied;
        }

        $plan = $this->findPlan($request->input('plan_id'));
        if (! $plan) {
            return $this->error($request->filled('plan_id') ? 'This plan is not available.' : 'plan_id is required.', 400, 'plan_unavailable');
        }

        $current = $this->currentSubscription($user);
        if ($current && $current->isActive()) {
            return $this->error('Your clinic already has an active subscription until ' . $current->end_date->format('d M Y') . '.', 409, 'already_subscribed');
        }

        if ($current && $current->verification_status === 'submitted' && ! $current->isExpired()) {
            return $this->error('Your last payment is still being confirmed with Razorpay. Please check again in a few minutes.', 409, 'verification_pending');
        }

        try {
            $subscription = $this->subscriptions->start($user, $plan);
        } catch (RuntimeException $e) {
            report($e);

            return $this->error('Could not start the subscription: ' . $e->getMessage(), 503, 'provider_unavailable');
        }

        $trial = $subscription->is_trial ? [
            'trial_days' => $plan->trial_days,
            'upfront_paise' => (int) round($plan->trial_fee * 100),
            'trial_end' => $subscription->trial_end_at,
        ] : null;

        return $this->success([
            'razorpay_key' => $this->razorpay->keyId(),
            'subscription_id' => $subscription->razorpay_subscription_id,
            'local_subscription_id' => $subscription->id,
            'is_trial' => (bool) $subscription->is_trial,
            'plan' => $plan->toApi($trial),
            'name' => trim($user->name . ' ' . ($user->surname ?? '')),
            'email' => $user->email,
            'contact' => $user->phoneNumber,
        ], 'Subscription created. Open Razorpay checkout with this subscription_id.');
    }

    /**
     * POST /api/subscription/verify with plan_id, payment_id, subscription_id and signature
     * (razorpay_payment_id, razorpay_subscription_id and razorpay_signature from checkout).
     * Failures carry a reason code and a reference for support.
     */
    public function verify(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->ownerCheck($user)) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'plan_id' => 'required',
            'subscription_id' => 'required|string|starts_with:sub_|max:100',
            'payment_id' => 'required|string|starts_with:pay_|max:100',
            'signature' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);

        if ($validator->fails()) {
            return $this->error('plan_id, subscription_id (sub_…), payment_id (pay_…) and signature (64 hex characters) are required.', 422, 'validation_failed');
        }

        // The stored subscription must be this clinic's, for this plan.
        $plan = $this->findPlan($request->input('plan_id'), onSaleOnly: false);
        $subscription = ClinicSubscription::with('plan')
            ->where('clinic_id', $user->clinic_id)
            ->where('razorpay_subscription_id', $request->input('subscription_id'))
            ->first();

        if (! $subscription || ! $plan || (int) $subscription->plan_id !== (int) $plan->id) {
            return $this->error('Subscription not found for this plan.', 404, 'subscription_not_found');
        }

        try {
            $subscription = $this->subscriptions->verify($subscription, $request->input('payment_id'), $request->input('signature'));
        } catch (SubscriptionVerificationException $e) {
            $reference = (string) Str::uuid();
            Log::warning('Subscription verification failed.', [
                'reference' => $reference,
                'reason' => $e->reason,
                'clinic_subscription_id' => $subscription->id,
                'razorpay_subscription_id' => $subscription->razorpay_subscription_id,
                'payment_id' => $request->input('payment_id'),
            ]);

            return response()->json([
                'success' => false,
                'code' => $e->reason,
                'message' => $e->getMessage(),
                'reference' => $reference,
                'data' => $this->detailsFor($subscription->fresh(['plan'])),
            ], $e->status);
        }

        return $this->success($this->detailsFor($subscription), 'Payment verified. Your subscription is active.');
    }

    /** GET /api/subscription/details: the clinic's current subscription with its payment history, or null. */
    public function details(Request $request): JsonResponse
    {
        $subscription = $this->currentSubscription($request->user());

        return $this->success(
            $subscription ? $this->detailsFor($subscription) : null,
            $subscription ? 'success' : 'No subscription yet.'
        );
    }

    /** POST /api/subscription/cancel: stops auto-pay at the cycle end; access stays until end_date. */
    public function cancel(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->ownerCheck($user)) {
            return $denied;
        }

        $subscription = $this->currentSubscription($user);

        if (! $subscription || ! $subscription->isActive()) {
            return $this->error('You have no active subscription.', 400, 'not_active');
        }

        if (! $subscription->auto_renew) {
            return $this->error('Auto-pay is already off.', 400, 'already_cancelled');
        }

        try {
            $subscription = $this->subscriptions->stopRenewal($subscription);
        } catch (RuntimeException $e) {
            report($e);

            return $this->error('Could not turn off auto-pay: ' . $e->getMessage(), 503, 'provider_unavailable');
        }

        return $this->success($this->detailsFor($subscription), 'Auto-pay is off. Your plan stays active until ' . $subscription->end_date?->format('d M Y') . '.');
    }

    /**
     * The clinic's subscription that matters: the newest one paid for (or being
     * confirmed), else the newest (a checkout not finished yet).
     */
    private function currentSubscription(User $user): ?ClinicSubscription
    {
        return ClinicSubscription::with('plan')
            ->when($user->clinic_id, fn ($query) => $query->where('clinic_id', $user->clinic_id), fn ($query) => $query->where('user_id', $user->id))
            ->orderByRaw("payment_status = 'pending' AND verification_status = 'unsubmitted'")
            ->orderByDesc('id')
            ->first();
    }

    /** Details plus one history entry per paid period (trial and each charge), newest first. */
    private function detailsFor(ClinicSubscription $subscription): array
    {
        $history = SubscriptionPayment::query()
            ->join('clinic_subscriptions', 'clinic_subscriptions.id', '=', 'subscription_payments.clinic_subscription_id')
            ->leftJoin('subscription_plans', 'subscription_plans.id', '=', 'clinic_subscriptions.plan_id')
            ->where('clinic_subscriptions.clinic_id', $subscription->clinic_id)
            ->orderByDesc('subscription_payments.paid_at')
            ->get([
                'subscription_payments.*',
                'clinic_subscriptions.razorpay_subscription_id',
                'clinic_subscriptions.trial_end_at',
                'subscription_plans.name as plan_name',
            ])
            ->map(fn ($payment) => [
                'subscription_id' => (int) $payment->clinic_subscription_id,
                'razorpay_subscription_id' => $payment->razorpay_subscription_id,
                'plan_name' => $payment->plan_name,
                'payment_id' => $payment->razorpay_payment_id,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'paid_at' => ClinicSubscription::iso($payment->paid_at),
                'start_date' => ClinicSubscription::iso($payment->period_start),
                'end_date' => ClinicSubscription::iso($payment->period_end),
                'is_trial' => (bool) $payment->is_trial,
                'trial_end' => $payment->is_trial && $payment->trial_end_at ? ClinicSubscription::iso(\Carbon\Carbon::parse($payment->trial_end_at)) : null,
            ])
            ->values()
            ->all();

        return $subscription->toApi($this->razorpay->keyId(), $history);
    }

    /** Only the clinic's own doctor (signed up through the clinic sign-up) buys a plan. */
    private function ownerCheck($user): ?JsonResponse
    {
        if ($user->isEmployee()) {
            return $this->error('Only the clinic owner can manage the subscription.', 403, 'not_owner');
        }

        if (! $user->clinic_id) {
            return $this->error('Please add your clinic details first.', 400, 'clinic_required');
        }

        return null;
    }

    /** Plans on sale in the Razorpay account (test or live) whose keys are configured. */
    private function plansOnSale()
    {
        return SubscriptionPlan::where('is_active', true)
            ->whereNotNull('razorpay_plan_id')
            ->where('razorpay_mode', $this->razorpay->mode());
    }

    /** By our numeric plan_id or by its Razorpay plan id (plan_…). */
    private function findPlan($planId, bool $onSaleOnly = true): ?SubscriptionPlan
    {
        if ($planId === null || $planId === '') {
            return null;
        }

        $query = $onSaleOnly ? $this->plansOnSale() : SubscriptionPlan::query();

        return ctype_digit((string) $planId)
            ? $query->find((int) $planId)
            : $query->where('razorpay_plan_id', (string) $planId)->first();
    }

    private function success($data, string $message = 'success'): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], 200);
    }

    private function error(string $message, int $status = 400, ?string $code = null): JsonResponse
    {
        return response()->json(array_filter([
            'success' => false,
            'code' => $code,
            'message' => $message,
            'data' => ['error' => $message],
        ], fn ($value) => $value !== null), $status);
    }
}
