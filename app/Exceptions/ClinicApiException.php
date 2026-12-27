<?php

namespace App\Exceptions;

use App\Models\Clinic;
use App\Models\ClinicSession;
use App\Support\ClinicHours;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A clinic request that can't be done, with the code the patient and doctor apps act on
 * (SESSION_CLOSED, TOKEN_ALREADY_BOOKED, ...). Thrown anywhere, it becomes the apps' error response.
 */
class ClinicApiException extends RuntimeException
{
    /**
     * @param  array  $data  Extra fields for the response's data block.
     * @param  array<string, string>  $dayErrors  Messages by weekday, for the admin's hours form.
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        private readonly int $status = 422,
        private readonly array $data = [],
        public readonly array $dayErrors = [],
    ) {
        parent::__construct($message);
    }

    public static function forbidden(string $message): self
    {
        return new self('FORBIDDEN', $message, 403);
    }

    public static function staleDate(): self
    {
        return new self('STALE_DATE', 'This date is not today at the clinic. Please refresh and try again.', 409);
    }

    /** Tokens can't be booked or called: the session (null = none right now) isn't open. */
    public static function sessionClosed(Clinic $clinic, ?ClinicSession $session): self
    {
        $status = $session ? $clinic->sessionStatus($session) : null;

        return new self('SESSION_CLOSED', match (true) {
            ! $clinic->is_active => $clinic->name . ' is temporarily closed.',
            $clinic->isClosedOn($clinic->today()) => $clinic->name . ' is closed today.',
            $status === 'upcoming' => 'This session opens at ' . ClinicHours::formatTime($session->start_time) . '.',
            $status === 'closed' => 'This session has ended for today.',
            default => 'No session is open at ' . $clinic->name . ' right now.',
        }, 409);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'data' => ['error' => $this->getMessage()] + $this->data, // older app versions read data.error
        ], $this->status);
    }

    /** An expected answer to the app, not a fault: nothing to log. */
    public function report(): void
    {
    }
}
