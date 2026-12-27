<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicTokenQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * One token queue: a doctor's tokens at a clinic in one session of one date. Every queue has its
 * own tokens 1, 2, 3... and its own running token, so token 5 of the evening session, of another
 * doctor or of next Wednesday is a different token.
 */
final class ClinicQueue
{
    /**
     * Seconds the running token is cached. It only moves when staff move it, which clears the
     * cache (see ClinicTokenQueue), and the apps poll it heavily.
     */
    private const RUNNING_TOKEN_TTL = 5;

    /** @param  ?int  $sessionId  Null only for tokens booked before clinics had sessions. */
    public function __construct(
        public readonly Clinic $clinic,
        public readonly int $doctorId,
        public readonly string $date,
        public readonly ?int $sessionId,
    ) {
    }

    /** The queue a booking belongs to. */
    public static function of(Appointment $booking, Clinic $clinic): self
    {
        return new self($clinic, (int) $booking->dr_id, $booking->varAppointment, $booking->session_id);
    }

    /** The bookings holding a token in this queue. */
    public function bookings(): Builder
    {
        return $this->dayBookings()->where('session_id', $this->sessionId);
    }

    /**
     * The token numbers from 1 to the clinic's limit. Without a limit it is what's booked plus one
     * more; if the limit was lowered after booking, tokens already handed out still count.
     *
     * @return array{total: int, booked: int[], free: int[]}
     */
    public function tokens(): array
    {
        // A booking from before sessions could be for any session of its day, so its number is taken in each.
        $booked = $this->dayBookings()
            ->where(fn ($query) => $query->where('session_id', $this->sessionId)->orWhereNull('session_id'))
            ->pluck('token_no')
            ->map(fn ($token) => (int) $token)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $highest = $booked ? max($booked) : 0;
        $total = max($this->clinic->max_tokens ?? $highest + 1, $highest);

        return [
            'total' => $total,
            'booked' => $booked,
            'free' => array_values(array_diff(range(1, $total), $booked)),
        ];
    }

    /** The token being served; 0 until staff call the first one. */
    public function runningToken(): int
    {
        return (int) Cache::remember(
            ClinicTokenQueue::runningTokenCacheKey($this->clinic->id, $this->doctorId, $this->date, $this->sessionId ?? 0),
            self::RUNNING_TOKEN_TTL,
            fn () => (int) $this->row()->value('current_token')
        );
    }

    /** Creates the queue's running-token row if needed and locks it; call inside a transaction. */
    public function lock(): ClinicTokenQueue
    {
        // Changes nothing on a row that is already there, but takes its write lock at once. INSERT IGNORE
        // takes a shared lock first, and two staff tapping "+" together would then deadlock.
        DB::table('clinic_token_queues')->upsert([
            'clinic_id' => $this->clinic->id,
            'doctor_id' => $this->doctorId,
            'queue_date' => $this->date,
            'session_id' => $this->sessionId ?? 0,
            'current_token' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], ['clinic_id', 'doctor_id', 'queue_date', 'session_id'], ['clinic_id']);

        return $this->row()->lockForUpdate()->first();
    }

    private function row(): Builder
    {
        return ClinicTokenQueue::where('clinic_id', $this->clinic->id)
            ->where('doctor_id', $this->doctorId)
            ->where('queue_date', $this->date)
            ->where('session_id', $this->sessionId ?? 0);
    }

    private function dayBookings(): Builder
    {
        return Appointment::holdingToken()
            ->where('clinic_id', $this->clinic->id)
            ->where('dr_id', $this->doctorId)
            ->where('varAppointment', $this->date);
    }
}
