<?php

namespace App\Http\Controllers;

use App\Exceptions\ClinicApiException;
use App\Http\Controllers\Concerns\ServesClinicApps;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicTokenQueue;
use App\Models\Patients;
use App\Models\User;
use App\Services\ClinicTokenBooking;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Token booking at a clinic, kept apart from PatientController::sendRequest so the
 * time-slot booking API stays untouched. The patient picks a token on the token map
 * instead of a time slot.
 */
class ClinicAppointmentController extends Controller
{
    use ServesClinicApps;

    /**
     * POST /api/patient/send-request-clinic with clinic_id, doctor_id, session_id (from
     * /api/clinic-sessions), token_no and optional name. Books the token in today's session, which
     * must be open. A patient can hold one token a day with a doctor at a clinic.
     */
    public function sendRequest(Request $request): JsonResponse
    {
        $patient = $this->patient($request);

        $validator = Validator::make($request->all(), [
            'clinic_id' => 'required|integer',
            'doctor_id' => 'required|integer',
            'token_no' => 'required|integer|min:1',
            'name' => 'nullable|string|max:255',
            'date' => 'nullable|date_format:Y-m-d', // sent by older app versions
        ], [
            'date.date_format' => 'date must be in Y-m-d format.',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first());
        }

        $clinic = Clinic::find((int) $request->input('clinic_id'))
            ?? throw new ClinicApiException('INVALID_SESSION', 'Clinic not found.');

        $doctor = User::doctors()
            ->whereKey((int) $request->input('doctor_id'))
            ->where('clinic_id', $clinic->id)
            ->where('chrApproval', 'Y')
            ->first() ?? throw new ClinicApiException('INVALID_SESSION', 'This doctor is not part of the selected clinic.');

        if ($request->filled('date') && $request->input('date') !== $clinic->today()) {
            throw ClinicApiException::staleDate();
        }

        $session = $this->openSessionFrom($request, $clinic);

        // The posted name is the patient's name for this booking only; the name they
        // registered with stays as it is.
        $postedName = trim((string) $request->input('name', ''));

        $appointment = app(ClinicTokenBooking::class)->book($clinic, $doctor, $session, (int) $request->input('token_no'), [
            'patient_id' => $patient->id,
            'patient_name' => $postedName !== '' ? $postedName : null,
        ]);

        if ($doctor->fcm_token) {
            (new NotificationController())->sendPushNotification(
                $doctor->fcm_token,
                'New Appointment Request',
                'You have a new appointment request from ' . $appointment->patientDisplayName() . ' (token ' . $appointment->token_no . ', ' . $session->label() . ')',
                'doctor',
                [
                    'type' => 'new_appointment_request',
                    'appointmentId' => (string) $appointment->id,
                ],
                'new_appointment_request'
            );
        }

        return $this->success([
            // The booking's own columns first, as older app versions read them.
            'appointment' => array_merge($appointment->attributesToArray(), $appointment->toTokenBooking()),
            'patient_name' => $appointment->patientDisplayName(),
            'token_no' => (int) $appointment->token_no,
            'token_url' => $appointment->publicTokenUrl(),
            'clinic' => ['id' => $clinic->id, 'name' => $clinic->name],
        ], 'Token booked');
    }

