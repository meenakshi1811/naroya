<?php

namespace App\Support;

use App\Exceptions\ClinicApiException;
use Carbon\Carbon;

/**
 * Reads and words a clinic's weekly hours: for each day up to two sessions, e.g. 09:00 to 14:00
 * and 16:00 to 21:00. A day with no sessions is a holiday.
 */
final class ClinicHours
{
    public const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public const SHORT_DAYS = ['mon' => 'monday', 'tue' => 'tuesday', 'wed' => 'wednesday', 'thu' => 'thursday', 'fri' => 'friday', 'sat' => 'saturday', 'sun' => 'sunday'];

    public const MAX_SESSIONS_PER_DAY = 2;

    /**
     * Reads posted hours: an object (or its JSON) keyed by day name ("monday" or "mon"), each day
     * either one session {"start","end"}, a list of those, or empty for a holiday. A session that
     * is already saved carries its session_id. Times may be "09:00", "18:30" or "9 AM", "6:30 PM".
     *
     * @return array<string, array<int, array{session_id: ?int, start: string, end: string}>>  only the days that were posted
     *
     * @throws ClinicApiException  INVALID_DAY, INVALID_TIME or INVALID_SESSION
     */
    public static function parse(mixed $input): array
    {
        if ($input === null || $input === '') {
            return [];
        }

        if (is_string($input)) {
            $input = json_decode($input, true);
        }

        if (! is_array($input) || ($input !== [] && array_is_list($input))) {
            throw new ClinicApiException('INVALID_TIME', 'Hours must be an object keyed by day, e.g. {"monday":{"start":"09:00","end":"18:00"}}.');
        }

        $days = [];
        $errors = [];

        foreach ($input as $key => $value) {
            $day = self::dayName((string) $key);

            try {
                if ($day === null) {
                    throw new ClinicApiException('INVALID_DAY', "\"$key\" is not a day. Use monday to sunday.");
                }

                if (isset($days[$day])) {
                    throw new ClinicApiException('INVALID_DAY', ucfirst($day) . ' was sent twice.');
                }

                $days[$day] = self::daySessions($value, ucfirst($day));
            } catch (ClinicApiException $e) {
                $errors[$day ?? $key] = $e;
            }
        }

        if ($errors) {
            $first = reset($errors);

            throw new ClinicApiException($first->errorCode, $first->getMessage(), dayErrors: array_map(fn ($e) => $e->getMessage(), $errors));
        }

        return $days;
    }

    /** e.g. "monday" for a date. */
    public static function dayOf(Carbon|string $date): string
    {
        return strtolower(($date instanceof Carbon ? $date : Carbon::parse($date))->englishDayOfWeek);
    }

    /** "9 AM – 6 PM". */
    public static function label(string $start, string $end): string
    {
        return self::formatTime($start) . ' – ' . self::formatTime($end);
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

    /** The day's posted sessions, earliest first. */
    private static function daySessions(mixed $value, string $dayLabel): array
    {
        if ($value === null || $value === '' || $value === []
            || (is_string($value) && in_array(strtolower(trim($value)), ['holiday', 'closed', 'off'], true))) {
            return [];
        }

        // One session, or several under any keys (form rows aren't always numbered 0, 1, 2).
        $isOneSession = is_array($value) && array_intersect_key($value, ['start' => 1, 'end' => 1, 'session_id' => 1]);
        $sessions = [];

        foreach ($isOneSession ? [$value] : (array) $value as $session) {
            if (! is_array($session)) {
                throw new ClinicApiException('INVALID_TIME', "$dayLabel must be {\"start\",\"end\"} or empty for a holiday.");
            }

            $id = $session['session_id'] ?? null;
            $rawStart = self::text($session['start'] ?? null);
            $rawEnd = self::text($session['end'] ?? null);

            if (blank($id) && $rawStart === '' && $rawEnd === '') {
                continue; // a blank row
            }

            if ($rawStart === '' || $rawEnd === '') {
                throw new ClinicApiException('INVALID_TIME', "Enter both an opening and a closing time for $dayLabel.");
            }

            $start = self::parseTime($rawStart);
            $end = self::parseTime($rawEnd);

            if ($start === null || $end === null) {
                throw new ClinicApiException('INVALID_TIME', "Enter valid times for $dayLabel, e.g. 09:00 and 18:00.");
            }

            // H:i strings compare correctly as text.
            if ($end <= $start) {
                throw new ClinicApiException('INVALID_TIME', "On $dayLabel the closing time must be after the opening time.");
            }

            if (! blank($id) && filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new ClinicApiException('INVALID_SESSION', "$dayLabel has a session_id that is not a number.");
            }

            $sessions[] = ['session_id' => blank($id) ? null : (int) $id, 'start' => $start, 'end' => $end];
        }

        usort($sessions, fn ($a, $b) => strcmp($a['start'], $b['start']));

        for ($i = 1; $i < count($sessions); $i++) {
            if ($sessions[$i]['start'] < $sessions[$i - 1]['end']) {
                throw new ClinicApiException('INVALID_TIME', "$dayLabel's sessions overlap.");
            }
        }

        return $sessions;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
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
