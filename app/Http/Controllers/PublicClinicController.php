<?php

namespace App\Http\Controllers;

use App\Models\Clinic;
use App\Models\ClinicSession;
use App\Models\User;
use App\Support\ClinicQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Public, read-only token page (no login). Clinic staff book a token and send the
 * patient their link, /clinic/{clinic}/doctor/{doctor}/token/{token}?session=&date=, which
 * shows the running token of that session next to the patient's own. It never shows who holds
 * a token.
 */
class PublicClinicController extends Controller
{
    /** Seconds a queue is cached: every open page polls it, and tokens move slowly. */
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
            'session' => null,
            'boardUrl' => null,
            'date' => $clinic->localNow(),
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

    /** GET /clinic/{clinic}/doctor/{doctor}/board?token=&session=&date=: the same status as JSON, polled by the page. */
    public function boardJson(int $clinic, int $doctor): JsonResponse
    {
        $clinic = $this->activeClinic($clinic);
        $doctor = $this->clinicDoctors($clinic)->firstWhere('id', $doctor) ?? abort(404);
        $token = request()->integer('token') ?: null;

        return response()->json($this->status($clinic, $doctor, $this->session($clinic), $token))
            ->header('Cache-Control', 'no-store');
    }

    private function page(int $clinicId, int $doctorId, ?int $token)
    {
        $clinic = $this->activeClinic($clinicId);
        $doctor = $this->clinicDoctors($clinic)->firstWhere('id', $doctorId) ?? abort(404);

        if ($token !== null && $token < 1) {
            abort(404);
        }

        $session = $this->session($clinic);

        return response()->view('public.clinic-tokens', [
            'clinic' => $clinic,
            'doctor' => $doctor,
            'doctors' => collect(),
            'session' => $session,
            'status' => $this->status($clinic, $doctor, $session, $token),
            'boardUrl' => route('public.clinic.board', array_filter([
                'clinic' => $clinic->id,
                'doctor' => $doctor->id,
                'token' => $token,
                ...request()->only(['session', 'date']),
            ])),
            'date' => $clinic->localNow(),
        ]);
    }

    /**
     * The session of today the page is about: the link's own, else the open one, else the next one,
     * else the last. Null when the clinic has none today.
     */
    private function session(Clinic $clinic): ?ClinicSession
    {
        $sessions = $clinic->sessionsOn($clinic->today());

        return $sessions->firstWhere('id', request()->integer('session'))
            ?? $clinic->openSession()
            ?? $sessions->first(fn (ClinicSession $session) => $clinic->sessionStatus($session) === 'upcoming')
            ?? $sessions->last();
    }

    /** Whether the page shows the very session and date the link names. Links made before sessions name neither. */
    private function isLinkFor(?ClinicSession $session, string $date): bool
    {
        $linkSession = request()->integer('session');
        $linkDate = request()->query('date');

        return (! $linkSession || $linkSession === $session?->id) && (! $linkDate || $linkDate === $date);
    }

    /**
     * The session's running token today and, for a patient's link, where their token stands:
     * waiting (with how many patients are ahead), now being served, already passed,
     * or not booked today.
     */
    private function status(Clinic $clinic, User $doctor, ?ClinicSession $session, ?int $token): array
    {
        $date = $clinic->today();
        [$running, $booked] = $session ? $this->queue($clinic, $doctor, $date, $session) : [0, []];

        $mine = null;
        if ($token !== null) {
            $state = match (true) {
                ! in_array($token, $booked, true) || ! $this->isLinkFor($session, $date) => 'not_booked',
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
            'session_id' => $session?->id,
            'running_token' => $running,
            'my_token' => $mine,
            'updated_at' => $clinic->localNow()->format('g:i:s A'),
        ];
    }

    /** The session's running token and booked token numbers today. */
    private function queue(Clinic $clinic, User $doctor, string $date, ClinicSession $session): array
    {
        return Cache::remember(
            "public_clinic_queue:{$clinic->id}:{$doctor->id}:{$date}:{$session->id}",
            self::QUEUE_TTL,
            function () use ($clinic, $doctor, $date, $session) {
                $queue = new ClinicQueue($clinic, $doctor->id, $date, $session->id);

                return [$queue->runningToken(), $queue->tokens()['booked']];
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
