<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Why a subscription payment could not be verified, as a stable code the app can act on
 * (signature_mismatch, payment_mismatch, amount_mismatch, payment_not_captured,
 * mandate_pending, provider_unavailable) plus the HTTP status to answer with.
 */
class SubscriptionVerificationException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
