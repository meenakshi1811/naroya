<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionPayment extends Model
{
    protected $fillable = [
        'clinic_subscription_id',
        'razorpay_payment_id',
        'amount',
        'currency',
        'status',
        'paid_at',
        'period_start',
        'period_end',
        'is_trial',
    ];

    protected $casts = [
        'amount' => 'float',
        'paid_at' => 'datetime',
        'period_start' => 'datetime',
        'period_end' => 'datetime',
        'is_trial' => 'boolean',
    ];
}
