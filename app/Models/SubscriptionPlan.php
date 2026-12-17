<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model
{
    public const PERIODS = ['weekly', 'monthly', 'yearly'];

    protected $fillable = [
        'name',
        'description',
        'amount',
        'currency',
        'period',
        'interval',
        'total_count',
        'trial_days',
        'trial_fee',
        'razorpay_plan_id',
        'razorpay_mode',
        'is_active',
    ];

    protected $casts = [
        'amount' => 'float',
        'interval' => 'integer',
        'total_count' => 'integer',
        'trial_days' => 'integer',
        'trial_fee' => 'float',
        'is_active' => 'boolean',
    ];

    public function subscriptions(): HasMany
    {
        return $this->hasMany(ClinicSubscription::class, 'plan_id');
    }

    /** Billing cycles Razorpay keeps charging for when the admin doesn't say: about 10 years. */
    public static function defaultTotalCount(string $period, int $interval): int
    {
        $perYear = match ($period) {
            'weekly' => 52,
            'yearly' => 1,
            default => 12,
        };

        return max(1, intdiv(10 * $perYear, max(1, $interval)));
    }

    /** "Every month", "Every 3 months", "Every year". */
    public function getBillingLabelAttribute(): string
    {
        $unit = ['weekly' => 'week', 'monthly' => 'month', 'yearly' => 'year'][$this->period] ?? $this->period;

        return $this->interval > 1 ? 'Every ' . $this->interval . ' ' . $unit . 's' : 'Every ' . $unit;
    }

    /** When one billing cycle that starts at $from ends. */
    public function cycleEnd(Carbon $from): Carbon
    {
        return match ($this->period) {
            'weekly' => $from->copy()->addWeeks($this->interval),
            'yearly' => $from->copy()->addYears($this->interval),
            default => $from->copy()->addMonths($this->interval),
        };
    }

    /**
     * The plan as the apps see it. With a trial offer the clinic can still take,
     * trial_days and upfront_paise (the one-time fee, in paise) are added; a regular
     * subscription has neither.
     */
    public function toApi(?array $trialOffer = null): array
    {
        $data = [
            'plan_id' => $this->id,
            'razorpay_plan_id' => $this->razorpay_plan_id,
            'name' => $this->name,
            'plan_name' => $this->name,
            'description' => $this->description,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'period' => $this->period,
            'interval' => $this->interval,
            'billing' => $this->billing_label,
        ];

        if ($trialOffer) {
            $data['trial_days'] = $trialOffer['trial_days'];
            $data['upfront_paise'] = $trialOffer['upfront_paise'];
            $data['trial_end'] = ClinicSubscription::iso($trialOffer['trial_end']);
        }

        return $data;
    }
}
