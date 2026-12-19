<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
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
        'razorpay_mode',
        'status',
        'payment_status',
        'verification_status',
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
     * Paid and inside the paid period (or trial). A subscription cancelled at cycle end
     * stays active until its end date.
     */
    public function isActive(): bool
    {
        return $this->payment_status === 'paid'
            && $this->end_date !== null
            && $this->end_date->isFuture();
    }

    /** Was paid for, and the paid period (or trial) is over. */
    public function isExpired(): bool
    {
        return $this->payment_status !== 'pending' && $this->end_date !== null && ! $this->end_date->isFuture();
    }

    /**
     * In the trial until Razorpay takes the first regular charge: the mandate is set up
     * (authenticated) but the subscription hasn't gone active yet. Auto-pay turned off in
     * the trial cancels it on Razorpay, but the trial still runs to its end.
     */
    public function isInTrial(): bool
    {
        if (! $this->is_trial || ! $this->isActive()) {
            return false;
        }

        return $this->status === 'authenticated'
            || ($this->status === 'cancelled' && $this->trial_end_at !== null && $this->end_date->lte($this->trial_end_at));
    }

    public function remainingDays(): int
    {
        if (! $this->isActive()) {
            return 0;
        }

        return (int) ceil(Carbon::now()->diffInSeconds($this->end_date) / 86400);
    }

    /** unsubmitted, submitted, verified or expired (see the app's state table). */
    public function verificationState(): string
    {
        return $this->isExpired() ? 'expired' : ($this->verification_status ?: 'unsubmitted');
    }

    /** Checkout can be opened again for this subscription: created, nothing reported yet. */
    public function canResumeCheckout(): bool
    {
        return $this->status === 'created'
            && $this->payment_status === 'pending'
            && $this->verificationState() === 'unsubmitted'
            && ($this->trial_end_at === null || $this->trial_end_at->isAfter(Carbon::now()->addHour()));
    }

    /**
     * The "Get User Subscription Details" shape. Dates are ISO 8601 in UTC; during a trial
     * end_date is the trial's end, when the first regular charge is due.
     */
    public function toApi(?string $razorpayKey = null, array $history = []): array
    {
        return [
            'user_id' => (int) $this->user_id,
            'clinic_id' => $this->clinic_id ? (int) $this->clinic_id : null,
            'subscription_id' => $this->id,
            'razorpay_subscription_id' => $this->razorpay_subscription_id,
            'razorpay_key' => $razorpayKey,
            'plan_id' => (int) $this->plan_id,
            'plan_name' => $this->plan?->name,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->isExpired() ? 'expired' : $this->status,
            'payment_status' => $this->payment_status,
            'verification_status' => $this->verificationState(),
            'can_resume_checkout' => $this->canResumeCheckout(),
            'is_active' => $this->isActive() ? 1 : 0,
            'is_trial' => $this->isInTrial(),
            'auto_renew' => (bool) $this->auto_renew,
            'start_date' => self::iso($this->start_date),
            'trial_end' => self::iso($this->trial_end_at),
            'end_date' => self::iso($this->end_date),
            'remaining_days' => $this->remainingDays(),
            'history' => $history,
        ];
    }

    public static function iso(?CarbonInterface $date): ?string
    {
        return $date?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
