<?php

namespace App\Models;

use App\Support\ClinicHours;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * A clinic. Its weekly hours are the rows of clinic_sessions and apply to each of its doctors; the
 * timings and weekly_timings columns are older copies that are no longer read.
 */
class Clinic extends Model
{
    public const LOGO_PATH = 'api/cliniclogo';

    protected $fillable = [
        'name',
        'registration_no',
        'email',
        'phone',
        'website',
        'address',
        'country',
        'state',
        'city_id',
        'postal_code',
        'max_tokens',
        'description',
        'logo',
        'is_active',
        'owner_id',
        'terms_accepted_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'terms_accepted_at' => 'datetime',
        'max_tokens' => 'integer', // tokens per doctor per session; null = no limit
    ];

    public function members(): HasMany
    {
        return $this->hasMany(User::class, 'clinic_id');
    }

    public function doctors(): HasMany
    {
        return $this->members()->where('role', User::ROLE_DOCTOR);
    }

    public function employees(): HasMany
    {
        return $this->members()->where('role', User::ROLE_EMPLOYEE);
    }

    public function countryRel(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country');
    }

    public function stateRel(): BelongsTo
    {
        return $this->belongsTo(State::class, 'state');
    }

    public function cityRel(): BelongsTo
    {
        return $this->belongsTo(City::class, 'city_id');
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo ? asset(self::LOGO_PATH . '/' . $this->logo) : null;
    }

    public function getInitialsAttribute(): string
    {
        $words = preg_split('/\s+/', trim((string) $this->name)) ?: [];
        $initials = collect($words)
            ->filter()
            ->take(2)
            ->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))
            ->implode('');

        return $initials !== '' ? $initials : 'C';
    }

    /** The weekly sessions, earliest first. */
    public function sessions(): HasMany
    {
        return $this->hasMany(ClinicSession::class)->orderBy('start_time');
    }

    /** IANA name. Every clinic is in the app's timezone for now; "now" and "today" for tokens go through here. */
    public function getTimezoneAttribute(): string
    {
        return config('app.timezone');
    }

    public function localNow(): Carbon
    {
        return Carbon::now($this->timezone);
    }

    /** Today's date at the clinic (Y-m-d). */
    public function today(): string
    {
        return $this->localNow()->toDateString();
    }

    /** The sessions on a day of the week ("monday"), earliest first and numbered 1, 2. */
    public function sessionsOnDay(string $day): Collection
    {
        return $this->sessions
            ->where('day', $day)
            ->values()
            ->each(fn (ClinicSession $session, int $index) => $session->number = $index + 1);
    }

    /** The sessions on a date's day of the week; empty on a holiday. */
    public function sessionsOn(Carbon|string $date): Collection
    {
        return $this->sessionsOnDay(ClinicHours::dayOf($date));
    }

    /** Closed that day of the week (or no hours are set at all). */
    public function isClosedOn(Carbon|string $date): bool
    {
        return $this->sessionsOn($date)->isEmpty();
    }

    /** Has a session today and isn't temporarily closed. */
    public function isOpenToday(): bool
    {
        return $this->is_active && ! $this->isClosedOn($this->today());
    }

    /** Where a session stands right now: inactive (another weekday), upcoming, open or closed. */
    public function sessionStatus(ClinicSession $session): string
    {
        $now = $this->localNow();

        return match (true) {
            $session->day !== ClinicHours::dayOf($now) => 'inactive',
            ! $this->is_active => 'closed',
            default => $session->statusAt($now),
        };
    }

    /** The session taking tokens right now, if any. Sessions of a day never overlap. */
    public function openSession(): ?ClinicSession
    {
        return $this->sessionsOn($this->today())->first(fn (ClinicSession $session) => $this->sessionStatus($session) === 'open');
    }

    /**
     * The sessions of a date, earliest first: [{session_id, session_number, start, end}]. A past date
     * lists what its bookings were made for, not the current schedule; today and later list the
     * schedule, plus any session that was removed after it was booked.
     *
     * @param  Collection<int, Appointment>  $bookings  the date's clinic bookings
     */
    public function sessionsHeldOn(string $date, Collection $bookings): Collection
    {
        $booked = $bookings
            ->whereNotNull('session_id')
            ->sortByDesc('id') // the hours as last booked
            ->unique('session_id')
            ->map(fn (Appointment $booking) => array_combine(
                ['session_id', 'session_number', 'start', 'end'],
                $booking->bookedSession()
            ));

        $scheduled = $date >= $this->today() ? $this->sessionsOn($date)->map->toHours() : collect();

        return $scheduled->toBase()->concat($booked)->unique('session_id')->sortBy('start')->values();
    }

    /**
     * Today's sessions as display labels, e.g. ["9 AM – 1 PM", "4 PM – 8 PM"]; [] on a holiday.
     */
    public function getTimingLabelsAttribute(): array
    {
        return $this->sessionsOn($this->today())->map->label()->all();
    }

    /** Today's sessions as "HH:mm - HH:mm", e.g. ["09:00 - 13:00", "16:00 - 20:00"]; [] on a holiday. */
    public function getSessionRangesAttribute(): array
    {
        return $this->sessionsOn($this->today())
            ->map(fn (ClinicSession $session) => $session->start_time . ' - ' . $session->end_time)
            ->all();
    }

    /** Monday to Sunday for the apps: [{day, is_holiday, sessions: [{session_id, session_number, start, end}], label}]. */
    public function weeklyTimingsForApi(): array
    {
        return array_map(function (string $day) {
            $sessions = $this->sessionsOnDay($day);

            return [
                'day' => $day,
                'is_holiday' => $sessions->isEmpty(),
                'sessions' => $sessions->map->toHours()->all(),
                'label' => $sessions->map->label()->implode(', ') ?: 'Holiday',
            ];
        }, ClinicHours::DAYS);
    }

    /** One-line address, e.g. "12 Hill Road, Mumbai, Maharashtra, 400050, India". */
    public function getFullAddressAttribute(): string
    {
        return collect([
            $this->address,
            $this->cityRel?->name,
            $this->stateRel?->name,
            $this->postal_code,
            $this->countryRel?->countryname,
        ])->filter()->implode(', ');
    }

    public function getLocationLabelAttribute(): string
    {
        return collect([
            $this->cityRel?->name,
            $this->stateRel?->name,
        ])->filter()->implode(', ');
    }
}
