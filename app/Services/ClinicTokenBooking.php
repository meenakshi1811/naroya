<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Books a clinic token with a doctor: used by the patient app (send-request-clinic)
 * and by clinic staff booking for a walk-in patient. Tokens are numbered per doctor
 * per date, and the clinic row lock keeps two bookings from taking one token.
 */
class ClinicTokenBooking
{
    /** Day window used when the clinic has no hours set (same default as the time-slot API). */
    private const DEFAULT_START = '09:00';
    private const DEFAULT_END = '21:00';

    /**
     * @param  array  $details  Extra appointment fields: patient_id, patient_name, patient_mobile,
     *                          booked_by, chrIsAccepted.
     * @return Appointment|string The new booking, or why the token can't be booked.
     */
    public function book(Clinic $clinic, User $doctor, string $date, int $tokenNo, array $details): Appointment|string
    {
        if ($tokenNo < 1 || ($clinic->max_tokens && $tokenNo > $clinic->max_tokens)) {
            return 'Please choose a valid token number.';
        }

        [$startTime, $endTime] = $this->dayWindow($clinic, $date);

        return DB::transaction(function () use ($clinic, $doctor, $date, $tokenNo, $details, $startTime, $endTime) {
            Clinic::whereKey($clinic->id)->lockForUpdate()->first();

            // Tokens are numbered per doctor: another doctor's token 1 doesn't block this one.
            $takenTokens = Appointment::where('clinic_id', $clinic->id)
                ->where('dr_id', $doctor->id)
                ->where('varAppointment', $date)
                ->where('chrIsCanceled', 'N')
                ->where('chrIsRejected', 'N')
                ->whereNotNull('token_no')
                ->pluck('token_no')
                ->map(fn ($token) => (int) $token)
                ->flip();

            if ($clinic->max_tokens && $takenTokens->count() >= $clinic->max_tokens) {
                return 'No tokens are available with this doctor at ' . $clinic->name . ' on the selected date.';
            }

            if ($takenTokens->has($tokenNo)) {
                return 'Token ' . $tokenNo . ' is already booked. Please choose another token.';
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
            // A token is for the clinic's day, not a slot; the hours keep it visible in
            // the existing appointment lists, which filter on endTime.
            $appointment->startTime = $startTime;
            $appointment->endTime = $endTime;
            $appointment->varSympton = '';
            $appointment->varSymptondesc = '';

            if (isset($details['chrIsAccepted'])) {
                $appointment->chrIsAccepted = $details['chrIsAccepted'];
            }

            $appointment->save();

            return $appointment;
        });
    }

    /** That day's first session start to last session end, or the default day window. */
    private function dayWindow(Clinic $clinic, string $date): array
    {
        $sessions = collect($clinic->sessionsOn($date) ?? [])->sortBy('start')->values();

        if ($sessions->isEmpty()) {
            return [self::DEFAULT_START, self::DEFAULT_END];
        }

        return [$sessions->first()['start'], $sessions->max('end')];
    }
}
