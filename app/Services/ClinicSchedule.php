<?php

namespace App\Services;

use App\Exceptions\ClinicApiException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicSession;
use App\Support\ClinicHours;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Saves a clinic together with its weekly sessions, for the doctor app and the admin portal. A
 * session keeps its id while its hours are edited, and a change that would strand patients who
 * already hold a token is refused.
 */
class ClinicSchedule
{
    /**
     * Saves the clinic's changed fields and replaces the sessions of the given days (see
     * ClinicHours::parse); a day that isn't given stays as it is. All of it is saved, or nothing.
     *
     * @throws ClinicApiException  INVALID_TIME, INVALID_SESSION or SESSION_HAS_BOOKINGS
     */
    public function save(Clinic $clinic, array $days = []): void
    {
        DB::transaction(function () use ($clinic, $days) {
            if ($clinic->exists) {
                // The same lock as booking: no token is booked while the hours change.
                Clinic::whereKey($clinic->id)->lockForUpdate()->first();
                $clinic->unsetRelation('sessions');
                $this->checkMaxTokens($clinic);
            }

            $clinic->save();

            foreach ($days as $day => $posted) {
                $this->saveDay($clinic, $day, $posted);
            }
        });

        $clinic->unsetRelation('sessions');
    }

    private function saveDay(Clinic $clinic, string $day, array $posted): void
    {
        $saved = $clinic->sessionsOnDay($day)->keyBy('id');
        $dayLabel = ucfirst($day);

        // A day that already had more sessions (from before the limit) may keep them.
        if (count($posted) > max(ClinicHours::MAX_SESSIONS_PER_DAY, $saved->count())) {
            $this->refuse('INVALID_TIME', $day, "$dayLabel can have at most " . ClinicHours::MAX_SESSIONS_PER_DAY . ' sessions.');
        }

        [$kept, $new] = $this->matchToSaved($posted, $saved, $day);

        foreach ($saved as $session) {
            $hours = $kept[$session->id] ?? null;
            $this->checkBookings($clinic, $session, $hours);

            if ($hours) {
                $session->update(['start_time' => $hours['start'], 'end_time' => $hours['end']]);
            } else {
                $session->delete();
            }
        }

        foreach ($new as $hours) {
            $clinic->sessions()->create(['day' => $day, 'start_time' => $hours['start'], 'end_time' => $hours['end']]);
        }
    }

    /**
     * Which saved session each posted one is: the one with its session_id, or (from app versions
     * that don't send ids) the one with exactly the same hours. The rest are new sessions.
     *
     * @return array{0: array<int, array>, 1: array[]}  hours by saved session id, and new hours
     */
    private function matchToSaved(array $posted, Collection $saved, string $day): array
    {
        $dayLabel = ucfirst($day);
        $kept = [];
        $new = [];

        foreach ($posted as $hours) {
            $sameHours = $saved->first(fn (ClinicSession $session) => $session->start_time === $hours['start'] && $session->end_time === $hours['end']);
            $id = $hours['session_id'] ?? $sameHours?->id;

            if ($id === null) {
                $new[] = $hours;
                continue;
            }

            if (! $saved->has($id)) {
                $this->refuse('INVALID_SESSION', $day, "Session $id is not one of this clinic's $dayLabel sessions. Please reload the hours and try again.");
            }

            // Which session is meant would be a guess, and an id must never end up on another session.
            if (isset($kept[$id])) {
                $this->refuse('INVALID_SESSION', $day, "Session $id is used twice on $dayLabel.");
            }

            if ($sameHours && $sameHours->id !== $id) {
                $this->refuse('INVALID_SESSION', $day, "$dayLabel " . $sameHours->label() . " is already session {$sameHours->id}. Keep that one and remove the one you don't need.");
            }

            $kept[$id] = $hours;
        }

        return [$kept, $new];
    }

    /**
     * Refuses to remove a session, or to cut or move its hours, while patients hold a token for it:
     * for a later date, or for today unless it has ended and the new hours don't open it again.
     */
    private function checkBookings(Clinic $clinic, ClinicSession $session, ?array $hours): void
    {
        if ($hours && $hours['start'] <= $session->start_time && $hours['end'] >= $session->end_time) {
            return; // the booked hours are still open
        }

        $time = $clinic->localNow()->format('H:i');
        $overToday = $session->end_time <= $time && (! $hours || $hours['end'] <= $time);

        $booked = Appointment::holdingToken()
            ->where('clinic_id', $clinic->id)
            ->where('session_id', $session->id)
            ->where('varAppointment', $overToday ? '>' : '>=', $clinic->today())
            ->exists();

        if ($booked) {
            $this->refuse('SESSION_HAS_BOOKINGS', $session->day, 'Patients have booked tokens for ' . ucfirst($session->day) . ' '
                . $session->label() . '. Cancel or clear those tokens before changing it.', 409);
        }
    }

    /** Refuses a token limit below a token that is still to be served. */
    private function checkMaxTokens(Clinic $clinic): void
    {
        $limit = $clinic->max_tokens;
        $oldLimit = $clinic->getOriginal('max_tokens');

        if ($limit === null || ($oldLimit !== null && $limit >= $oldLimit)) {
            return;
        }

        $today = $clinic->today();
        $time = $clinic->localNow()->format('H:i');
        $endedToday = $clinic->sessionsOn($today)->filter(fn (ClinicSession $session) => $session->end_time <= $time)->pluck('id');

        $highest = Appointment::holdingToken()
            ->where('clinic_id', $clinic->id)
            ->where('varAppointment', '>=', $today)
            ->get(['varAppointment', 'session_id', 'token_no'])
            ->reject(fn (Appointment $booking) => $booking->varAppointment === $today && $endedToday->contains($booking->session_id))
            ->max('token_no');

        if ($highest > $limit) {
            throw new ClinicApiException('SESSION_HAS_BOOKINGS', "Token $highest is already booked, so the token limit can't be less than $highest.", 409);
        }
    }

    private function refuse(string $code, string $day, string $message, int $status = 422): never
    {
        throw new ClinicApiException($code, $message, $status, dayErrors: [$day => $message]);
    }
}
