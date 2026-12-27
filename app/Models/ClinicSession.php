<?php

namespace App\Models;

use App\Support\ClinicHours;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One weekly session of a clinic, e.g. Wednesday 09:00 to 14:00. Its id is the session_id the apps
 * send: it repeats every week, survives a change of hours and is never given to another session.
 * A removed session is soft-deleted, so older bookings can still point at it.
 */
class ClinicSession extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'clinic_id',
        'day',
        'start_time',
        'end_time',
    ];

    /** Its place among the day's sessions, 1 or 2. Only for display; set by Clinic::sessionsOnDay(). */
    public ?int $number = null;

    /** upcoming, open or closed at a time on its own day: open from start_time until just before end_time. */
    public function statusAt(Carbon $now): string
    {
        $time = $now->format('H:i'); // HH:mm strings compare correctly as text

        return match (true) {
            $time < $this->start_time => 'upcoming',
            $time < $this->end_time => 'open',
            default => 'closed',
        };
    }

    /** "9 AM – 2 PM". */
    public function label(): string
    {
        return ClinicHours::label($this->start_time, $this->end_time);
    }

    /** The session as the clinic APIs list it in a day's hours. */
    public function toHours(): array
    {
        return [
            'session_id' => $this->id,
            'session_number' => $this->number,
            'start' => $this->start_time,
            'end' => $this->end_time,
        ];
    }
}
