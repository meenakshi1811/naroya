<?php

namespace App\Models;

use App\Support\ClinicHours;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
        'timings',
        'weekly_timings',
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
        'timings' => 'array', // old daily sessions; weekly_timings replaces them
        'weekly_timings' => 'array',
        'max_tokens' => 'integer',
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

    /** Hours for each day (weekly_timings, else the old daily sessions on every day), or null if not set. */
    public function weeklyHours(): ?array
    {
        return $this->weekly_timings ?: ClinicHours::fromDaily($this->timings);
    }

    /** The sessions on a date: [] on a holiday, null when the clinic has no hours set. */
    public function sessionsOn(Carbon|string $date): ?array
    {
        $week = $this->weeklyHours();

        return $week === null ? null : ($week[ClinicHours::dayOf($date)] ?? []);
    }

    /** Closed that day: hours are set and the day has none. */
    public function isClosedOn(Carbon|string $date): bool
    {
        return $this->sessionsOn($date) === [];
    }

    /**
     * Today's sessions as display labels, e.g. ["9 AM – 1 PM", "4 PM – 8 PM"]; [] on a holiday.
     */
    public function getTimingLabelsAttribute(): array
    {
        return array_map([ClinicHours::class, 'label'], $this->sessionsOn(Carbon::today()) ?? []);
    }

    /**
     * Monday to Sunday for the apps: [{day, is_holiday, sessions: [{start, end}], label}].
     * [] when the clinic has no hours set.
     */
    public function weeklyTimingsForApi(): array
    {
        $week = $this->weeklyHours();
        if ($week === null) {
            return [];
        }

        return array_map(fn (string $day) => [
            'day' => $day,
            'is_holiday' => empty($week[$day]),
            'sessions' => array_values($week[$day] ?? []),
            'label' => empty($week[$day]) ? 'Holiday' : implode(', ', array_map([ClinicHours::class, 'label'], $week[$day])),
        ], ClinicHours::DAYS);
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
