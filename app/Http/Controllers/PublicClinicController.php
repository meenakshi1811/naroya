<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicTokenQueue;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Public, read-only token page (no login). Clinic staff book a token and send the
 * patient their link, /clinic/{clinic}/doctor/{doctor}/token/{token}, which shows the
 * doctor's running token next to the patient's own. It never shows who holds a token.
 */
class PublicClinicController extends Controller
{
    /** Seconds the doctor's queue is cached: every open page polls it, and tokens move slowly. */
    private const QUEUE_TTL = 5;

    /**
     * GET /clinic/{clinic} (the link in the clinic's QR code): straight to the doctor's
     * page when the clinic has one doctor, otherwise a list to choose the doctor from.
     */
    public function clinic(int $clinic)
    {
        $clinic = $this->activeClinic($clinic);
        $doctors = $this->clinicDoctors($clinic);

        if ($doctors->count() === 1) {
            return redirect()->route('public.clinic.doctor', ['clinic' => $clinic->id, 'doctor' => $doctors->first()->id]);
        }

        return response()->view('public.clinic-tokens', [
            'clinic' => $clinic,
            'doctor' => null,
            'doctors' => $doctors,
            'status' => null,
            'boardUrl' => null,
            'date' => Carbon::now(),
        ]);
    }

    /** GET /clinic/{clinic}/doctor/{doctor}: who the doctor is serving now. */
    public function show(int $clinic, int $doctor)
    {
        return $this->page($clinic, $doctor, null);
    }

    /** GET /clinic/{clinic}/doctor/{doctor}/token/{token}: the patient's link, with their token. */
    public function token(int $clinic, int $doctor, int $token)
    {
        return $this->page($clinic, $doctor, $token);
    }

    /** GET /clinic/{clinic}/doctor/{doctor}/board?token=: the same status as JSON, polled by the page. */
    public function boardJson(int $clinic, int $doctor): JsonResponse
    {
        $clinic = $this->activeClinic($clinic);
        $doctor = $this->clinicDoctors($clinic)->firstWhere('id', $doctor) ?? abort(404);
        $token = request()->integer('token') ?: null;

        return response()->json($this->status($clinic, $doctor, $token))
            ->header('Cache-Control', 'no-store');
    }

    private function page(int $clinicId, int $doctorId, ?int $token)
    {
        $clinic = $this->activeClinic($clinicId);
        $doctor = $this->clinicDoctors($clinic)->firstWhere('id', $doctorId) ?? abort(404);

        if ($token !== null && $token < 1) {
            abort(404);
        }

        return response()->view('public.clinic-tokens', [
            'clinic' => $clinic,
            'doctor' => $doctor,
            'doctors' => collect(),
            'status' => $this->status($clinic, $doctor, $token),
            'boardUrl' => route('public.clinic.board', array_filter([
                'clinic' => $clinic->id,
                'doctor' => $doctor->id,
                'token' => $token,
            ])),
            'date' => Carbon::now(),
        ]);
    }

    /**
     * Today's running token and, for a patient's link, where their token stands:
     * waiting (with how many patients are ahead), now being served, already passed,
     * or not booked today.
     */
    private function status(Clinic $clinic, User $doctor, ?int $token): array
    {
        $date = Carbon::now()->toDateString();
        [$running, $booked] = $this->queue($clinic, $doctor, $date);

        $mine = null;
        if ($token !== null) {
            $state = match (true) {
                ! in_array($token, $booked, true) => 'not_booked',
                $running === $token => 'serving',
                $running > $token => 'passed',
                default => 'waiting',
            };

            $mine = [
                'token_no' => $token,
                'state' => $state,
                // Booked tokens still to be called before this one.
                'ahead' => $state === 'waiting'
                    ? count(array_filter($booked, fn (int $number) => $number > $running && $number < $token))
                    : 0,
            ];
        }

        return [
            'date' => $date,
            'running_token' => $running,
            'my_token' => $mine,
            'updated_at' => Carbon::now()->format('g:i:s A'),
        ];
    }

    /** The doctor's running token and booked token numbers today (cancelled and rejected ones are free). */
    private function queue(Clinic $clinic, User $doctor, string $date): array
    {
        return Cache::remember(
            "public_clinic_queue:{$clinic->id}:{$doctor->id}:{$date}",
            self::QUEUE_TTL,
            fn () => [
                (int) ClinicTokenQueue::where('clinic_id', $clinic->id)
                    ->where('doctor_id', $doctor->id)
                    ->where('queue_date', $date)
                    ->value('current_token'),
                Appointment::where('clinic_id', $clinic->id)
                    ->where('dr_id', $doctor->id)
                    ->where('varAppointment', $date)
                    ->where('chrIsCanceled', 'N')
                    ->where('chrIsRejected', 'N')
                    ->whereNotNull('token_no')
                    ->pluck('token_no')
                    ->map(fn ($number) => (int) $number)
                    ->unique()
                    ->values()
                    ->all(),
            ]
        );
    }

    private function activeClinic(int $id): Clinic
    {
        return Clinic::where('is_active', true)->findOrFail($id);
    }

    /** The clinic's approved doctors, by name. */
    private function clinicDoctors(Clinic $clinic)
    {
        return User::doctors()
            ->where('clinic_id', $clinic->id)
            ->where('chrApproval', 'Y')
            ->with('categoryRel:id,title')
            ->orderBy('name')
            ->get(['id', 'name', 'surname', 'category', 'clinic_id']);
    }
}
