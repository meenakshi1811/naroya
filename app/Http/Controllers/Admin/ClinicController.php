<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ProvidesLocationOptions;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicTokenQueue;
use App\Models\Language;
use App\Models\User;
use App\Support\ClinicHours;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class ClinicController extends Controller
{
    use ProvidesLocationOptions;

    public function index(Request $request)
    {
        $search = trim((string) $request->input('search', ''));
        $status = $request->input('status', 'all');

        if (! in_array($status, ['all', 'active', 'inactive'], true)) {
            $status = 'all';
        }

        $clinics = Clinic::query()
            ->with(['cityRel:id,name', 'stateRel:id,name'])
            ->withCount(['doctors', 'employees'])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($inner) use ($search) {
                    $inner->where('name', 'like', '%' . $search . '%')
                        ->orWhere('registration_no', 'like', '%' . $search . '%')
                        ->orWhere('email', 'like', '%' . $search . '%')
                        ->orWhere('phone', 'like', '%' . $search . '%');
                });
            })
            ->when($status !== 'all', fn ($query) => $query->where('is_active', $status === 'active'))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        $stats = [
            'total' => Clinic::count(),
            'active' => Clinic::where('is_active', true)->count(),
            'doctors' => User::doctors()->whereNotNull('clinic_id')->count(),
            'employees' => User::where('role', User::ROLE_EMPLOYEE)->whereNotNull('clinic_id')->count(),
        ];

        return view('admin.clinics.index', compact('clinics', 'stats', 'search', 'status'));
    }

    public function create()
    {
        $clinic = new Clinic(['is_active' => true]);

        return view('admin.clinics.form', array_merge(
            ['clinic' => $clinic],
            $this->locationOptions(old('state'))
        ));
    }

    public function store(Request $request)
    {
        $validated = $this->validateClinic($request);

        $clinic = new Clinic(Arr::except($validated, ['logo']));
        $clinic->is_active = $request->boolean('is_active');

        if ($request->hasFile('logo')) {
            $clinic->logo = $this->storeLogo($request->file('logo'));
        }

        $clinic->save();

        return redirect()
            ->route('admin.clinic.show', $clinic)
            ->with('success', 'Clinic profile created. You can now add doctors and employees to it.');
    }

    public function show(Clinic $clinic)
    {
        $clinic->load(['countryRel:id,countryname', 'stateRel:id,name', 'cityRel:id,name']);

        $members = $clinic->members()
            ->with('categoryRel:id,title')
            ->orderBy('role')
            ->orderBy('name')
            ->get([
                'id', 'name', 'surname', 'email', 'phoneNumber', 'role', 'category',
                'varSpeciality', 'varProfile', 'chrApproval', 'clinic_id', 'created_at', 'language_ids',
            ]);

        // The languages each doctor speaks (English, Hindi, ...).
        $languageNames = Language::withTrashed()->whereIn('id', $members->pluck('language_ids')->flatten()->filter()->unique()->all())->pluck('language_name', 'id');

        $availableDoctors = User::doctors()
            ->whereNull('clinic_id')
            ->orderBy('name')
            ->get(['id', 'name', 'surname', 'email', 'chrApproval', 'varProfile']);

        return view('admin.clinics.show', compact('clinic', 'members', 'availableDoctors', 'languageNames'));
    }

    /**
     * Date-wise appointments booked at the clinic and how a doctor's daily tokens are
     * occupied. Tokens and the running token are per doctor, so the page shows one
     * doctor at a time (?doctor=id), defaulting to the first doctor with bookings.
     */
    public function appointments(Request $request, Clinic $clinic)
    {
        $date = $this->selectedDate($request->input('date'));
        $dateString = $date->toDateString();

        $dayAppointments = Appointment::query()
            ->where('clinic_id', $clinic->id)
            ->where('varAppointment', $dateString)
            ->with(['patient:id,name,lastname,phone', 'doctor:id,name,surname'])
            // Token holders first in token order, then anything without a token.
            ->orderByRaw('token_no IS NULL')
            ->orderBy('token_no')
            ->orderBy('startTime')
            ->get();

        // The clinic's doctors, plus any who have left but still have bookings that day.
        $bookingCounts = $dayAppointments->countBy('dr_id');
        $doctors = User::whereIn('id', $clinic->doctors()->pluck('id')->merge($bookingCounts->keys())->unique())
            ->orderBy('name')
            ->get(['id', 'name', 'surname']);

        $doctor = $doctors->firstWhere('id', (int) $request->input('doctor'))
            ?? $doctors->first(fn (User $doctor) => $bookingCounts->has($doctor->id))
            ?? $doctors->first();

        $appointments = $doctor ? $dayAppointments->where('dr_id', $doctor->id)->values() : collect();

        $isActive = fn (Appointment $appointment) => $appointment->chrIsCanceled !== 'Y' && $appointment->chrIsRejected !== 'Y';

        // Tokens held by active bookings, keyed by number (same rule the apps use).
        $occupied = $appointments
            ->filter(fn (Appointment $appointment) => $isActive($appointment) && $appointment->token_no !== null)
            ->keyBy(fn (Appointment $appointment) => (int) $appointment->token_no);

        $highestBooked = $occupied->keys()->max() ?? 0;
        $totalTokens = max($clinic->max_tokens ?: $highestBooked + 1, $highestBooked);

        $runningToken = $doctor
            ? (int) ClinicTokenQueue::where('clinic_id', $clinic->id)
                ->where('doctor_id', $doctor->id)
                ->where('queue_date', $dateString)
                ->value('current_token')
            : 0;

        $stats = [
            'occupied' => $occupied->count(),
            'available' => max(0, $totalTokens - $occupied->count()),
            'present' => $occupied->filter(fn (Appointment $appointment) => (int) $appointment->is_present === 1)->count(),
            'cancelled' => $appointments->reject($isActive)->count(),
        ];

        return view('admin.clinics.appointments', compact(
            'clinic', 'date', 'doctors', 'doctor', 'bookingCounts', 'appointments', 'occupied', 'totalTokens', 'runningToken', 'stats'
        ));
    }

    public function edit(Clinic $clinic)
    {
        return view('admin.clinics.form', array_merge(
            ['clinic' => $clinic],
            $this->locationOptions(old('state', $clinic->state))
        ));
    }

    public function update(Request $request, Clinic $clinic)
    {
        $validated = $this->validateClinic($request);

        $clinic->fill(Arr::except($validated, ['logo']));
        $clinic->is_active = $request->boolean('is_active');

        if ($request->hasFile('logo')) {
            $this->deleteLogo($clinic->logo);
            $clinic->logo = $this->storeLogo($request->file('logo'));
        } elseif ($request->boolean('remove_logo')) {
            $this->deleteLogo($clinic->logo);
            $clinic->logo = null;
        }

        $clinic->save();

        return redirect()
            ->route('admin.clinic.show', $clinic)
            ->with('success', 'Clinic profile updated.');
    }

    public function destroy(Clinic $clinic)
    {
        if ($clinic->members()->exists()) {
            return redirect()
                ->back()
                ->with('error', 'Remove all doctors and employees from ' . $clinic->name . ' before deleting it.');
        }

        $this->deleteLogo($clinic->logo);
        $clinic->delete();

        return redirect()
            ->route('admin.clinic')
            ->with('success', $clinic->name . ' was deleted.');
    }

    private function validateClinic(Request $request): array
    {
        $website = trim((string) $request->input('website', ''));
        if ($website !== '' && ! preg_match('#^https?://#i', $website)) {
            $request->merge(['website' => 'https://' . $website]);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'registration_no' => 'nullable|string|max:100',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:30',
            'website' => 'nullable|url|max:255',
            'address' => 'nullable|string|max:500',
            'country' => 'nullable|integer|exists:country_master,id',
            'state' => 'nullable|integer|exists:states,id',
            'city_id' => ['nullable', 'integer', $this->cityInSelectedStateRule($request)],
            'postal_code' => 'nullable|string|max:20',
            'weekly_timings' => 'nullable|array',
            'max_tokens' => 'nullable|integer|min:1|max:1000',
            'description' => 'nullable|string|max:2000',
            'logo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ], [
            'city_id.exists' => 'The selected city does not belong to the selected state.',
            'logo.max' => 'The logo must not be larger than 2 MB.',
        ], [
            'name' => 'clinic name',
            'registration_no' => 'registration number',
            'city_id' => 'city',
            'max_tokens' => 'max tokens',
        ]);

        // Per day; a day with no session is a holiday. Throws with weekly_timings.<day> errors.
        $validated['weekly_timings'] = ClinicHours::normalize($request->input('weekly_timings'), 'weekly_timings');
        $validated['timings'] = null; // the old daily sessions; weekly hours replace them

        return $validated;
    }

    private function selectedDate(?string $input): Carbon
    {
        if ($input && preg_match('/^\d{4}-\d{2}-\d{2}$/', $input)) {
            $parsed = Carbon::createFromFormat('!Y-m-d', $input);

            // Carbon rolls impossible dates over (2026-02-31 becomes 2026-03-03); treat those as invalid.
            if ($parsed && $parsed->format('Y-m-d') === $input) {
                return $parsed;
            }
        }

        return Carbon::today();
    }

    private function storeLogo(UploadedFile $file): string
    {
        $fileName = time() . '_' . Str::random(8) . '.' . $file->extension();
        $file->move(public_path(Clinic::LOGO_PATH), $fileName);

        return $fileName;
    }

    private function deleteLogo(?string $fileName): void
    {
        if (! $fileName) {
            return;
        }

        $path = public_path(Clinic::LOGO_PATH . '/' . $fileName);
        if (File::exists($path)) {
            File::delete($path);
        }
    }
}
