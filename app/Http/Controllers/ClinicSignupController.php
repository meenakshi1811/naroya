<?php

namespace App\Http\Controllers;

use App\Models\City;
use App\Models\Clinic;
use App\Models\Country;
use App\Models\GeneralSetting;
use App\Models\Language;
use App\Models\User;
use App\Support\ClinicHours;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Self sign-up for a doctor who runs a clinic, in two steps: the account (step 1,
 * which logs them in), then the clinic (step 2, with that login). The doctor is
 * approved straight away and becomes the clinic's owner and doctor.
 */
class ClinicSignupController extends Controller
{
    /**
     * POST /api/clinic/signup with first_name, surname, email, country_code, mobile, password
     * and language_ids (the languages the doctor speaks, ids from GET /api/languages, e.g. [1, 2]).
     * Returns the same token fields as /api/login.
     */
    public function account(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string|max:255',
            'surname' => 'nullable|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email|valid_email_domain',
            'country_code' => ['required', 'string', 'regex:/^\+?\d{1,4}$/'],
            'mobile' => ['required', 'string', 'regex:/^\d{6,15}$/'],
            'password' => 'required|string|min:6|max:100',
        ], [
            'email.unique' => 'This email is already registered. Please log in instead.',
            'country_code.regex' => 'country_code must look like +91.',
            'mobile.regex' => 'mobile must be 6 to 15 digits.',
        ], [
            'first_name' => 'first name',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first());
        }

        try {
            $languageIds = $this->languageIds($request);
        } catch (ValidationException $e) {
            return $this->error(collect($e->errors())->flatten()->first());
        }

        $user = new User();
        $user->name = trim($request->input('first_name'));
        $user->email = trim($request->input('email'));
        $user->password = Hash::make($request->input('password'));
        // Stored with the country code, e.g. +919876543210.
        $user->phoneNumber = '+' . ltrim($request->input('country_code'), '+') . $request->input('mobile');
        $user->role = User::ROLE_DOCTOR;
        $user->chrApproval = 'Y'; // clinic owners are approved on sign-up
        $user->varTimeDuration = GeneralSetting::where('field_name', 'time_duration')->value('field_value');

        // Only set optional fields that were sent, so column defaults apply otherwise.
        if ($request->filled('surname')) {
            $user->surname = trim($request->input('surname'));
        }

        if ($languageIds) {
            $user->language_ids = $languageIds; // same field patients see and filter doctors by
        }

        $user->save();

        $token = $this->issueToken($user->email, $request->input('password'));

        if ($token === null) {
            return response()->json([
                'message' => 'Your account was created. Please log in to continue.',
                'data' => [
                    'user_id' => $user->id,
                    'next_step' => 'login',
                ],
            ], 200);
        }

        return response()->json([
            'message' => 'Account created. Now add your clinic details.',
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'first_name' => $user->name,
                    'surname' => $user->surname,
                    'email' => $user->email,
                    'country_code' => '+' . ltrim($request->input('country_code'), '+'),
                    'mobile' => $request->input('mobile'),
                    'language_ids' => $user->language_ids ?? [],
                    'languages' => $this->languagesOf($user),
                ],
                'role' => User::ROLE_DOCTOR,
                'clinic_id' => null,
                'next_step' => 'clinic_details',
                'token_type' => $token['token_type'] ?? 'Bearer',
                'expires_in' => $token['expires_in'] ?? null,
                'access_token' => $token['access_token'],
                'refresh_token' => $token['refresh_token'] ?? null,
            ],
        ], 200);
    }

    /** GET /api/clinic/profile: the logged-in user's sign-up step-1 fields, to show or edit. */
    public function profile(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'success',
            'data' => $this->profileData($request->user()),
        ], 200);
    }

    /**
     * POST /api/clinic/profile/update: changes any step-1 field; only the fields sent change.
     * first_name, surname, email, country_code + mobile (together), language_ids (replaces the list), and
     * password with current_password.
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'first_name' => 'sometimes|required|string|max:255',
            'surname' => 'nullable|string|max:255',
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id), 'valid_email_domain'],
            'country_code' => ['required_with:mobile', 'string', 'regex:/^\+?\d{1,4}$/'],
            'mobile' => ['required_with:country_code', 'string', 'regex:/^\d{6,15}$/'],
            'password' => 'nullable|string|min:6|max:100',
            'current_password' => 'required_with:password|nullable|string',
        ], [
            'email.unique' => 'This email is already registered with another account.',
            'country_code.regex' => 'country_code must look like +91.',
            'mobile.regex' => 'mobile must be 6 to 15 digits.',
            'current_password.required_with' => 'Enter your current password to set a new one.',
        ], [
            'first_name' => 'first name',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first());
        }

        if ($request->filled('password') && ! Hash::check((string) $request->input('current_password'), $user->password)) {
            return $this->error('Your current password is not correct.');
        }

        try {
            $languageIds = $this->languageIds($request);
        } catch (ValidationException $e) {
            return $this->error(collect($e->errors())->flatten()->first());
        }

        $oldEmail = $user->email;
        $oldPhone = $user->phoneNumber;

        if ($request->filled('first_name')) {
            $user->name = trim($request->input('first_name'));
        }
        if ($request->has('surname')) {
            $user->surname = $request->filled('surname') ? trim($request->input('surname')) : null;
        }
        if ($request->filled('email')) {
            $user->email = trim($request->input('email'));
        }
        if ($request->filled('mobile')) {
            $user->phoneNumber = '+' . ltrim($request->input('country_code'), '+') . $request->input('mobile');
        }
        if ($languageIds !== null) {
            $user->language_ids = $languageIds ?: null; // the whole list is replaced; [] clears it
        }
        if ($request->filled('password')) {
            $user->password = Hash::make($request->input('password'));
        }

        DB::transaction(function () use ($user, $oldEmail, $oldPhone) {
            $user->save();

            // The owner's clinic took its email and phone from the owner at sign-up; keep them in step.
            $clinic = $user->clinic_id ? Clinic::where('id', $user->clinic_id)->where('owner_id', $user->id)->first() : null;
            if ($clinic) {
                if ($clinic->email === $oldEmail) {
                    $clinic->email = $user->email;
                }
                if ($clinic->phone === $oldPhone) {
                    $clinic->phone = $user->phoneNumber;
                }
                $clinic->save();
            }
        });

        return response()->json([
            'message' => 'Profile updated.',
            'data' => $this->profileData($user->fresh()),
        ], 200);
    }

    /**
     * POST /api/clinic/signup/clinic (multipart, with the step-1 login token): clinic_name,
     * address, state_id, city_id, pincode, speciality_id, qualification, clinic_photo
     * (optional image), terms_accepted (1), and optionally status (1 active / 0 inactive,
     * default 1), max_tokens (tokens per doctor per day, blank = no limit) and timings
     * (hours per day, see ClinicHours). Creates the clinic with the doctor in it.
     */
    public function clinic(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isEmployee()) {
            return $this->error('Only a doctor can register a clinic.', 403);
        }

        if ($user->clinic_id) {
            return $this->error('Your account is already linked to a clinic.');
        }

        $input = $this->validateClinic($request, false);
        if ($input instanceof JsonResponse) {
            return $input;
        }

        $photo = $request->file('clinic_photo')
            ? $this->storePhoto($request->file('clinic_photo'))
            : null;

        $clinic = DB::transaction(function () use ($request, $user, $input, $photo) {
            $clinic = new Clinic();
            $clinic->email = $user->email;
            $clinic->phone = $user->phoneNumber;
            $clinic->logo = $photo;
            $clinic->is_active = true;
            $clinic->owner_id = $user->id;
            $clinic->terms_accepted_at = Carbon::now();
            $this->fillClinic($clinic, $user, $request, $input);

            $user->clinic_id = $clinic->id;
            $user->save();

            return $clinic;
        });

        return response()->json([
            'message' => 'Clinic registered. Choose a subscription plan to continue.',
            'data' => $this->clinicData($clinic, $user) + ['next_step' => 'subscription'],
        ], 200);
    }

    /** GET /api/clinic/details: the logged-in doctor's clinic with its sign-up fields, to show or edit. */
    public function details(Request $request): JsonResponse
    {
        $user = $request->user();
        $clinic = $user->clinic_id ? Clinic::find($user->clinic_id) : null;

        if (! $clinic) {
            return $this->error('Your account is not linked to a clinic.', 404);
        }

        return response()->json([
            'message' => 'success',
            'data' => $this->clinicData($clinic, $user),
        ], 200);
    }

    /**
     * POST /api/clinic/update (multipart): the clinic owner changes any step-2 field; only the
     * fields sent change. timings replaces the whole week (days left out become holidays).
     */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        $clinic = $user->clinic_id ? Clinic::find($user->clinic_id) : null;

        if (! $clinic) {
            return $this->error('Your account is not linked to a clinic.', 404);
        }

        if ((int) $clinic->owner_id !== (int) $user->id) {
            return $this->error('Only the clinic owner can change the clinic details.', 403);
        }

        $input = $this->validateClinic($request, true, $clinic);
        if ($input instanceof JsonResponse) {
            return $input;
        }

        $oldPhoto = $clinic->logo;
        if ($request->file('clinic_photo')) {
            $clinic->logo = $this->storePhoto($request->file('clinic_photo'));
        }

        DB::transaction(fn () => $this->fillClinic($clinic, $user, $request, $input));

        if ($clinic->logo !== $oldPhoto && $oldPhoto) {
            File::delete(public_path(Clinic::LOGO_PATH . '/' . $oldPhoto));
        }

        return response()->json([
            'message' => 'Clinic details updated.',
            'data' => $this->clinicData($clinic->fresh(), $user->fresh()),
        ], 200);
    }

    /**
     * Validates the step-2 fields (all optional when $partial) and checks the city is in the
     * state. Returns the parsed city (City or null) and timings (weekly hours or null).
     */
    private function validateClinic(Request $request, bool $partial, ?Clinic $clinic = null): array|JsonResponse
    {
        $required = $partial ? 'sometimes|required' : 'required';

        $validator = Validator::make($request->all(), [
            'clinic_name' => "$required|string|max:255",
            'address' => "$required|string|max:500",
            // On update, state and city change together.
            'state_id' => ($partial ? 'required_with:city_id' : 'required') . '|integer|exists:states,id',
            'city_id' => ($partial ? 'required_with:state_id' : 'required') . '|integer|exists:cities,id',
            'pincode' => [...explode('|', $required), 'string', 'regex:/^[A-Za-z0-9 -]{3,12}$/'],
            'speciality_id' => "$required|integer|exists:dr_category,id",
            'qualification' => "$required|string|max:255",
            'clinic_photo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'terms_accepted' => $partial ? 'nullable' : 'accepted',
            'status' => 'nullable|in:0,1',
            'max_tokens' => 'nullable|integer|min:1|max:1000',
            'timings' => 'nullable',
        ], [
            'terms_accepted.accepted' => 'Please accept the terms and conditions.',
            'pincode.regex' => 'Please enter a valid pincode.',
            'status.in' => 'status must be 1 (active) or 0 (inactive).',
        ], [
            'clinic_name' => 'clinic name',
            'state_id' => 'state',
            'city_id' => 'city',
            'speciality_id' => 'speciality',
            'clinic_photo' => 'clinic photo',
            'max_tokens' => 'tokens per day',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first());
        }

        $city = $request->filled('city_id') ? City::find((int) $request->input('city_id')) : null;
        if ($city && (int) $city->state_id !== (int) $request->input('state_id')) {
            return $this->error('The selected city is not in the selected state.');
        }

        try {
            $timings = $request->has('timings') ? ClinicHours::normalize($request->input('timings')) : null;
        } catch (ValidationException $e) {
            return $this->error(collect($e->errors())->flatten()->first());
        }

        return ['city' => $city, 'timings' => $timings];
    }

    /** Applies the sent step-2 fields to the clinic and its doctor, and saves both. */
    private function fillClinic(Clinic $clinic, User $user, Request $request, array $input): void
    {
        if ($request->filled('clinic_name')) {
            $clinic->name = trim($request->input('clinic_name'));
        }
        if ($request->filled('address')) {
            $clinic->address = trim($request->input('address'));
        }
        if ($input['city']) {
            $clinic->state = (int) $input['city']->state_id;
            $clinic->city_id = $input['city']->id;
            $user->state = $clinic->state;
            $user->city_id = $clinic->city_id;
        }
        if ($request->filled('pincode')) {
            $clinic->postal_code = trim($request->input('pincode'));
        }
        if ($request->filled('status')) {
            $clinic->is_active = (string) $request->input('status') === '1';
        }
        if ($request->has('max_tokens')) {
            $clinic->max_tokens = $request->filled('max_tokens') ? (int) $request->input('max_tokens') : null;
        }
        if ($request->has('timings')) {
            $clinic->weekly_timings = $input['timings'];
            $clinic->timings = null; // the old daily sessions; weekly hours replace them
        }
        $clinic->save();

        if ($request->filled('speciality_id')) {
            $user->category = (int) $request->input('speciality_id');
        }
        if ($request->filled('qualification')) {
            $user->varGraduation = trim($request->input('qualification'));
        }
        $user->save();
    }

    /** The step-1 fields as the profile APIs return them. */
    private function profileData(User $user): array
    {
        [$countryCode, $mobile] = $this->splitPhone($user->phoneNumber);

        return [
            'id' => $user->id,
            'first_name' => $user->name,
            'surname' => $user->surname,
            'email' => $user->email,
            'country_code' => $countryCode,
            'mobile' => $mobile,
            'phone' => $user->phoneNumber,
            'language_ids' => $user->language_ids ?? [],
            'languages' => $this->languagesOf($user),
            'role' => $user->role,
            'clinic_id' => $user->clinic_id ? (int) $user->clinic_id : null,
        ];
    }

    /**
     * language_ids from the request as unique ints: an array ([1, 2] or language_ids[]=1),
     * a JSON string ("[1,2]") or a comma list ("1,2"). Null when not sent, [] when sent empty.
     * Each id must be a published language from GET /api/languages.
     */
    private function languageIds(Request $request): ?array
    {
        if (! $request->has('language_ids')) {
            return null;
        }

        $raw = $request->input('language_ids');
        if (! is_array($raw)) {
            $raw = trim((string) $raw);
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : ($raw === '' ? [] : explode(',', trim($raw, '[] ')));
        }

        $ids = [];
        foreach ($raw as $id) {
            $id = is_string($id) ? trim($id) : $id;
            if ($id === '' || $id === null) {
                continue;
            }
            if (! is_numeric($id) || (int) $id != $id || (int) $id < 1) {
                throw ValidationException::withMessages(['language_ids' => 'language_ids must be a list of language ids, e.g. [1, 2].']);
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));

        if ($ids) {
            $found = Language::whereIn('id', $ids)->where('chrPublish', 'Y')->count();
            if ($found !== count($ids)) {
                throw ValidationException::withMessages(['language_ids' => 'Please choose languages from the list.']);
            }
        }

        return $ids;
    }

    /** The user's languages as [{id, language_name}], in the order they were chosen. */
    private function languagesOf(User $user): array
    {
        $ids = array_map('intval', (array) ($user->language_ids ?? []));
        if (! $ids) {
            return [];
        }

        $names = Language::withTrashed()->whereIn('id', $ids)->pluck('language_name', 'id');

        return collect($ids)
            ->filter(fn ($id) => isset($names[$id]))
            ->map(fn ($id) => ['id' => $id, 'language_name' => $names[$id]])
            ->values()
            ->all();
    }

    /** "+919876543210" as ["+91", "9876543210"], using the country phone codes; [null, digits] if none match. */
    private function splitPhone(?string $phone): array
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if ($digits === '') {
            return [null, null];
        }

        if (str_starts_with(trim((string) $phone), '+')) {
            $codes = Country::query()->pluck('phonecode')
                ->map(fn ($code) => preg_replace('/\D/', '', (string) $code))
                ->filter()
                ->unique()
                ->sortByDesc(fn ($code) => strlen($code));

            foreach ($codes as $code) {
                if (str_starts_with($digits, $code) && strlen($digits) - strlen($code) >= 6) {
                    return ['+' . $code, substr($digits, strlen($code))];
                }
            }
        }

        return [null, $digits];
    }

    /** The clinic as the sign-up, details and update APIs return it. */
    private function clinicData(Clinic $clinic, User $user): array
    {
        $clinic->loadMissing(['cityRel:id,name', 'stateRel:id,name']);
        $isOwner = (int) $clinic->owner_id === (int) $user->id;

        return [
            'clinic' => [
                'id' => $clinic->id,
                'name' => $clinic->name,
                'address' => $clinic->address,
                'state_id' => $clinic->state ? (int) $clinic->state : null,
                'state_name' => $clinic->stateRel?->name,
                'city_id' => $clinic->city_id ? (int) $clinic->city_id : null,
                'city_name' => $clinic->cityRel?->name,
                'pincode' => $clinic->postal_code,
                'image' => $clinic->logo_url,
                'status' => $clinic->is_active ? 1 : 0,
                'max_tokens' => $clinic->max_tokens,
                'is_open_today' => ! $clinic->isClosedOn(Carbon::today()),
                'timings' => $clinic->weeklyTimingsForApi(),
            ],
            'speciality_id' => $user->category ? (int) $user->category : null,
            'qualification' => $user->varGraduation,
            'clinic_id' => $clinic->id,
            'can_edit' => $isOwner,
        ];
    }

    /** A Passport password-grant token, exactly as /api/login issues it. Null if that fails. */
    private function issueToken(string $email, string $password): ?array
    {
        try {
            $response = Http::asForm()->timeout(20)->post(rtrim((string) config('app.url'), '/') . '/oauth/token', [
                'grant_type' => 'password',
                'client_id' => env('PASSWORD_CLIENT_ID'),
                'client_secret' => env('PASSWORD_CLIENT_SECRET'),
                'username' => $email,
                'password' => $password,
                'scope' => '',
            ]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return $response->successful() && $response->json('access_token') ? $response->json() : null;
    }

    private function storePhoto($file): string
    {
        $fileName = time() . '_' . Str::random(8) . '.' . $file->extension();
        $file->move(public_path(Clinic::LOGO_PATH), $fileName);

        return $fileName;
    }

    private function error(string $message, int $status = 400): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'data' => [
                'error' => $message,
            ],
        ], $status);
    }
}