    /**
     * GET|POST /api/patient/my-clinic-tokens with optional clinic_id, doctor_id and date (Y-m-d).
     * The logged-in patient's booked clinic tokens: upcoming ones (today onward) by default,
     * or only the given date. Each comes with its appointment_id, needed to cancel it, the session
     * and hours it was booked for, and that session's running token.
     */
    public function myTokens(Request $request): JsonResponse
    {
        $patient = $this->patient($request);

        $validator = Validator::make($request->all(), [
            'clinic_id' => 'nullable|integer',
            'doctor_id' => 'nullable|integer',
            'date' => 'nullable|date_format:Y-m-d',
        ], [
            'date.date_format' => 'date must be in Y-m-d format.',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first());
        }

        $appointments = Appointment::holdingToken()
            ->where('patient_id', $patient->id)
            ->whereNotNull('clinic_id')
            ->when(
                $request->filled('date'),
                fn ($query) => $query->where('varAppointment', $request->input('date')),
                fn ($query) => $query->where('varAppointment', '>=', Carbon::now()->toDateString())
            )
            ->when($request->filled('clinic_id'), fn ($query) => $query->where('clinic_id', (int) $request->input('clinic_id')))
            ->when($request->filled('doctor_id'), fn ($query) => $query->where('dr_id', (int) $request->input('doctor_id')))
            ->with(['clinic:id,name', 'doctor:id,name,surname', 'patient:id,name,lastname'])
            ->orderBy('varAppointment')
            ->orderBy('startTime')
            ->orderBy('token_no')
            ->get();

        // The running token of each booking's queue, in one query.
        $queueKey = fn ($clinicId, $doctorId, $date, $sessionId) => $clinicId . '|' . $doctorId . '|' . Carbon::parse($date)->toDateString() . '|' . (int) $sessionId;
        $runningTokens = ClinicTokenQueue::whereIn('clinic_id', $appointments->pluck('clinic_id')->unique())
            ->whereIn('doctor_id', $appointments->pluck('dr_id')->unique())
            ->whereIn('queue_date', $appointments->pluck('varAppointment')->unique())
            ->get()
            ->mapWithKeys(fn (ClinicTokenQueue $queue) => [
                $queueKey($queue->clinic_id, $queue->doctor_id, $queue->queue_date, $queue->session_id) => $queue->current_token,
            ]);

        $tokens = $appointments->map(fn (Appointment $appointment) => [
            'appointment_id' => $appointment->id,
            'name' => $appointment->patientDisplayName(),
            'patient_name' => $appointment->patientDisplayName(),
            'token_no' => (int) $appointment->token_no,
            'date' => $appointment->varAppointment,
            'clinic_id' => (int) $appointment->clinic_id,
            'clinic_name' => $appointment->clinic?->name,
            'doctor_id' => (int) $appointment->dr_id,
            'doctor_name' => $appointment->doctor ? trim($appointment->doctor->name . ' ' . ($appointment->doctor->surname ?? '')) : null,
            'status' => 'booked',
            ...$appointment->bookedSession(),
            'running_token' => $runningTokens[$queueKey($appointment->clinic_id, $appointment->dr_id, $appointment->varAppointment, $appointment->session_id)] ?? 0,
            'token_url' => $appointment->publicTokenUrl(),
        ])->values();

        return $this->success([
            'tokens' => $tokens,
        ]);
    }

    /**
     * POST /api/patient/cancel-appointment-clinic with appointment_id and an optional reason.
     * Same as /patient/cancel-appointment for a clinic booking, but it also frees the
     * token and only lets the patient cancel their own appointment.
     */
    public function cancel(Request $request): JsonResponse
    {
        $patient = $this->patient($request);

        $validator = Validator::make($request->all(), [
            'appointment_id' => 'required|integer',
            'reason' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first());
        }

        $appointment = Appointment::with('doctor')
            ->whereKey((int) $request->input('appointment_id'))
            ->where('patient_id', $patient->id)
            ->whereNotNull('clinic_id')
            ->first();

        if (! $appointment) {
            return $this->error('Clinic appointment not found.');
        }

        if ($appointment->chrIsCanceled === 'Y') {
            return $this->error('This appointment is already cancelled.');
        }

        if ($appointment->chrIsRejected === 'Y') {
            return $this->error('This appointment was rejected by the doctor and cannot be cancelled.');
        }

        $releasedToken = $appointment->token_no !== null ? (int) $appointment->token_no : null;
        $reason = trim((string) $request->input('reason', ''));

        // The row keeps its token number as history; a cancelled booking no longer holds it.
        $appointment->chrIsCanceled = 'Y';
        // Without a reason the column is left as it is rather than set to NULL.
        if ($reason !== '') {
            $appointment->varCancelReason = $reason;
        }
        $appointment->save();

        $doctor = $appointment->doctor;

        if ($doctor && $doctor->fcm_token) {
            (new NotificationController())->sendPushNotification(
                $doctor->fcm_token,
                'Appointment Canceled',
                'The appointment with ' . $appointment->patientDisplayName() . ($releasedToken ? " (token {$releasedToken})" : '') . ' has been canceled.' . ($reason !== '' ? " Reason: {$reason}" : ''),
                'doctor',
                [
                    'type' => 'appointment_canceled',
                    'appointmentId' => (string) $appointment->id,
                ],
                'appointment_canceled'
            );
        }

        return $this->success([
            'appointment_id' => $appointment->id,
            'clinic_id' => $appointment->clinic_id,
            'session_id' => $appointment->session_id,
            'token_no' => $releasedToken,
            // Same patient block as /patient/cancel-appointment returns.
            'user' => [
                'id' => $patient->id,
                'name' => $patient->name,
                'lastname' => $patient->lastname,
                'country' => $patient->country,
                'state' => $patient->state,
                'email' => $patient->email,
                'varProfile' => $patient->varProfile
                    ? config('app.url') . 'api/patientprofile/' . $patient->varProfile
                    : 'null',
            ],
        ], 'Appointment cancelled successfully!');
    }

    /** The logged-in patient; the AuthenticateToken middleware has already verified the token. */
    private function patient(Request $request): Patients
    {
        return Patients::find(decrypt($request->bearerToken())['id'] ?? null)
            ?? throw new ClinicApiException('UNAUTHENTICATED', 'Unauthorized request', 401);
    }
}
