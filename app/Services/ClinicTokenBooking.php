<?php

namespace App\Services;

use App\Exceptions\ClinicApiException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicSession;
use App\Models\User;
use App\Support\ClinicQueue;
use Illuminate\Support\Facades\DB;

/**
 * Books a clinic token for today's open session: used by the patient app (send-request-clinic)
 * and by clinic staff booking for a walk-in patient. The lock on the clinic row keeps two
 * bookings from taking one token, and the hours from changing in between.
 */
class ClinicTokenBooking
{
    /**
     * @param  array  $details  Extra appointment fields: patient_id, patient_name, patient_mobile,
     *                          booked_by, chrIsAccepted.
     *
     * @throws ClinicApiException  SESSION_CLOSED, ALREADY_BOOKED, INVALID_TOKEN or TOKEN_ALREADY_BOOKED
     */
    public function book(Clinic $clinic, User $doctor, ClinicSession $session, int $tokenNo, array $details): Appointment
    {
        return DB::transaction(function () use ($clinic, $doctor, $session, $tokenNo, $details) {
            // Everything below is read after the lock, so it is what the last booking or edit left.
            $clinic = Clinic::whereKey($clinic->id)->lockForUpdate()->firstOrFail();
            $date = $clinic->today();
            $openSession = $clinic->openSession();

            if ($openSession?->id !== $session->id) {
                throw ClinicApiException::sessionClosed($clinic, $clinic->sessionsOn($date)->firstWhere('id', $session->id));
            }

            $this->checkPatientHasNoToken($clinic, $doctor, $date, $details['patient_id'] ?? null);

            if ($tokenNo < 1 || ($clinic->max_tokens && $tokenNo > $clinic->max_tokens)) {
                throw new ClinicApiException('INVALID_TOKEN', 'Please choose a valid token number.');
            }

            $tokens = (new ClinicQueue($clinic, $doctor->id, $date, $openSession->id))->tokens();

            if (in_array($tokenNo, $tokens['booked'], true)) {
                throw new ClinicApiException('TOKEN_ALREADY_BOOKED', 'Token ' . $tokenNo . ' is already booked. Please select another token.', 409);
            }

            $appointment = new Appointment();
            $appointment->patient_id = $details['patient_id'] ?? null;
            $appointment->patient_name = $details['patient_name'] ?? null;
            $appointment->patient_mobile = $details['patient_mobile'] ?? null;
            $appointment->booked_by = $details['booked_by'] ?? null;
            $appointment->dr_id = $doctor->id;
            $appointment->clinic_id = $clinic->id;
            $appointment->token_no = $tokenNo;
            $appointment->is_clinic_booking = 1;
            $appointment->amount = $doctor->varFees ?? null;
            $appointment->is_freeslot = 0;
            $appointment->varAppointment = $date;
            // The session as it is now: the booking keeps showing it if the schedule changes later.
            $appointment->session_id = $openSession->id;
            $appointment->session_number = $openSession->number;
            $appointment->startTime = $openSession->start_time;
            $appointment->endTime = $openSession->end_time;
            $appointment->varSympton = '';
            $appointment->varSymptondesc = '';

            if (isset($details['chrIsAccepted'])) {
                $appointment->chrIsAccepted = $details['chrIsAccepted'];
            }

            $appointment->save();

            return $appointment->setRelation('clinic', $clinic);
        });
    }

    /** A patient can hold one token a day with a doctor at a clinic: the app shows a single booking for them. */
    private function checkPatientHasNoToken(Clinic $clinic, User $doctor, string $date, ?int $patientId): void
    {
        $booked = $patientId === null ? null : Appointment::holdingToken()
            ->where('patient_id', $patientId)
            ->where('clinic_id', $clinic->id)
            ->where('dr_id', $doctor->id)
            ->where('varAppointment', $date)
            ->first();

        if ($booked) {
            throw new ClinicApiException(
                'ALREADY_BOOKED',
                'You already have token ' . $booked->token_no . ' with this doctor today. Cancel it to book another one.',
                409,
                ['appointment_id' => $booked->id]
            );
        }
    }
}
