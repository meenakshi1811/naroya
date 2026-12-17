<?php

use App\Models\SubscriptionPlan;
use App\Services\RazorpayClient;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * The two plans clinics start with, created in the Razorpay account whose keys are
     * configured (as the admin "New plan" button does) and saved with their trial terms.
     * A plan that already exists for that account is left alone, so this can run again.
     */
    private const PLANS = [
        ['name' => 'Clinic Queue Monthly', 'amount' => 999, 'period' => 'monthly'],
        ['name' => 'Clinic Queue Yearly', 'amount' => 9999, 'period' => 'yearly'],
    ];

    private const TRIAL_DAYS = 30;
    private const TRIAL_FEE = 199;

    public function up(): void
    {
        $razorpay = app(RazorpayClient::class);

        if (! $razorpay->isConfigured()) {
            throw new RuntimeException('Set RAZORPAY_KEY and RAZORPAY_SECRET in .env (then php artisan config:clear) before running this migration.');
        }

        foreach (self::PLANS as $plan) {
            $exists = SubscriptionPlan::where('name', $plan['name'])
                ->where('razorpay_mode', $razorpay->mode())
                ->exists();

            if ($exists) {
                continue;
            }

            $remote = $razorpay->createPlan($plan['name'], $plan['amount'], 'INR', $plan['period'], 1);

            SubscriptionPlan::create([
                'name' => $plan['name'],
                'amount' => $plan['amount'],
                'currency' => 'INR',
                'period' => $plan['period'],
                'interval' => 1,
                'total_count' => SubscriptionPlan::defaultTotalCount($plan['period'], 1),
                'trial_days' => self::TRIAL_DAYS,
                'trial_fee' => self::TRIAL_FEE,
                'razorpay_plan_id' => $remote['id'],
                'razorpay_mode' => $razorpay->mode(),
                'is_active' => true,
            ]);
        }
    }

    /**
     * Removes these plans unless a clinic has subscribed to one. Razorpay plans can't be
     * deleted, so they stay in the Razorpay account unused.
     */
    public function down(): void
    {
        SubscriptionPlan::whereIn('name', array_column(self::PLANS, 'name'))
            ->whereDoesntHave('subscriptions')
            ->delete();
    }
};
