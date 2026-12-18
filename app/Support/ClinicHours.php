<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * A clinic's weekly hours: for each day, a list of sessions like
 * [{"start":"09:00","end":"18:00"}]. A day with no sessions is a holiday.
 */
final class ClinicHours
{
    public const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public const MAX_SESSIONS_PER_DAY = 3;

    private const SHORT_DAYS = ['mon' => 'monday', 'tue' => 'tuesday', 'wed' => 'wednesday', 'thu' => 'thursday', 'fri' => 'friday', 'sat' => 'saturday', 'sun' => 'sunday'];

    /**
     * Reads the posted hours: an object (or its JSON) keyed by day name ("monday" or "mon"),
     * each day either {"start","end"}, a list of those, or empty for a holiday. Days left out
     * are holidays. Times may be "09:00", "18:30" or "9 AM", "6:30 PM".
     *
     * @return array<string, array<int, array{start: string, end: string}>>|null  all seven days, or null when no day has hours
     *
     * @throws ValidationException
     */
    public static function normalize(mixed $input, string $field = 'timings'): ?array
    {
        if (is_string($input)) {
            $input = trim($input) === '' ? null : json_decode($input, true);
            if ($input === null) {
                throw ValidationException::withMessages([$field => "$field must be an object of days, e.g. {\"monday\":{\"start\":\"09:00\",\"end\":\"18:00\"}}."]);
            }
        }

        if ($input === null || $input === []) {
            return null;
        }

        if (! is_array($input) || array_is_list($input)) {
            throw ValidationException::withMessages([$field => "$field must be an object keyed by day, e.g. {\"monday\":{\"start\":\"09:00\",\"end\":\"18:00\"}}."]);
        }

        $week = array_fill_keys(self::DAYS, []);
        $errors = [];

        foreach ($input as $key => $value) {
            $day = self::dayName((string) $key);
            if ($day === null) {
                $errors["$field.$key"] = "\"$key\" is not a day. Use monday to sunday.";
                continue;
            }

            $result = self::daySessions($value, ucfirst($day));
            if (is_string($result)) {
                $errors["$field.$day"] = $result;
                continue;
            }

            $week[$day] = $result;
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return collect($week)->flatten(1)->isEmpty() ? null : $week;
    }

    /** Legacy daily sessions (the same every day) as weekly hours. */
    public static function fromDaily(?array $sessions): ?array
    {
        return $sessions ? array_fill_keys(self::DAYS, array_values($sessions)) : null;
    }

    /** e.g. "monday" for a date. */
    public static function dayOf(Carbon|string $date): string
    {
        return strtolower(($date instanceof Carbon ? $date : Carbon::parse($date))->englishDayOfWeek);
    }

    /** "9 AM – 6 PM" for one session. */
    public static function label(array $session): string
    {
        return self::formatTime($session['start']) . ' – ' . self::formatTime($session['end']);
    }

    public static function formatTime(string $time): string
    {
        $parsed = Carbon::createFromFormat('H:i', $time);

        return $parsed->format($parsed->minute === 0 ? 'g A' : 'g:i A');
    }

    private static function dayName(string $key): ?string
    {
        $key = strtolower(trim($key));

        if (in_array($key, self::DAYS, true)) {
            return $key;
        }

        return self::SHORT_DAYS[substr($key, 0, 3)] ?? null;
    }

    /** The day's sessions sorted by start, or why they're invalid. */
    private static function daySessions(mixed $value, string $dayLabel): array|string
    {
        if ($value === null || $value === '' || $value === []
            || (is_string($value) && in_array(strtolower(trim($value)), ['holiday', 'closed', 'off'], true))) {
            return [];
        }

        if (! is_array($value)) {
            return "$dayLabel must be {\"start\",\"end\"} or empty for a holiday.";
        }

        $sessions = array_is_list($value) ? $value : [$value];
        $clean = [];

        foreach ($sessions as $session) {
            if (! is_array($session)) {
                return "$dayLabel must be {\"start\",\"end\"} or empty for a holiday.";
            }

            $rawStart = trim((string) ($session['start'] ?? ''));
            $rawEnd = trim((string) ($session['end'] ?? ''));

            if ($rawStart === '' && $rawEnd === '') {
                continue; // a blank row
            }

            if ($rawStart === '' || $rawEnd === '') {
                return "Enter both an opening and a closing time for $dayLabel.";
            }

            $start = self::parseTime($rawStart);
            $end = self::parseTime($rawEnd);

            if ($start === null || $end === null) {
                return "Enter valid times for $dayLabel, e.g. 09:00 and 18:00.";
            }

            // H:i strings compare correctly as text.
            if ($end <= $start) {
                return "On $dayLabel the closing time must be after the opening time.";
            }

            $clean[] = ['start' => $start, 'end' => $end];
        }

        if (count($clean) > self::MAX_SESSIONS_PER_DAY) {
            return "$dayLabel can have at most " . self::MAX_SESSIONS_PER_DAY . ' sessions.';
        }

        usort($clean, fn ($a, $b) => strcmp($a['start'], $b['start']));

        for ($i = 1; $i < count($clean); $i++) {
            if ($clean[$i]['start'] < $clean[$i - 1]['end']) {
                return "$dayLabel's sessions overlap.";
            }
        }

        return $clean;
    }

    /** "09:00", "9:00:00", "9 AM" or "6:30 pm" as "H:i"; null if not a time. */
    private static function parseTime(string $value): ?string
    {
        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $value, $m)) {
            [$hour, $minute] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/^(\d{1,2})(?:[:.](\d{2}))?\s*([ap])\.?\s*m\.?$/i', $value, $m)) {
            [$hour, $minute] = [(int) $m[1], (int) ($m[2] ?: 0)];
            if ($hour < 1 || $hour > 12) {
                return null;
            }
            $hour = $hour % 12 + (strtolower($m[3]) === 'p' ? 12 : 0);
        } else {
            return null;
        }

        return $hour <= 23 && $minute <= 59 ? sprintf('%02d:%02d', $hour, $minute) : null;
    }
}
