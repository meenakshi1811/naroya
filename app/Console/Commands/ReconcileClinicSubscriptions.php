<?php

namespace App\Console\Commands;

use App\Models\ClinicSubscription;
use App\Services\ClinicSubscriptionService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Re-reads subscriptions from Razorpay and fixes our copy: payments the app reported but
 * we could not confirm yet, recent checkouts, and paid subscriptions whose period ended
 * without the renewal webhook arriving. Runs from the scheduler; --id does one by hand.
 */
class ReconcileClinicSubscriptions extends Command
{
    protected $signature = 'subscriptions:reconcile {--id= : Only this clinic_subscriptions id}';

    protected $description = 'Reconcile clinic subscriptions with Razorpay (missed payments, renewals and status changes)';

    public function handle(ClinicSubscriptionService $subscriptions): int
    {
        $query = ClinicSubscription::with('plan');

        if ($this->option('id')) {
            $query->whereKey((int) $this->option('id'));
        } else {
            $query->where(function ($q) {
                $q->where('verification_status', 'submitted')
                    // Checkouts from the last 2 days that the app may never have reported.
                    ->orWhere(fn ($q) => $q->where('verification_status', 'unsubmitted')->where('created_at', '>=', Carbon::now()->subDays(2)))
                    // Paid, renewing, and the period is over: the renewal webhook may be missing.
                    ->orWhere(fn ($q) => $q->where('payment_status', 'paid')->where('auto_renew', true)->where('end_date', '<=', Carbon::now()));
            });
        }

        $checked = 0;
        $changed = 0;

        foreach ($query->get() as $subscription) {
            $checked++;

            try {
                if ($subscriptions->reconcile($subscription)) {
                    $changed++;
                    $this->line("#{$subscription->id} {$subscription->razorpay_subscription_id}: {$subscription->status}, {$subscription->payment_status}, {$subscription->verification_status}");
                }
            } catch (RuntimeException $e) {
                report($e);
                $this->warn("#{$subscription->id}: {$e->getMessage()}");
            }
        }

        $this->info("Checked {$checked}, updated {$changed}.");

        return self::SUCCESS;
    }
}
