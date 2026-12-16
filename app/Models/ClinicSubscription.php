<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClinicSubscription extends Model
{
    protected $fillable = [
        'user_id',
        'clinic_id',
        'plan_id',
        'razorpay_subscription_id',
        'status',
        'payment_status',
        'amount',
        'currency',
        'start_date',
        'end_date',
        'auto_renew',
        'is_trial',
        'trial_end_at',
        'last_payment_id',
        'cancelled_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'auto_renew' => 'boolean',
        'is_trial' => 'boolean',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'trial_end_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class, 'clinic_subscription_id');
    }

    /**
     * Paid and inside the paid period. A subscription cancelled at cycle end stays
     * active until its end date.
     */
    public function isActive(): bool
    {
        return $this->payment_status === 'paid'
            && $this->end_date !== null
            && $this->end_date->isFuture();
    }

    /**
     * In the trial until Razorpay takes the first regular charge: the mandate is set up
     * (authenticated) but the subscription hasn't gone active yet.
     */
    public function isInTrial(): bool
    {
        return $this->is_trial && $this->status === 'authenticated' && $this->isActive();
    }

    public function remainingDays(): int
    {
        if (! $this->isActive()) {
            return 0;
        }

        return (int) ceil(Carbon::now()->diffInSeconds($this->end_date) / 86400);
    }

    /** The "Get User Subscription Details" shape. */
    public function toApi(): array
    {
        return [
            'subscription_id' => $this->id,
            'razorpay_subscription_id' => $this->razorpay_subscription_id,
            'user_id' => (int) $this->user_id,
            'clinic_id' => $this->clinic_id ? (int) $this->clinic_id : null,
            'plan_id' => (int) $this->plan_id,
            'plan_name' => $this->plan?->name,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'start_date' => $this->start_date?->toDateTimeString(),
            'end_date' => $this->end_date?->toDateTimeString(),
            'remaining_days' => $this->remainingDays(),
            'status' => $this->status,
            'is_active' => $this->isActive() ? 1 : 0,
            'auto_renew' => (bool) $this->auto_renew,
            'payment_status' => $this->payment_status,
            // During a trial end_date is the trial's end, when the first regular charge is due.
            'is_trial' => $this->isInTrial(),
            'trial_end' => $this->trial_end_at?->toDateTimeString(),
        ];
    }
}
