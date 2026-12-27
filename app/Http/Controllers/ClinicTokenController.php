<?php

namespace App\Http\Controllers;

use App\Exceptions\ClinicApiException;
use App\Http\Controllers\Concerns\ServesClinicApps;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicSession;
use App\Models\Patients;
use App\Models\User;
use App\Services\ClinicTokenBooking;
use App\Support\ClinicHours;
use App\Support\ClinicQueue;
use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The clinic token queues. A clinic opens in weekly sessions (e.g. Wednesday 09:00 to 14:00), and
 * each clinic, doctor, date and session is a queue with its own tokens and its own running ("now
 * serving") token. Clinic staff move the running token and both apps read it.
 *
 * Requests name their session with session_id, from GET /api/clinic-sessions. App versions that
 * don't send one yet get the session that is open right now (see ServesClinicApps::sessionFrom).
 */
class ClinicTokenController extends Controller
{
    use ServesClinicApps;

    /** Patients within this many places after the running token get a "your turn is coming up" push. */
    private const REMINDER_POSITIONS = 5;

    /**
     * GET /api/clinic-sessions with clinic_id, doctor_id and day (mon to sun): the time tabs of both
     * apps' token screens. The hours repeat every week, so a weekday is all it takes; status and
     * can_book are about right now. Works with either a patient or a doctor login token.
     */
    public function sessions(Request $request): JsonResponse
    {
        ['clinic' => $clinic, 'doctor_id' => $doctorId] = $this->readerContext($request);

        $shortDay = $request->input('day');
        $day = is_string($shortDay) ? (ClinicHours::SHORT_DAYS[$shortDay] ?? null) : null;

        if ($day === null) {
            throw new ClinicApiException('INVALID_DAY', 'day must be one of ' . implode(', ', array_keys(ClinicHours::SHORT_DAYS)) . '.');
        }

        $sessions = $clinic->sessionsOnDay($day)->map(function (ClinicSession $session) use ($clinic, $doctorId) {
            $status = $clinic->sessionStatus($session);

            return [
                'session_id' => $session->id,
                'session_number' => $session->number,
                'start_time' => $session->start_time,
                'end_time' => $session->end_time,
                'status' => $status,
                'can_book' => $status === 'open'
                    && (new ClinicQueue($clinic, $doctorId, $clinic->today(), $session->id))->tokens()['free'] !== [],
            ];
        });

        return $this->success([
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctorId,
            'day' => $shortDay,
            'timezone' => $clinic->timezone,
            'server_time' => $clinic->localNow()->toIso8601String(),
            'sessions' => $sessions,
        ]);
    }

    /**
     * GET|POST /api/clinic-running-token with clinic_id, doctor_id (optional for a doctor or employee:
     * defaults to their own) and session_id. running_token is 0 until the session's first token is called.
     * Works with either a patient login token or a doctor login token.
     */
    public function running(Request $request): JsonResponse
    {
        ['clinic' => $clinic, 'doctor_id' => $doctorId] = $this->readerContext($request);

        return $this->success($this->runningToken($clinic, $doctorId, $this->sessionFrom($request, $clinic, $clinic->today())));
    }

    /**
     * GET|POST /api/clinic-tokens with clinic_id, doctor_id (optional for staff), session_id and optional
     * date (Y-m-d, default today). The session's token map like a cinema seat plan: every token
     * 1..max_tokens with its status. Works with either a patient login token or a doctor login token.
     */
    public function tokens(Request $request): JsonResponse
    {
        ['clinic' => $clinic, 'doctor_id' => $doctorId, 'patient' => $patient] = $this->readerContext($request);
        $date = $this->dateFrom($request, $clinic);
        $session = $this->sessionFrom($request, $clinic, $date);
        $queue = $session ? new ClinicQueue($clinic, $doctorId, $date, $session->id) : null;

        $board = $queue?->tokens() ?? ['total' => 0, 'booked' => [], 'free' => []];
        $mine = $queue && $patient
            ? $queue->bookings()->where('patient_id', $patient->id)->pluck('token_no')->map(fn ($token) => (int) $token)->all()
            : [];

        return $this->success([
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctorId,
            'date' => $date,
            'session_id' => $session?->id,
            'is_holiday' => $clinic->isClosedOn($date),
            'max_tokens' => $clinic->max_tokens,
            'total_tokens' => $board['total'],
            'booked_count' => count($board['booked']),
            'available_count' => count($board['free']),
            'running_token' => $queue?->runningToken() ?? 0,
            'tokens' => $board['total'] === 0 ? [] : array_map(fn (int $number) => [
                'token_no' => $number,
                'status' => in_array($number, $board['booked'], true) ? 'booked' : 'available',
                'is_mine' => in_array($number, $mine, true),
            ], range(1, $board['total'])),
        ]);
    }

    /**
     * GET|POST /api/clinic-available-tokens with clinic_id, doctor_id (optional for staff) and session_id:
     * the token numbers that can be booked now, e.g. [5, 6, 8]. Empty while the session isn't open.
     * Works with either a patient login token or a doctor login token.
     */
    public function available(Request $request): JsonResponse
    {
        ['clinic' => $clinic, 'doctor_id' => $doctorId] = $this->readerContext($request);
        $date = $this->dateFrom($request, $clinic);
        $session = $this->sessionFrom($request, $clinic, $date);

        $board = $session
            ? (new ClinicQueue($clinic, $doctorId, $date, $session->id))->tokens()
            : ['total' => 0, 'booked' => [], 'free' => []];
        $isOpen = $session && $date === $clinic->today() && $clinic->sessionStatus($session) === 'open';
        $available = $isOpen ? $board['free'] : [];

        return $this->success([
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctorId,
            'date' => $date,
            'session_id' => $session?->id,
            'is_holiday' => $clinic->isClosedOn($date),
            'max_tokens' => $clinic->max_tokens,
            'total_tokens' => $board['total'],
            'booked_count' => count($board['booked']),
            'available_count' => count($available),
            'available_tokens' => $available,
        ]);
    }

    /**
     * GET /api/doctor/clinic-token with doctor_id (see staffDoctorId), session_id and optional date
     * (Y-m-d, default today): the running token of that session at the user's clinic.
     */
    public function current(Request $request): JsonResponse
    {
        $clinic = $this->staffClinic($request);
        $doctorId = $this->staffDoctorId($request, $clinic);
        $date = $this->dateFrom($request, $clinic);

        return $this->success($this->runningToken($clinic, $doctorId, $this->sessionFrom($request, $clinic, $date, withRemoved: true), $date));
    }

    /**
     * POST /api/doctor/clinic-token/increase (also /next) with doctor_id (see staffDoctorId) and
     * session_id: move the open session's running token up to the next booked token.
     * Cancelled and rejected tokens are skipped.
     */
    public function increase(Request $request): JsonResponse
    {
        [$data, $moved] = $this->moveRunningToken(
            $request,
            fn (ClinicQueue $queue, int $current) => $queue->bookings()->where('token_no', '>', $current)->min('token_no')
        );

        return $this->success($data, $moved ? 'Now serving token ' . $data['running_token'] . '.' : 'No more tokens are waiting.');
    }

    /**
     * POST /api/doctor/clinic-token/update with clinic_id, doctor_id (see staffDoctorId), session_id,
     * value (the new running token) and expected_running_token (the one the app is showing). The token
     * moves one step at a time, from 0 up to the clinic's max tokens, and only if nobody else has moved
     * it meanwhile (STALE_COUNTER). App versions that don't send expected_running_token can set any value.
     */
    public function change(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'clinic_id' => 'required|integer',
            'value' => 'required|integer|min:0',
            'expected_running_token' => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->has('clinic_id')
                ? 'clinic_id is required.'
                : 'value and expected_running_token must be token numbers (0 or more).');
        }

        $value = (int) $request->input('value');
        $expected = $request->filled('expected_running_token') ? (int) $request->input('expected_running_token') : null;

        [$data] = $this->moveRunningToken($request, function (ClinicQueue $queue, int $current) use ($value, $expected) {
            if ($expected !== null && $expected !== $current) {
                throw new ClinicApiException('STALE_COUNTER', 'The running token has changed to ' . $current . '. Please refresh.', 409, [
                    'session_id' => $queue->sessionId,
                    'running_token' => $current,
                ]);
            }

            if ($expected !== null && abs($value - $current) !== 1) {
                throw new ClinicApiException('INVALID_VALUE', 'The running token can only move by one, to ' . ($current > 0 ? $current - 1 . ' or ' : '') . ($current + 1) . '.');
            }

            if ($queue->clinic->max_tokens && $value > $queue->clinic->max_tokens) {
                throw new ClinicApiException('INVALID_VALUE', 'value cannot be more than ' . $queue->clinic->max_tokens . ', the clinic\'s max tokens.');
            }

            return $value;
        });

        return $this->success($data, $value > 0 ? 'Now serving token ' . $value . '.' : 'Token queue reset.');
    }

    /**
     * POST /api/doctor/clinic-token/decrease with doctor_id (see staffDoctorId) and session_id: move
     * the open session's running token back to the previous booked token, or to 0 (not started)
     * from the first one.
     */
    public function decrease(Request $request): JsonResponse
    {
        [$data, $moved] = $this->moveRunningToken(
            $request,
            fn (ClinicQueue $queue, int $current) => $queue->bookings()->where('token_no', '<', $current)->max('token_no') ?? 0
        );

        return $this->success($data, match (true) {
            ! $moved => 'The token queue has not started yet.',
            $data['running_token'] === 0 => 'Back to the start of the queue.',
            default => 'Now serving token ' . $data['running_token'] . '.',
        });
    }

    /** POST /api/doctor/clinic-token/set with token_no, doctor_id (see staffDoctorId) and session_id: jump to or recall a token; 0 resets. */
    public function set(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'token_no' => 'required|integer|min:0',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first());
        }

        $token = (int) $request->input('token_no');

        [$data] = $this->moveRunningToken($request, function (ClinicQueue $queue) use ($token) {
            if ($token > 0 && ! $queue->bookings()->where('token_no', $token)->exists()) {
                throw new ClinicApiException('INVALID_VALUE', 'Token ' . $token . ' has not been issued for this session.');
            }

            return $token;
        });

        return $this->success($data, $token > 0 ? 'Now serving token ' . $token . '.' : 'Token queue reset.');
    }

    /**
     * GET /api/doctor/clinic-patients with doctor_id, optional date (Y-m-d, default today) and optional
     * session_id: the patients holding a token with that doctor at the user's clinic, in token order.
     * Without session_id it is the whole day, each patient with their session; running_token is then 0,
     * as it belongs to one session. Without doctor_id a doctor sees their own patients; an employee sees
     * the clinic's only doctor's patients, or every doctor's.
     */
    public function patients(Request $request): JsonResponse
    {
        $clinic = $this->staffClinic($request);
        $date = $this->dateFrom($request, $clinic);
        $doctorId = $this->staffDoctorId($request, $clinic, allowAll: true);
        $session = $request->filled('session_id') || $request->filled('session_no')
            ? $this->sessionFrom($request, $clinic, $date, withRemoved: true)
            : null;

        $dayBookings = Appointment::holdingToken()
            ->where('clinic_id', $clinic->id)
            ->where('varAppointment', $date)
            ->when($doctorId, fn ($query) => $query->where('dr_id', $doctorId))
            ->with(['patient:id,name,lastname,phone', 'doctor:id,name,surname', 'bookedBy:id,name,surname,role'])
            ->orderBy('dr_id')
            ->orderBy('startTime')
            ->orderBy('token_no')
            ->get();

        $patients = $dayBookings
            ->when($session, fn (Collection $bookings) => $bookings->where('session_id', $session->id))
            ->map(fn (Appointment $appointment) => [
                'appointment_id' => $appointment->id,
                ...$appointment->bookedSession(),
                'token_no' => (int) $appointment->token_no,
                'name' => $appointment->patientDisplayName(),
                'mobile' => $appointment->patientDisplayMobile(),
                'is_present' => (bool) $appointment->is_present,
                // Token numbers repeat across doctors, so each row says whose token it is.
                'doctor_id' => (int) $appointment->dr_id,
                'doctor_name' => $appointment->doctor ? trim($appointment->doctor->name . ' ' . ($appointment->doctor->surname ?? '')) : null,
                // Link to send the patient: their live token page, no login needed.
                'token_url' => $appointment->publicTokenUrl(),
                // Who at the clinic booked it; null when the patient booked it in the app.
                'booked_by' => $appointment->bookedBySummary(),
            ])
            ->values();

        return $this->success([
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctorId,
            'date' => $date,
            'session_id' => $session?->id,
            'running_token' => $session && $doctorId ? (new ClinicQueue($clinic, $doctorId, $date, $session->id))->runningToken() : 0,
            'total_patients' => $patients->count(),
            'present_count' => $patients->where('is_present', true)->count(),
            'sessions' => $clinic->sessionsHeldOn($date, $dayBookings)
                ->when($session, fn (Collection $sessions) => $sessions->where('session_id', $session->id)->values()),
            'patients' => $patients,
        ]);
    }

    /**
     * POST /api/doctor/clinic-patients/attendance with appointment_id and is_present (1 or 0).
     * Marks whether a patient holding a token at the user's clinic has arrived. The counts are of
     * that token's own queue.
     */
    public function attendance(Request $request): JsonResponse
    {
        $clinic = $this->staffClinic($request);

        $validator = Validator::make($request->all(), [
            'appointment_id' => 'required|integer',
            'is_present' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('appointment_id and is_present (1 or 0) are required.');
        }

        $appointment = Appointment::holdingToken()
            ->where('clinic_id', $clinic->id)
            ->find((int) $request->input('appointment_id'));

        if (! $appointment) {
            return $this->error('Appointment not found in your clinic.');
        }

        $appointment->is_present = $request->boolean('is_present') ? 1 : 0;
        $appointment->save();

        $queue = ClinicQueue::of($appointment, $clinic);

        return $this->success([
            'appointment_id' => $appointment->id,
            'session_id' => $appointment->session_id,
            'token_no' => (int) $appointment->token_no,
            'doctor_id' => $queue->doctorId,
            'date' => $queue->date,
            'is_present' => (bool) $appointment->is_present,
            'total_patients' => $queue->bookings()->count(),
            'present_count' => $queue->bookings()->where('is_present', 1)->count(),
        ], $appointment->is_present ? 'Patient marked present.' : 'Patient marked not present.');
    }

    /**
     * POST /api/doctor/clinic-token/book with doctor_id (see staffDoctorId), session_id, token_no, name,
     * mobile and date (the day the app is showing; refused if that is no longer today). A receptionist
     * or the clinic's doctor books a token in the open session for a walk-in patient who has no Noraya
     * account: only the name and mobile are kept on the booking, and no patient record is created.
     * Returns the booking, the patient's token link and a WhatsApp link to send it.
     */
    public function book(Request $request): JsonResponse
    {
        $clinic = $this->staffClinic($request);

        $validator = Validator::make($request->all(), [
            'token_no' => 'required|integer|min:1',
            'name' => 'required|string|max:255',
            'mobile' => 'required|string|max:20',
        ], [], [
            'token_no' => 'token number',
            'name' => 'full name',
            'mobile' => 'mobile number',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first());
        }

        // Keep a leading + and the digits only, so "+91 98765-43210" and "9876543210" both work.
        $mobile = preg_replace('/(?!^\+)[^\d]/', '', trim((string) $request->input('mobile')));
        $digits = ltrim($mobile, '+');

        if (strlen($digits) < 10 || strlen($digits) > 15) {
            return $this->error('Please enter a valid mobile number.');
        }

        $doctor = User::find($this->staffDoctorId($request, $clinic));
        $this->requireToday($request, $clinic);
        $session = $this->openSessionFrom($request, $clinic);
        $name = trim((string) $request->input('name'));

        $appointment = app(ClinicTokenBooking::class)->book($clinic, $doctor, $session, (int) $request->input('token_no'), [
            'patient_name' => $name,
            'patient_mobile' => $mobile,
            'booked_by' => $request->user()->id,
            // Booked by the clinic itself, so there is no request left for the doctor to accept.
            'chrIsAccepted' => 'Y',
        ]);

        $tokenUrl = $appointment->publicTokenUrl();
        $doctorName = 'Dr. ' . trim($doctor->name . ' ' . ($doctor->surname ?? ''));
        $shareText = 'Hi ' . $name . ', your token at ' . $clinic->name . ' with ' . $doctorName
            . ' is ' . $appointment->token_no . ' on ' . Carbon::parse($appointment->varAppointment)->format('d M Y')
            . ' (' . $session->label() . ').'
            . ' Follow your turn live: ' . $tokenUrl;
        // A 10-digit number is taken as Indian (+91), as the app's numbers are.
        $whatsappNumber = strlen($digits) === 10 ? '91' . $digits : $digits;

        return $this->success([
            'appointment' => $appointment->toTokenBooking(),
            'token_url' => $tokenUrl,
            'share_text' => $shareText,
            'whatsapp_url' => 'https://wa.me/' . $whatsappNumber . '?text=' . rawurlencode($shareText),
            'booked_by' => $appointment->bookedBySummary(),
            // The same booking outside "appointment", as older app versions read it.
            'appointment_id' => $appointment->id,
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctor->id,
            'date' => $appointment->varAppointment,
            'token_no' => (int) $appointment->token_no,
            'patient_name' => $name,
            'mobile' => $mobile,
        ], 'Token booked');
    }

    /**
     * POST /api/doctor/clinic-token/cancel with appointment_id and an optional reason.
     * A receptionist or doctor removes one token booking at their clinic, e.g. one booked
     * with a wrong mobile number: the booking is cancelled and its token number is free to
     * book again. A patient who booked it in the app gets a push saying so.
     */
    public function cancel(Request $request): JsonResponse
    {
        $clinic = $this->staffClinic($request);

        $validator = Validator::make($request->all(), [
            'appointment_id' => 'required|integer',
            'reason' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first());
        }

        $appointment = Appointment::with('patient:id,fcm_token')
            ->whereKey((int) $request->input('appointment_id'))
            ->where('clinic_id', $clinic->id)
            ->where('is_clinic_booking', 1)
            ->first();

        if (! $appointment) {
            return $this->error('Token booking not found in your clinic.');
        }

        if ($appointment->chrIsCanceled === 'Y') {
            return $this->error('This token booking is already cancelled.');
        }

        $token = $appointment->token_no !== null ? (int) $appointment->token_no : null;
        $reason = trim((string) $request->input('reason', ''));

        // The row keeps its token number as history; a cancelled booking no longer holds it.
        $appointment->chrIsCanceled = 'Y';
        // Without a reason the column is left as it is rather than set to NULL.
        if ($reason !== '') {
            $appointment->varCancelReason = $reason;
        }
        $appointment->save();

        $this->notifyCancelled($appointment, $clinic, $reason);

        return $this->success([
            'appointment_id' => $appointment->id,
            'session_id' => $appointment->session_id,
            'status' => 'cancelled',
            'clinic_id' => $clinic->id,
            'doctor_id' => (int) $appointment->dr_id,
            'date' => $appointment->varAppointment,
            'token_no' => $token,
            'patient_name' => $appointment->patientDisplayName(),
        ], $token ? 'Token ' . $token . ' cancelled. It can be booked again.' : 'Token booking cancelled.');
    }

    /**
     * POST /api/doctor/clinic-token/clear with doctor_id (see staffDoctorId), session_id and date (the
     * day the app is showing), both required: cancels every token booked with that doctor in that one
     * session of today and sets its running token back to 0. The cancelled bookings stay as history.
     */
    public function clear(Request $request): JsonResponse
    {
        $clinic = $this->staffClinic($request);
        $doctorId = $this->staffDoctorId($request, $clinic);

        // Clearing the wrong queue can't be undone, so neither is guessed.
        if (! $request->filled('session_id')) {
            throw new ClinicApiException('INVALID_SESSION', 'session_id is required to clear a token queue.');
        }

        if (! $request->filled('date')) {
            return $this->error('date is required to clear a token queue.');
        }

        $this->requireToday($request, $clinic);
        $session = $this->sessionFrom($request, $clinic, $clinic->today());
        $queue = new ClinicQueue($clinic, $doctorId, $clinic->today(), $session->id);

        [$cleared, $waiting] = DB::transaction(function () use ($queue, $clinic, $session, $request) {
            // Same lock as booking, so no token is handed out while clearing.
            Clinic::whereKey($clinic->id)->lockForUpdate()->first();

            $counter = $queue->lock();
            $bookings = $queue->bookings()->with('patient:id,fcm_token')->get();

            Appointment::whereIn('id', $bookings->pluck('id'))->update([
                'chrIsCanceled' => 'Y',
                'varCancelReason' => 'The clinic cleared this session\'s tokens.',
            ]);

            // Patients not called yet need to know; those already seen don't.
            $waiting = $session->statusAt($clinic->localNow()) === 'closed'
                ? collect()
                : $bookings->where('token_no', '>', $counter->current_token);

            $counter->current_token = 0;
            $counter->updated_by = $request->user()->id;
            $counter->save();

            return [$bookings->count(), $waiting];
        });

        // After the response: a push takes a moment for each patient.
        app()->terminating(fn () => $waiting->each(fn (Appointment $booking) => $this->notifyCancelled($booking, $clinic)));

        return $this->success([
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctorId,
            'session_id' => $session->id,
            'date' => $queue->date,
            'cleared_count' => $cleared,
            'cleared_tokens' => $cleared, // older name for cleared_count
            'running_token' => 0,
            'max_tokens' => $clinic->max_tokens,
        ], $cleared > 0
            ? 'Cleared ' . $cleared . ' booked ' . ($cleared === 1 ? 'token' : 'tokens') . '.'
            : 'No booked tokens to clear.');
    }

    /** A session's running token on a date (default today), as every counter API returns it. */
    private function runningToken(Clinic $clinic, int $doctorId, ?ClinicSession $session, ?string $date = null): array
    {
        $date ??= $clinic->today();

        return [
            'clinic_id' => $clinic->id,
            'doctor_id' => $doctorId,
            'date' => $date,
            'session_id' => $session?->id,
            'running_token' => $session ? (new ClinicQueue($clinic, $doctorId, $date, $session->id))->runningToken() : 0,
            'max_tokens' => $clinic->max_tokens,
        ];
    }

    /**
     * Moves the running token of the open session a staff request is about, to what $next returns
     * from the queue and its current token (null or the same number = it stays).
     *
     * @param  Closure(ClinicQueue, int): ?int  $next
     * @return array{0: array, 1: bool}  the running token for the response, and whether it moved
     */
    private function moveRunningToken(Request $request, Closure $next): array
    {
        $clinic = $this->staffClinic($request);
        $doctorId = $this->staffDoctorId($request, $clinic);
        $session = $this->openSessionFrom($request, $clinic);
        $queue = new ClinicQueue($clinic, $doctorId, $clinic->today(), $session->id);

        $moved = DB::transaction(function () use ($queue, $next, $request) {
            $counter = $queue->lock();
            $token = $next($queue, $counter->current_token);

            if ($token === null || (int) $token === $counter->current_token) {
                return false;
            }

            $counter->current_token = (int) $token;
            $counter->updated_by = $request->user()->id;
            $counter->save();

            $this->queueTokenReminders($queue, $counter->current_token);

            return true;
        });

        return [$this->runningToken($clinic, $doctorId, $session), $moved];
    }

    /**
     * Shared checks for the read endpoints: a patient or doctor login, then a clinic and a doctor of
     * it. Patients must name both. Staff default to their own clinic, and to themselves or the
     * clinic's only doctor, and can't read another clinic.
     *
     * @return array{clinic: Clinic, doctor_id: int, patient: ?Patients}
     */
    private function readerContext(Request $request): array
    {
        // Patient token first: Passport clears the Authorization header when it
        // rejects a token, and it would reject every patient token.
        $patient = $this->patientFromToken($request);

        if (! $patient) {
            Auth::shouldUse('api'); // as the auth:api middleware does

            if (! $request->user()) {
                throw new ClinicApiException('UNAUTHENTICATED', 'Unauthorized request', 401);
            }

            $clinic = $this->staffClinic($request);

            return ['clinic' => $clinic, 'doctor_id' => $this->staffDoctorId($request, $clinic), 'patient' => null];
        }

        $validator = Validator::make($request->all(), [
            'clinic_id' => 'required|integer',
            'doctor_id' => 'required|integer',
        ]);

        if ($validator->fails()) {
            throw new ClinicApiException('INVALID_REQUEST', 'clinic_id and doctor_id are required.', 400);
        }

        $clinic = Clinic::find((int) $request->input('clinic_id'))
            ?? throw new ClinicApiException('INVALID_SESSION', 'Clinic not found.');
        $doctorId = (int) $request->input('doctor_id');

        if (! $this->isClinicDoctor($clinic, $doctorId)) {
            throw new ClinicApiException('INVALID_SESSION', 'This doctor is not part of the selected clinic.');
        }

        return ['clinic' => $clinic, 'doctor_id' => $doctorId, 'patient' => $patient];
    }

    /**
     * Marks the bookings now within REMINDER_POSITIONS places after the running token as due a
     * "your turn is coming up" push. Every place is checked, not just the last one, so a late
     * booking, a cancellation or a jump in the token still gets everyone in range; each booking
     * is marked only once, however often the token moves back and forth. The push itself goes out
     * from the clinic:token-reminders job, never from this request, so a slow Firebase call can't
     * hold up the doctor's tap. Call inside the queue transaction.
     */
    private function queueTokenReminders(ClinicQueue $queue, int $runningToken): void
    {
        if ($runningToken === 0) {
            return;
        }

        $dueIds = $queue->bookings()
            ->where('token_no', '>', $runningToken)
            ->orderBy('token_no')
            ->limit(self::REMINDER_POSITIONS)
            ->get(['id', 'token_reminder_sent_at'])
            ->whereNull('token_reminder_sent_at')
            ->pluck('id');

        if ($dueIds->isNotEmpty()) {
            Appointment::whereIn('id', $dueIds)->update(['token_reminder_sent_at' => now()]);
        }
    }

    /** Tells a patient who booked in the app that the clinic cancelled their token. */
    private function notifyCancelled(Appointment $appointment, Clinic $clinic, string $reason = ''): void
    {
        $fcmToken = $appointment->patient?->fcm_token;

        if (empty($fcmToken)) {
            return;
        }

        (new NotificationController())->sendPushNotification(
            $fcmToken,
            'Token cancelled',
            'Your token' . ($appointment->token_no ? ' ' . $appointment->token_no : '') . ' at ' . $clinic->name . ' was cancelled by the clinic.'
                . ($reason !== '' ? ' Reason: ' . $reason : ''),
            'patient',
            [
                'type' => 'clinic_token_cancelled',
                'appointmentId' => $appointment->id,
                'clinicId' => $clinic->id,
            ],
            'clinic_token_cancelled'
        );
    }

    /** The logged-in patient, using the same check as the AuthenticateToken middleware. */
    private function patientFromToken(Request $request): ?Patients
    {
        $token = $request->bearerToken();

        if (! $token) {
            return null;
        }

        try {
            $payload = decrypt($token);
        } catch (DecryptException) {
            return null;
        }

        $patient = is_array($payload) && ! empty($payload['id']) ? Patients::find($payload['id']) : null;

        return $patient && $patient->remember_token === $token ? $patient : null;
    }

    /**
     * The clinic of the logged-in doctor or employee; a posted clinic_id must be that one. It can be
     * temporarily closed (status 0): its lists still work, but none of its sessions is open.
     */
    private function staffClinic(Request $request): Clinic
    {
        $user = $request->user();

        if ($user->chrApproval !== 'Y') {
            throw ClinicApiException::forbidden('Your account is currently pending approval. Please contact your administration for further assistance.');
        }

        $clinic = $user->clinic_id ? Clinic::find($user->clinic_id) : null;

        if (! $clinic) {
            throw ClinicApiException::forbidden('You are not linked to a clinic.');
        }

        if ($request->filled('clinic_id') && (int) $request->input('clinic_id') !== $clinic->id) {
            throw ClinicApiException::forbidden('You are not linked to this clinic.');
        }

        return $clinic;
    }

    /**
     * Whose token queue a staff call works on: the posted doctor_id (a doctor of the
     * clinic), else the logged-in doctor, else the clinic's only doctor. An employee of
     * a clinic with several doctors must send doctor_id, unless $allowAll lets null
     * stand for "every doctor".
     */
    private function staffDoctorId(Request $request, Clinic $clinic, bool $allowAll = false): ?int
    {
        if ($request->filled('doctor_id')) {
            $doctorId = (int) $request->input('doctor_id');

            return $this->isClinicDoctor($clinic, $doctorId)
                ? $doctorId
                : throw ClinicApiException::forbidden('This doctor is not part of your clinic.');
        }

        if (! $request->user()->isEmployee()) {
            return (int) $request->user()->id;
        }

        return $this->onlyDoctorId($clinic)
            ?? ($allowAll ? null : throw new ClinicApiException('INVALID_REQUEST', 'doctor_id is required.', 400));
    }

    /** The clinic's doctor when it has exactly one approved doctor, else null. */
    private function onlyDoctorId(Clinic $clinic): ?int
    {
        $doctorIds = User::doctors()
            ->where('clinic_id', $clinic->id)
            ->where('chrApproval', 'Y')
            ->limit(2)
            ->pluck('id');

        return $doctorIds->count() === 1 ? (int) $doctorIds->first() : null;
    }

    private function isClinicDoctor(Clinic $clinic, int $doctorId): bool
    {
        return User::doctors()->whereKey($doctorId)->where('clinic_id', $clinic->id)->exists();
    }

    /** The optional `date` param (Y-m-d), defaulting to today at the clinic. */
    private function dateFrom(Request $request, Clinic $clinic): string
    {
        if (Validator::make($request->all(), ['date' => 'nullable|date_format:Y-m-d'])->fails()) {
            throw new ClinicApiException('INVALID_REQUEST', 'date must be in Y-m-d format.', 400);
        }

        return $request->input('date') ?: $clinic->today();
    }

    /** Refuses a write made from a screen that still shows another day. */
    private function requireToday(Request $request, Clinic $clinic): void
    {
        if ($this->dateFrom($request, $clinic) !== $clinic->today()) {
            throw ClinicApiException::staleDate();
        }
    }
}
