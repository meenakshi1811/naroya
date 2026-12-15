<?php

namespace App\Http\Controllers;

use App\Models\ClinicSubscription;
use App\Models\SubscriptionPlan;
use App\Services\ClinicSubscriptionService;
use App\Services\RazorpayClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * Doctor-app APIs for a clinic owner's auto-renewing Razorpay subscription:
 * list plans → create (get a Razorpay subscription_id) → pay in Razorpay checkout →
 * verify → read details. Renewals after that arrive by webhook.
 */
class SubscriptionController extends Controller
{
    public function __construct(
        private ClinicSubscriptionService $subscriptions,
        private RazorpayClient $razorpay
    ) {
    }

    /** GET /api/subscription/plans: the plans on sale. */
    public function plans(): JsonResponse
    {
        $plans = SubscriptionPlan::where('is_active', true)
            ->whereNotNull('razorpay_plan_id')
            ->orderBy('amount')
            ->get()
            ->map(fn (SubscriptionPlan $plan) => $plan->toApi())
            ->values();

        return $this->success(['plans' => $plans]);
    }

    /**
     * POST /api/subscription/create with plan_id: creates the Razorpay subscription and
     * returns what Razorpay checkout needs (key and subscription_id).
     */
    public function create(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->ownerCheck($user)) {
            return $denied;
        }

        $validator = Validator::make($request->all(), ['plan_id' => 'required|integer']);
        if ($validator->fails()) {
            return $this->error('plan_id is required.');
        }

        $plan = SubscriptionPlan::where('is_active', true)->whereNotNull('razorpay_plan_id')->find((int) $request->input('plan_id'));
        if (! $plan) {
            return $this->error('This plan is not available.');
        }

        $current = $this->currentSubscription($user->id);
        if ($current && $current->isActive() && $current->auto_renew) {
            return $this->error('You already have an active subscription that renews automatically.');
        }

        try {
            $subscription = $this->subscriptions->start($user, $plan);
        } catch (RuntimeException $e) {
            report($e);

            return $this->error('Could not start the subscription: ' . $e->getMessage());
        }

        return $this->success([
            'razorpay_key' => $this->razorpay->keyId(),
            'subscription_id' => $subscription->razorpay_subscription_id,
            'plan' => $plan->toApi(),
            'name' => trim($user->name . ' ' . ($user->surname ?? '')),
            'email' => $user->email,
            'contact' => $user->phoneNumber,
        ], 'Subscription created. Open Razorpay checkout with this subscription_id.');
    }

    /**
     * POST /api/subscription/verify with plan_id, payment_id, subscription_id and signature
     * (razorpay_payment_id, razorpay_subscription_id and razorpay_signature from checkout).
     */
    public function verify(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->ownerCheck($user)) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'plan_id' => 'required|integer',
            'payment_id' => 'required|string|max:100',
            'subscription_id' => 'required|string|max:100',
            'signature' => 'required|string|max:200',
        ]);

        if ($validator->fails()) {
            return $this->error('plan_id, payment_id, subscription_id and signature are required.');
        }

        $subscription = ClinicSubscription::with('plan')
            ->where('user_id', $user->id)
            ->where('razorpay_subscription_id', $request->input('subscription_id'))
            ->first();

        if (! $subscription || (int) $subscription->plan_id !== (int) $request->input('plan_id')) {
            return $this->error('Subscription not found for this plan.');
        }

        try {
            $subscription = $this->subscriptions->confirmPayment($subscription, $request->input('payment_id'), $request->input('signature'));
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage());
        }

        return $this->success($subscription->toApi(), 'Payment successful. Your subscription is active.');
    }

    /** GET /api/subscription/details: the user's current subscription, or null if none yet. */
    public function details(Request $request): JsonResponse
    {
        $subscription = $this->currentSubscription($request->user()->id);

        return $this->success(
            $subscription ? $subscription->toApi() : null,
            $subscription ? 'success' : 'No subscription yet.'
        );
    }

    /** POST /api/subscription/cancel: stops auto-renewal; the paid period still runs to its end date. */
    public function cancel(Request $request): JsonResponse
    {
        $subscription = $this->currentSubscription($request->user()->id);

        if (! $subscription || ! $subscription->isActive()) {
            return $this->error('You have no active subscription.');
        }

        if (! $subscription->auto_renew) {
            return $this->error('Auto-renew is already off.');
        }

        try {
            $subscription = $this->subscriptions->stopRenewal($subscription);
        } catch (RuntimeException $e) {
            report($e);

            return $this->error('Could not cancel auto-renew: ' . $e->getMessage());
        }

        return $this->success($subscription->toApi(), 'Auto-renew is off. Your plan stays active until ' . $subscription->end_date?->format('d M Y') . '.');
    }

    /**
     * The subscription that matters: the newest one that has been paid for, or else the
     * newest (an unpaid checkout the user abandoned).
     */
    private function currentSubscription(int $userId): ?ClinicSubscription
    {
        return ClinicSubscription::with('plan')
            ->where('user_id', $userId)
            ->orderByRaw("payment_status = 'pending'")
            ->orderByDesc('id')
            ->first();
    }

    /** Only the clinic's own doctor (signed up through the clinic sign-up) buys a plan. */
    private function ownerCheck($user): ?JsonResponse
    {
        if ($user->isEmployee()) {
            return $this->error('Only the clinic owner can manage the subscription.', 403);
        }

        if (! $user->clinic_id) {
            return $this->error('Please add your clinic details first.');
        }

        return null;
    }

    private function success($data, string $message = 'success'): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => $data], 200);
    }

    private function error(string $message, int $status = 400): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => ['error' => $message]], $status);
    }
}
