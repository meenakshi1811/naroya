<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\ClinicApiException;
use App\Models\Clinic;
use App\Models\ClinicSession;
use App\Support\ClinicHours;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the clinic APIs of the patient and doctor apps share: their response format and session_id. */
trait ServesClinicApps
{
    private function success(array $data, string $message = 'success'): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], 200);
    }

    private function error(string $message, int $status = 400, string $code = 'INVALID_REQUEST'): JsonResponse
    {
        return (new ClinicApiException($code, $message, $status))->render();
    }

    /**
     * The session a request is about on a date, or null when no session applies:
     *  - session_id: must be a session of the clinic on that date's day of the week.
     *  - session_no (older doctor app): the day's only session, else the 1st or 2nd one.
     *  - neither (older apps): the session open right now, for today.
     *
     * @param  bool  $withRemoved  Also find a session the clinic has since removed, to read its old bookings.
     *
     * @throws ClinicApiException  INVALID_SESSION
     */
    private function sessionFrom(Request $request, Clinic $clinic, string $date, bool $withRemoved = false): ?ClinicSession
    {
        $sessions = $clinic->sessionsOn($date);

        if ($request->filled('session_id')) {
            $id = filter_var($request->input('session_id'), FILTER_VALIDATE_INT);
            $session = $sessions->firstWhere('id', $id);

            if (! $session && $withRemoved && $id !== false) {
                $session = ClinicSession::onlyTrashed()
                    ->where('clinic_id', $clinic->id)
                    ->where('day', ClinicHours::dayOf($date))
                    ->find($id);
            }

            return $session ?? throw new ClinicApiException(
                'INVALID_SESSION',
                'This session is not on the clinic\'s schedule for ' . ucfirst(ClinicHours::dayOf($date)) . '. Please refresh and try again.'
            );
        }

        if ($request->filled('session_no') && $sessions->isNotEmpty()) {
            $session = $sessions->count() === 1
                ? $sessions->first()
                : $sessions->firstWhere('number', (int) $request->input('session_no'));

            return $session ?? throw new ClinicApiException('INVALID_SESSION', 'This session is not on the clinic\'s schedule. Please update the app.');
        }

        return $date === $clinic->today() ? $clinic->openSession() : null;
    }

    /**
     * Today's session a token can be booked or called in: as sessionFrom(), and open right now.
     *
     * @throws ClinicApiException  INVALID_SESSION or SESSION_CLOSED
     */
    private function openSessionFrom(Request $request, Clinic $clinic): ClinicSession
    {
        $session = $this->sessionFrom($request, $clinic, $clinic->today());

        if (! $session || $clinic->sessionStatus($session) !== 'open') {
            throw ClinicApiException::sessionClosed($clinic, $session);
        }

        return $session;
    }
}
