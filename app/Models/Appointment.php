<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class Appointment extends Model
{
    use HasFactory;



    protected $table = 'appointment';


    protected $fillable = [
        'id',
        'patient_id',
        'patient_name',
        'patient_mobile',
        'dr_id',
        'clinic_id',
        'token_no',
        'is_clinic_booking',
        'booked_by',
        'is_present',
        'token_reminder_sent_at',
        'token_reminder_pushed_at',
        'amount',
        'is_freeslot',
        'varAppointment',
        'startTime',
        'endTime',
        'varSympton',
        'varSymptondesc',
        'chrIsAccepted',
        'chrIsRejected',
        'chrIsCanceled',
        'varReason',
        'varCancelReason',
        'charIsPaid',
        'created_at',
        'updated_at'
    ];

    public static function getAcceptedList($patientId = false)
    {
        $currentTime = Carbon::now();  // Get the current time
        
        $twelveHoursLater = $currentTime->copy()->addHours(12);
        $response = Appointment::select('appointment.*', 'users.name as Doctor Name', 'users.surname as surname', 'users.varProfile as varProfile', 'dr_category.title as Speciality','users.varFees as amount')
            ->where('patient_id', $patientId)
            ->where('chrIsAccepted', 'Y')
            ->where('chrIsRejected', 'N')
            ->where('chrIsCanceled','N')
            ->join('users', 'dr_id', 'users.id')
            ->join('dr_category', 'users.category', 'dr_category.id')
            ->whereDate('appointment.varAppointment', '>=', $currentTime->toDateString())  // Only appointments for today or in the future
            ->where(function ($query) use ($currentTime, $twelveHoursLater) {
                // If the appointment is today, check if it is within the next 12 hours
                $query->whereDate('appointment.varAppointment', '>=', $currentTime->toDateString())  // Appointments scheduled after today
                    ->orWhere(function ($subQuery) use ($currentTime, $twelveHoursLater) {
                        // If the appointment is today, check if the start time is within the next 12 hours
                        $subQuery->whereDate('appointment.varAppointment', '=', $currentTime->toDateString())  // Today
                            ->whereTime('appointment.startTime', '>', $currentTime->toTimeString())  // Appointment start time after now
                            ->whereTime('appointment.startTime', '<=', $twelveHoursLater->toTimeString());  // Appointment start time within next 12 hours
                    });
            })
            ->orderBy('appointment.id', 'desc')  // First, sort by date
            // ->orderBy('appointment.startTime', 'asc')
            ->get();

        return $response;
    }


    public static function getAllAcceptedList($patientId, $limit = null, $page = null)
    {
        $currentTime = Carbon::now();  // Get the current time
        $twelveHoursLater = $currentTime->copy()->addHours(12);
        $response = Appointment::select('appointment.*','users.name as Doctor Name', 'users.surname as surname', 'users.varProfile as varProfile', 'dr_category.title as Speciality','users.varFees as amount')
            ->where('patient_id', $patientId)
            ->where('chrIsAccepted', 'Y')
            ->where('chrIsRejected', 'N')
            ->where('chrIsCanceled','N')
            ->join('users', 'dr_id', 'users.id')
            ->join('dr_category', 'users.category', 'dr_category.id')
            ->whereDate('appointment.varAppointment', '>=', $currentTime->toDateString())  // Only appointments for today or in the future
            ->where(function ($query) use ($currentTime, $twelveHoursLater) {
                // If the appointment is today, check if it is within the next 12 hours
                $query->whereDate('appointment.varAppointment', '>=', $currentTime->toDateString())  // Appointments scheduled after today
                    ->orWhere(function ($subQuery) use ($currentTime, $twelveHoursLater) {
                        // If the appointment is today, check if the start time is within the next 12 hours
                        $subQuery->whereDate('appointment.varAppointment', '=', $currentTime->toDateString())  // Today
                            ->whereTime('appointment.startTime', '>', $currentTime->toTimeString())  // Appointment start time after now
                            ->whereTime('appointment.startTime', '<=', $twelveHoursLater->toTimeString());  // Appointment start time within next 12 hours
                    });
            })
            ->orderBy('appointment.varAppointment', 'desc')  // First, sort by date
            ->orderBy('appointment.startTime', 'asc')
            ->get();
        // ->paginate($limit, ['*'], 'page', $page);

        return $response;
    }

    public static function getRejectedList($patientId = false)
    {
        $currentTime = Carbon::now();  // Get the current time
        $twelveHoursLater = $currentTime->copy()->addHours(12);  // Time 12 hours later from now

        // Query appointments based on conditions
        $response = Appointment::select(
            'appointment.*',
            'users.name as Doctor Name',
            'users.surname as surname',
            'users.varProfile as varProfile',
            'dr_category.title as Speciality'
        )
            ->where('patient_id', $patientId)
            ->where('chrIsAccepted', 'N')
            ->where('chrIsRejected', 'Y')
            ->join('users', 'dr_id', 'users.id')
            ->join('dr_category', 'users.category', 'dr_category.id')
            ->whereDate('appointment.varAppointment', '>=', $currentTime->toDateString())  // Only appointments for today or in the future
            ->where(function ($query) use ($currentTime, $twelveHoursLater) {
                // If the appointment is today, check if it is within the next 12 hours
                $query->whereDate('appointment.varAppointment', '>=', $currentTime->toDateString())  // Appointments scheduled after today
                    ->orWhere(function ($subQuery) use ($currentTime, $twelveHoursLater) {
                        // If the appointment is today, check if the start time is within the next 12 hours
                        $subQuery->whereDate('appointment.varAppointment', '=', $currentTime->toDateString())  // Today
                            ->whereTime('appointment.startTime', '>', $currentTime->toTimeString())  // Appointment start time after now
                            ->whereTime('appointment.startTime', '<=', $twelveHoursLater->toTimeString());  // Appointment start time within next 12 hours
                    });
            })
            ->orderBy('appointment.varAppointment', 'desc')  // Sort by appointment date
            ->orderBy('appointment.startTime', 'asc')  // Sort by appointment start time                               
            ->get();

        return $response;
    }
    public static function getAllRejectedList($patientId, $limit = null, $page = null)
    {
        $currentTime = Carbon::now();  // Get the current time
        $twelveHoursLater = $currentTime->copy()->addHours(12);
        $response = Appointment::select('appointment.*', 'users.name as Doctor Name', 'users.surname as surname', 'users.varProfile as varProfile', 'dr_category.title as Speciality')
            ->where('patient_id', $patientId)
            ->where('chrIsAccepted', 'N')
            ->where('chrIsRejected', 'Y')
            ->join('users', 'dr_id', 'users.id')
            ->join('dr_category', 'users.category', 'dr_category.id')
            ->whereDate('appointment.varAppointment', '>=', $currentTime->toDateString())  // Only appointments for today or in the future
            ->where(function ($query) use ($currentTime, $twelveHoursLater) {
                // If the appointment is today, check if it is within the next 12 hours
                $query->whereDate('appointment.varAppointment', '>=', $currentTime->toDateString())  // Appointments scheduled after today
                    ->orWhere(function ($subQuery) use ($currentTime, $twelveHoursLater) {
                        // If the appointment is today, check if the start time is within the next 12 hours
                        $subQuery->whereDate('appointment.varAppointment', '=', $currentTime->toDateString())  // Today
                            ->whereTime('appointment.startTime', '>', $currentTime->toTimeString())  // Appointment start time after now
                            ->whereTime('appointment.startTime', '<=', $twelveHoursLater->toTimeString());  // Appointment start time within next 12 hours
                    });
            })
            ->orderBy('appointment.varAppointment', 'desc')  // First, sort by date
            ->orderBy('appointment.startTime', 'asc')
            ->get();
        // ->paginate($limit, ['*'], 'page', $page);

        return $response;
    }

    public function patient()
    {
        return $this->belongsTo(Patients::class, 'patient_id');
    }

    public function doctor()
    {
        return $this->belongsTo(User::class, 'dr_id');
    }

    /** The clinic doctor or employee who booked the token (none when the patient booked it in the app). */
    public function bookedBy()
    {
        return $this->belongsTo(User::class, 'booked_by');
    }

    /** {id, name, role} of whoever at the clinic booked it, or null for a booking from the patient app. */
    public function bookedBySummary(): ?array
    {
        if (! $this->booked_by) {
            return null;
        }

        $user = $this->bookedBy;

        return [
            'id' => (int) $this->booked_by,
            'name' => $user ? trim($user->name . ' ' . ($user->surname ?? '')) : null,
            'role' => $user?->role,
        ];
    }

    public function clinic()
    {
        return $this->belongsTo(Clinic::class, 'clinic_id');
    }

    /** The name given for this booking, else the patient's registered first and last name. */
    public function patientDisplayName(): string
    {
        $bookingName = trim((string) $this->patient_name);

        if ($bookingName !== '') {
            return $bookingName;
        }

        return trim(($this->patient?->name ?? '') . ' ' . ($this->patient?->lastname ?? ''));
    }

    /** The mobile given for this booking (a walk-in patient booked by clinic staff), else the patient's. */
    public function patientDisplayMobile(): ?string
    {
        $bookingMobile = trim((string) $this->patient_mobile);

        return $bookingMobile !== '' ? $bookingMobile : $this->patient?->phone;
    }

    /**
     * The public page (no login) where the patient follows their clinic token, to share
     * with them. It shows the queue for the day it is opened, so it is meant for the
     * appointment date. Null when the booking holds no token.
     */
    public function publicTokenUrl(): ?string
    {
        if (! $this->clinic_id || $this->token_no === null) {
            return null;
        }

        return route('public.clinic.token', [
            'clinic' => $this->clinic_id,
            'doctor' => $this->dr_id,
            'token' => $this->token_no,
        ]);
    }

    /** Leaves out tokens booked at a clinic, which aren't time-slot consultations. */
    public function scopeWithoutClinicBookings($query)
    {
        return $query->where($query->qualifyColumn('is_clinic_booking'), 0);
    }

    public function hasPaidSlotConflict(): bool
    {
        return static::query()
            ->where('dr_id', $this->dr_id)
            ->where('varAppointment', $this->varAppointment)
            ->where('id', '!=', $this->id)
            ->where('chrIsCanceled', 'N')
            ->where('chrIsRejected', 'N')
            ->where('charIsPaid', 'Y')
            ->where('chrIsAccepted', 'Y')
            ->where(function ($query) {
                $query->where('startTime', '<=', $this->startTime)
                    ->where('endTime', '>=', $this->endTime);
            })
            ->exists();
    }
}
