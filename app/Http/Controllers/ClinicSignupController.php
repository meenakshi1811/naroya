<?php

namespace App\Http\Controllers;

use App\Models\City;
use App\Models\Clinic;
use App\Models\GeneralSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Self sign-up for a doctor who runs a clinic, in two steps: the account (step 1,
 * which logs them in), then the clinic (step 2, with that login). The doctor is
 * approved straight away and becomes the clinic's owner and doctor.
 */
class ClinicSignupController extends Controller
{
    /**
     * POST /api/clinic/signup with first_name, surname, email, country_code, mobile, password.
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

    /**
     * POST /api/clinic/signup/clinic (multipart, with the step-1 login token): clinic_name,
     * address, state_id, city_id, pincode, speciality_id, qualification, clinic_photo
     * (optional image) and terms_accepted (1). Creates the clinic with the doctor in it.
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

        $validator = Validator::make($request->all(), [
            'clinic_name' => 'required|string|max:255',
            'address' => 'required|string|max:500',
            'state_id' => 'required|integer|exists:states,id',
            'city_id' => 'required|integer|exists:cities,id',
            'pincode' => ['required', 'string', 'regex:/^[A-Za-z0-9 -]{3,12}$/'],
            'speciality_id' => 'required|integer|exists:dr_category,id',
            'qualification' => 'required|string|max:255',
            'clinic_photo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'terms_accepted' => 'accepted',
        ], [
            'terms_accepted.accepted' => 'Please accept the terms and conditions.',
            'pincode.regex' => 'Please enter a valid pincode.',
        ], [
            'clinic_name' => 'clinic name',
            'state_id' => 'state',
            'city_id' => 'city',
            'speciality_id' => 'speciality',
            'clinic_photo' => 'clinic photo',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first());
        }

        $stateId = (int) $request->input('state_id');
        $city = City::find((int) $request->input('city_id'));

        if ((int) $city->state_id !== $stateId) {
            return $this->error('The selected city is not in the selected state.');
        }

        $photo = $request->file('clinic_photo')
            ? $this->storePhoto($request->file('clinic_photo'))
            : null;

        $clinic = DB::transaction(function () use ($request, $user, $stateId, $city, $photo) {
            $clinic = new Clinic();
            $clinic->name = trim($request->input('clinic_name'));
            $clinic->address = trim($request->input('address'));
            $clinic->state = $stateId;
            $clinic->city_id = $city->id;
            $clinic->postal_code = trim($request->input('pincode'));
            $clinic->email = $user->email;
            $clinic->phone = $user->phoneNumber;
            $clinic->logo = $photo;
            $clinic->is_active = true;
            $clinic->owner_id = $user->id;
            $clinic->terms_accepted_at = Carbon::now();
            $clinic->save();

            $user->clinic_id = $clinic->id;
            $user->category = (int) $request->input('speciality_id');
            $user->varGraduation = trim($request->input('qualification'));
            $user->state = $stateId;
            $user->city_id = $city->id;
            $user->save();

            return $clinic;
        });

        return response()->json([
            'message' => 'Clinic registered. Choose a subscription plan to continue.',
            'data' => [
                'clinic' => [
                    'id' => $clinic->id,
                    'name' => $clinic->name,
                    'address' => $clinic->address,
                    'state_id' => $stateId,
                    'city_id' => $city->id,
                    'city_name' => $city->name,
                    'pincode' => $clinic->postal_code,
                    'image' => $clinic->logo_url,
                ],
                'speciality_id' => (int) $user->category,
                'qualification' => $user->varGraduation,
                'clinic_id' => $clinic->id,
                'next_step' => 'subscription',
            ],
        ], 200);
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
