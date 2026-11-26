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
 * Public, read-only token page for a clinic doctor (no login), e.g. opened from the
 * clinic's QR code or shown on a waiting-room screen. It shows today's token map and
 * the running token only: never who holds a token.
 */
class PublicClinicController extends Controller
{
    /** Seconds the board is cached: every open page polls it, and tokens move slowly. */
    private const BOARD_TTL = 5;

    /** GET /clinic/{clinic}: the clinic's first doctor's page (the page lets you switch doctor). */
    public function clinic(int $clinic)
    {
        $clinic = $this->activeClinic($clinic);
        $doctor = $this->clinicDoctors($clinic)->first();

        if (! $doctor) {
            return response()->view('public.clinic-tokens', [
                'clinic' => $clinic,
                'doctor' => null,
                'doctors' => collect(),
                'board' => null,
                'date' => Carbon::now(),
            ]);
        }

        return redirect()->route('public.clinic.doctor', ['clinic' => $clinic->id, 'doctor' => $doctor->id]);
    }

    /** GET /clinic/{clinic}/doctor/{doctor}: today's token map for that doctor. */
    public function show(int $clinic, int $doctor)
    {
        $clinic = $this->activeClinic($clinic);
        $doctors = $this->clinicDoctors($clinic);
        $doctor = $doctors->firstWhere('id', $doctor) ?? abort(404);

        return response()->view('public.clinic-tokens', [
            'clinic' => $clinic,
            'doctor' => $doctor,
            'doctors' => $doctors,
            'board' => $this->board($clinic, $doctor),
            'date' => Carbon::now(),
        ]);
    }

    /** GET /clinic/{clinic}/doctor/{doctor}/board: the same board as JSON, polled by the page. */
    public function boardJson(int $clinic, int $doctor): JsonResponse
    {
        $clinic = $this->activeClinic($clinic);
        $doctor = $this->clinicDoctors($clinic)->firstWhere('id', $doctor) ?? abort(404);

        return response()->json($this->board($clinic, $doctor))
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Running token and every token 1..total with its status (available, booked or
     * current). Same rules as the apps' token map: cancelled and rejected bookings free
     * their token, and without a daily max it is what's booked plus one free token.
     */
    private function board(Clinic $clinic, User $doctor): array
    {
        $date = Carbon::now()->toDateString();

        return Cache::remember(
            "public_clinic_board:{$clinic->id}:{$doctor->id}:{$date}",
            self::BOARD_TTL,
            function () use ($clinic, $doctor, $date) {
                $booked = Appointment::where('clinic_id', $clinic->id)
                    ->where('dr_id', $doctor->id)
                    ->where('varAppointment', $date)
                    ->where('chrIsCanceled', 'N')
                    ->where('chrIsRejected', 'N')
                    ->whereNotNull('token_no')
                    ->pluck('token_no')
                    ->map(fn ($token) => (int) $token)
                    ->unique()
                    ->flip();

                $highestBooked = $booked->keys()->max() ?? 0;
                $total = max($clinic->max_tokens ?: $highestBooked + 1, $highestBooked);

                $running = (int) ClinicTokenQueue::where('clinic_id', $clinic->id)
                    ->where('doctor_id', $doctor->id)
                    ->where('queue_date', $date)
                    ->value('current_token');

                $tokens = [];
                for ($number = 1; $number <= $total; $number++) {
                    $tokens[] = [
                        'token_no' => $number,
                        'status' => $number === $running ? 'current' : ($booked->has($number) ? 'booked' : 'available'),
                    ];
                }

                return [
                    'date' => $date,
                    'running_token' => $running,
                    'total_tokens' => $total,
                    'booked_count' => $booked->count(),
                    'available_count' => $total - $booked->count(),
                    'tokens' => $tokens,
                    'updated_at' => Carbon::now()->format('g:i:s A'),
                ];
            }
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
