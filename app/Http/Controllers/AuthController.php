<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use App\Models\User;
use App\Models\City;
use App\Models\State;
use App\Models\Appointment;
use App\Models\Block;
use Illuminate\Support\Facades\Hash;
use DB;
use Storage;
use Carbon\Carbon;
use App\Models\GeneralSetting;
use App\Models\Patients;
use App\Models\Language;
use App\Http\Controllers\NotificationController;
use App\Models\OrgExperience;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Illuminate\Support\Facades\Mail;
use App\Mail\DoctorRegistrationReceivedMail;
use App\Models\DoctorActivity;
use App\Models\Payment;

class AuthController extends Controller
{
    private function getPhoneNumberFromRequest(Request $request): ?string
    {
        $phoneKeys = ['phoneNumber', 'phone_number', 'phone', 'mobile', 'contact_number'];

        foreach ($request->all() as $key => $value) {
            $normalizedKey = strtolower(str_replace(['_', '-', ' '], '', trim((string) $key)));

            foreach ($phoneKeys as $phoneKey) {
                $normalizedPhoneKey = strtolower(str_replace(['_', '-', ' '], '', $phoneKey));

                if ($normalizedKey === $normalizedPhoneKey) {
                    return is_null($value) ? null : trim((string) $value);
                }
            }
        }

        return null;
    }

    private function requestHasPhoneNumber(Request $request): bool
    {
        $phoneKeys = ['phoneNumber', 'phone_number', 'phone', 'mobile', 'contact_number'];

        foreach (array_keys($request->all()) as $key) {
            $normalizedKey = strtolower(str_replace(['_', '-', ' '], '', trim((string) $key)));

            foreach ($phoneKeys as $phoneKey) {
                $normalizedPhoneKey = strtolower(str_replace(['_', '-', ' '], '', $phoneKey));

                if ($normalizedKey === $normalizedPhoneKey) {
                    return true;
                }
            }
        }

        return false;
    }

    private function validateDoctorCityId(Request $request, ?User $user = null): ?\Illuminate\Http\JsonResponse
    {
        if (! $request->filled('city_id')) {
            return null;
        }

        $request->validate([
            'city_id' => 'required|integer|exists:cities,id',
        ]);

        $city = City::query()->find((int) $request->city_id);
        $stateId = $request->filled('state')
            ? (int) $request->state
            : ($user ? (int) $user->state : null);

        if ($stateId && (int) $city->state_id !== $stateId) {
            return response()->json([
                'message' => 'Please Provide Valid details!',
                'data' => [
                    'error' => 'City does not belong to the selected state.',
                ],
            ], 400);
        }

        return null;
    }

    private function resolveCityIdFromRequest(Request $request): ?int
    {
        if (! $request->filled('city_id')) {
            return null;
        }

        return (int) $request->city_id;
    }

    private function syncDoctorCityAfterStateChange(User $user, Request $request): void
    {
        if ($request->has('city_id') || ! $request->has('state') || ! $user->city_id) {
            return;
        }

        $city = City::query()->find((int) $user->city_id);
        if ($city && (int) $city->state_id !== (int) $request->state) {
            $user->city_id = null;
        }
    }

    private function appendDoctorCityToProfile(User $user): User
    {
        $user->loadMissing('cityRel:id,name,state_id');
        $user->city_name = $user->cityRel?->name;
        $user->makeHidden(['cityRel']);

        return $user;
    }

    public function login(Request $request)
    {
        try {
            $request->validate([
                'email' => 'required|string|email',
                'password' => 'required|string',
                'fcm_token' => 'nullable|string',
                'is_web' => 'nullable|in:0,1',
            ]);
    
            $credentials = request(['email', 'password']);
            $user = User::where('email', $request->email)->first();
    
           if (!$user) {
                return response()->json([
                    'message' => 'User Dose not exist!',
                    'data' => [
                        'error' => 'User Dose not exist!'
                    ]
                ], 400);
            }
    
            if (!Hash::check($request->password, $user->password)) {
                return response()->json([
                    'message' => 'Invalid credentials!',
                    'data' => [
                        'error' => 'Invalid credentials!'
                    ]
                ], 400);
            }
    
            
    
            if (!$user->chrApproval) {
                return response()->json([
                    'message' => 'Your account is currently pending approval. Please contact your administration for further assistance.'
                ], 200);
            }
            $http = new \GuzzleHttp\Client;
            $response = $http->post(config('app.url') . 'oauth/token', [
                'form_params' => [
                    'grant_type' => 'password',
                    'client_id' => config('services.passport.password_client_id'),
                    'client_secret' => config('services.passport.password_client_secret'),
                    'username' => $request->email,
                    'password' => $request->password,
                    'scope' => '',
                ],
            ]);
    
            $tokenData = json_decode((string) $response->getBody(), true);
    
            // Send Push Notification
            // if ($user->fcm_token) {
            //     $this->sendPushNotification($user->fcm_token, 'Login Successful', 'You have successfully logged in.');
            // }

        $isWeb = (string) $request->input('is_web', '0') === '1';

        if (!$isWeb) {
            if (isset($request->fcm_token) && !empty($request->fcm_token)) {
                $notificationController = new NotificationController();

                if ($request->fcm_token === $user->fcm_token) {
                    $notificationController->sendPushNotification(
                        $user->fcm_token,
                        'Login Successful!',
                        'You have successfully logged in.',
                        'doctor',
                        [],
                        'doctor_login'
                    );
                } else {
                    if (!$user->fcm_token) {
                        $notificationController->sendPushNotification(
                            $request->fcm_token,
                            'Login Successful!',
                            'You have successfully logged in.',
                            'doctor',
                            [],
                            'doctor_login'
                        );
                    }

                    // New Device Login notification temporarily disabled
                    // if ($user->fcm_token) {
                    //     $notificationController->sendPushNotification(
                    //         $user->fcm_token,
                    //         'New Device Login',
                    //         'Your account was logged in from a new device. If this was not you, please contact support.',
                    //         'doctor',
                    //         [],
                    //         'doctor_new_device_login'
                    //     );
                    // }

                    $user->fcm_token = $request->fcm_token;
                    $user->save();
                }
            } elseif (!empty($user->fcm_token)) {
                $notificationController = new NotificationController();
                $notificationController->sendPushNotification(
                    $user->fcm_token,
                    'Login Successful!',
                    'You have successfully logged in.',
                    'doctor',
                    [],
                    'doctor_login'
                );
            }
        }

            $user->varProfile = config('app.url') . 'api/docterprofile/' . $user->varProfile;
            return response()->json([
                'message' => 'Login successful!',
                'data' => [
                    'user' => $user,
                    // Doctors and clinic employees share this login; the app routes on role.
                    'role' => $user->role ?? User::ROLE_DOCTOR,
                    'clinic_id' => $user->clinic_id,
                    'token_type' => $tokenData['token_type'],
                    'expires_in' => $tokenData['expires_in'],
                    'access_token' => $tokenData['access_token'],
                    'refresh_token' => $tokenData['refresh_token']
                ]
            ], 200);
    
        } catch (\Exception $e) {
            report($e);
            if (method_exists($e, 'errors')) {
                return response()->json([
                    'message' => 'Please Provide Valid details!',
                    'data' => [
                        'error' => 'Please Provide Valid details!',
                    ]
                ], 400);
            }
    
            return response()->json([
                'message' => 'Please Provide Valid details!',
                'data' => [
                    'error' => 'Please Provide Valid details!',
                ]
            ], 400);
        }
    }
    
    
      public function logout(Request $request)
    {
        try {
            // Get the authenticated user
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'message' => 'User not authenticated!',
                    'data' => ['error' => 'User not authenticated']
                ], 401);
            }

            // Revoke user's current access token
            $accessToken = $request->user()->token();
            if ($accessToken) {
                $accessToken->revoke();
            }

            // Revoke all user tokens from the database (force logout from all devices)
            Token::where('user_id', $user->id)->update(['revoked' => true]);

            // Delete refresh tokens linked to revoked access tokens
            RefreshToken::whereIn('access_token_id', function ($query) use ($user) {
                $query->select('id')->from('oauth_access_tokens')->where('user_id', $user->id);
            })->delete();

            // Optionally, clear FCM token (for push notifications)
            // $user->fcm_token = null;
            // $user->save();

            return response()->json([
                'message' => 'Logout successful!',
                'data' => ['success' => true]
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Something went wrong!',
                'data' => ['error' => $e->getMessage()]
            ], 400);
        }
    }
     



    public function setLocalizationLanguage(Request $request)
    {
        try {
            $request->validate([
                'is_doc' => 'required|in:0,1',
                'language_id' => 'required|integer|exists:language_master,id',
            ]);

            $isDoctor = (string) $request->is_doc === '1';
            $languageId = (int) $request->language_id;
            $token = trim((string) $request->bearerToken());

            if (empty($token)) {
                return response()->json(['message' => 'Authorization bearer token is required.'], 401);
            }

            if ($isDoctor) {
                $tokenParts = explode('.', $token);
                if (count($tokenParts) < 2) {
                    return response()->json(['message' => 'Invalid token provided.'], 401);
                }

                $payload = json_decode(base64_decode(strtr($tokenParts[1], '-_', '+/')), true);
                $tokenId = $payload['jti'] ?? null;
                $userId = isset($payload['sub']) ? (int) $payload['sub'] : null;

                if (empty($tokenId) || empty($userId)) {
                    return response()->json(['message' => 'Invalid token provided.'], 401);
                }

                $accessToken = Token::query()
                    ->where('id', $tokenId)
                    ->where('user_id', $userId)
                    ->where('revoked', false)
                    ->first();

                if (!$accessToken || ($accessToken->expires_at && $accessToken->expires_at->isPast())) {
                    return response()->json(['message' => 'Unauthorized request.'], 401);
                }

                $user = User::find($userId);
                if (!$user) {
                    return response()->json(['message' => 'Doctor not found.'], 404);
                }

                $user->localization_id = $languageId;
                $user->save();

                return response()->json([
                    'message' => 'Localization language updated successfully.',
                    'data' => [
                        'is_doc' => 1,
                        'user_id' => $user->id,
                        'localization_id' => $languageId,
                    ],
                ], 200);
            }

            $decodedData = decrypt($token);
            $patientId = $decodedData['id'] ?? null;

            $patient = Patients::find($patientId);
            if (!$patient || $patient->remember_token !== $token) {
                return response()->json(['message' => 'Unauthorized request.'], 401);
            }

            $patient->localization_id = $languageId;
            $patient->save();

            return response()->json([
                'message' => 'Localization language updated successfully.',
                'data' => [
                    'is_doc' => 0,
                    'user_id' => $patient->id,
                    'localization_id' => $languageId,
                ],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Unable to update localization language.',
                'data' => [
                    'error' => $e->getMessage(),
                ],
            ], 400);
        }
    }

    public function languages()
    {
        $languages = Language::select('id', 'language_name')
            ->where('chrPublish', 'Y')
            ->orderBy('language_name', 'asc')
            ->get();

        return response()->json([
            'message' => 'successful!',
            'data' => [
                'languages' => $languages,
            ],
        ], 200);
    }

    public function getUserData(Request $request){
        $userData = $request->user();
        if($userData->chrApproval == 'Y'){
        $userId = $userData->id;
        $user = User::select(
            'users.id',
            'users.name as first_name',
            'users.surname',
            'users.category',
            'users.country',
            'users.state',
            'users.city_id',
            'users.email',
            'users.phoneNumber',
            'users.gmc_registration_no',
            'users.indemnity_insurance_provider',
            'users.policy_no',
            'users.india_registration_no',
            'users.dha_reg',
            'users.reg_no',
            'users.chrSmartcard',
            'users.varProfile as profile_picture',
            'users.varSpeciality as speciality',
            'users.varExperience as total_experience',
            'users.varPostGraduation as post_graduation',
            'users.varPostGraduationYear as pg_year',
            'users.varGraduation as graduation',
            'users.varGraduationYear as graduation_year',
            'users.varFees as fees',
            'users.varTimeDuration as consultation_time',
            'users.bio_handle',
            'users.language_ids',
            'users.localization_id',
            'users.role',
            'users.clinic_id',
            'users.show_in_listing',
            'language_master.language_name as localization_language_name',
            'cities.name as city_name'
        )
            ->leftJoin('language_master', 'users.localization_id', '=', 'language_master.id')
            ->leftJoin('cities', 'users.city_id', '=', 'cities.id')
            ->where('users.id', $userId)
            ->first();
        $current_work_org = $this->getCurrentWorkOrg($userId, true);
        $current_work_org = json_encode($current_work_org);
        $user->current_work_org = $current_work_org;
        if(!empty($user->profile_picture)){
            $user->profile_picture = config('app.url').'api/docterprofile/'.$user->profile_picture;
        }
        return response()->json([
            'message'=> 'successful!',
            'data'=>[
                'user' => $user
                ]
            ],200);
        }
         return response()->json([
                'message' => 'Your account is currently pending approval. Please contact your administration for further assistance.',
                'status' => 200
            ], 200);
    }


    
    public function getHome(Request $request){
        $userData = $request->user();
        $nexAppointment = [];
        $TodaysAppointment = [];
        if($userData->chrApproval == 'Y'){
        $userId = $userData->id;
        $today = Carbon::today(); // keep it as Carbon
        $current = $today->format('Y-m-d');
        // echo'<pre>';print_r($current);exit();

        $currentDateTime = now();
        $user = User::select('id','name as first_name','surname','category','country','state','email','gmc_registration_no','indemnity_insurance_provider','policy_no','india_registration_no','dha_reg','reg_no','chrSmartcard','varProfile as profile_picture','varSpeciality as speciality','varExperience as total_experience','varPostGraduation as post_graduation','varPostGraduationYear as pg_year','varGraduation as graduation','varGraduationYear as graduation_year','varFees as Fees','varTimeDuration as Consaltation Time')->where('id',$userId)->first();
        $current_work_org = $this->getCurrentWorkOrg($userId);
        $current_work_org = json_encode($current_work_org);
        $user->current_work_org = $current_work_org;
        if(!empty($user->profile_picture)){
            $user->profile_picture = config('app.url').'api/docterprofile/'.$user->profile_picture;
        }
        $RequestData = Appointment::select('appointment.id', 'appointment.patient_id as patient', 'appointment.dr_id as doctor', 'appointment.varAppointment as date', 'appointment.startTime as start time', 'appointment.endTime as end time', 'appointment.varSympton as sympton', 'appointment.varSymptondesc as description', 'appointment.chrIsAccepted as isAccepted', 'appointment.charIsPaid as isPaid','patients.name as first name','patients.lastname as last name','patients.varProfile')->join('patients','appointment.patient_id','patients.id')->where('dr_id',$userId)->where('chrIsAccepted','N')->where('chrIsRejected','N')->withoutClinicBookings()->whereDate('appointment.varAppointment','>=',$today)->orderBy('appointment.varAppointment', 'asc')->orderBy('appointment.startTime', 'asc')->limit(5)->get();
    //    echo'<pre>';print_r($RequestData);exit();
        $requestResponse = [];
        if (isset($RequestData) && count($RequestData) > 0) {
            foreach ($RequestData as $rd) {
                $isToday = $rd->date === $today->format('Y-m-d');
                 if ($isToday && $rd['end time'] >= now()->format('H:i')) {
                     $rd->varProfile = !empty($rd->varProfile) ? config('app.url') . 'api/patientprofile/' . $rd->varProfile : 'null';
                    $requestResponse[] = $rd;
                }else if(!$isToday){
                     $rd->varProfile = !empty($rd->varProfile) ? config('app.url') . 'api/patientprofile/' . $rd->varProfile : 'null';
                    $requestResponse[] = $rd;
                }
            }
        }
        $TodaysAppointment = Appointment::select(
            'appointment.id',
            'appointment.patient_id AS patient',
            'appointment.dr_id AS doctor',
            'appointment.varAppointment AS date',
            'appointment.startTime AS start_time',
            'appointment.endTime AS end_time',
            'appointment.varSympton AS sympton',
            'appointment.varSymptondesc AS description',
            'appointment.chrIsAccepted AS isAccepted',
            'appointment.charIsPaid AS isPaid',
            'patients.name AS first_name',
            'patients.lastname AS last_name',
            'patients.varProfile'
        )
        ->join('patients', 'appointment.patient_id', '=', 'patients.id')
        ->where('appointment.dr_id', $userId)
        ->where('appointment.chrIsAccepted', 'Y')
        ->where('appointment.charIsPaid', 'Y')
        ->where('appointment.chrIsCanceled', 'N')
        ->whereDate('appointment.varAppointment',$today)
        ->whereTime('appointment.endTime', '>=', $currentDateTime->format('H:i'))
        ->orderBy('appointment.varAppointment', 'asc')
        ->orderBy('appointment.startTime', 'asc')
        ->limit(5)
        ->get();

        if (isset($TodaysAppointment) && count($TodaysAppointment) > 0) {
            foreach ($TodaysAppointment as $tdata) {
                $tdata->varProfile = !empty($tdata->varProfile) ? config('app.url') . 'api/patientprofile/' . $tdata->varProfile : 'null';
            }
        }



        $nexAppointment = Appointment::select(
            'appointment.id',
            'appointment.patient_id AS patient',
            'appointment.dr_id AS doctor',
            'appointment.varAppointment AS date',
            'appointment.startTime AS start_time',
            'appointment.endTime AS end_time',
            'appointment.varSympton AS sympton',
            'appointment.varSymptondesc AS description',
            'appointment.chrIsAccepted AS isAccepted',
            'appointment.charIsPaid AS isPaid',
            'patients.name AS first_name',
            'patients.lastname AS last_name',
            'patients.varProfile'
        )
        ->join('patients', 'appointment.patient_id', '=', 'patients.id')
        ->where('appointment.dr_id', $userId)
        ->where('appointment.chrIsAccepted', 'Y')
        ->where('appointment.charIsPaid', 'Y')
        ->where('appointment.chrIsCanceled', 'N')
        ->whereDate('appointment.varAppointment','>',$today)
        ->orderBy('appointment.varAppointment', 'asc')  // First, sort by date
        ->orderBy('appointment.startTime', 'asc')
        ->limit(5)
        ->get();

        if (isset($nexAppointment) && count($nexAppointment) > 0) {
            foreach ($nexAppointment as $ndata) {
                $ndata->varProfile = !empty($ndata->varProfile) ? config('app.url') . 'api/patientprofile/' . $ndata->varProfile : 'null';
            }
        }

        return response()->json([
            'message'=> 'successful!',
            'data'=>[
                'doctor' => $user,
                'requestList'=> $requestResponse,
                'today-appointment' => $TodaysAppointment ? $TodaysAppointment : new \stdClass(),
                'next-appointment' => $nexAppointment ? $nexAppointment : new \stdClass(),
                ]
            ],200);
        }
         return response()->json([
                'message' => 'Your account is currently pending approval. Please contact your administration for further assistance.',
                'status' => 200
            ], 200);
    }



    public function getRequest(Request $request){
        $userData = $request->user();      
        if($userData->chrApproval == 'Y'){
        $userId = $userData->id;
        $today = Carbon::today();
        $currentDateTime = now();
        $user = User::select('id','name as first_name','surname','category','country','state','email','gmc_registration_no','indemnity_insurance_provider','policy_no','india_registration_no','dha_reg','reg_no','chrSmartcard','varProfile as profile_picture','varSpeciality as speciality','varExperience as total_experience','varPostGraduation as post_graduation','varPostGraduationYear as pg_year','varGraduation as graduation','varGraduationYear as graduation_year')->where('id',$userId)->first();
        $current_work_org = $this->getCurrentWorkOrg($userId);
        $current_work_org = json_encode($current_work_org);
        $user->current_work_org = $current_work_org;
        if(!empty($user->profile_picture)){
            $user->profile_picture = config('app.url').'api/docterprofile/'.$user->profile_picture;
        }
        $limit = !empty($request->pageSize) ? $request->pageSize : 5;
        $page = !empty($request->pageNumber) ? $request->pageNumber : 1;
        $RequestData = Appointment::select('appointment.id', 'appointment.patient_id as patient', 'appointment.dr_id as doctor', 'appointment.varAppointment as date', 'appointment.startTime as start time', 'appointment.endTime as end time', 'appointment.varSympton as sympton', 'appointment.varSymptondesc as description', 'appointment.chrIsAccepted as isAccepted', 'appointment.charIsPaid as isPaid','patients.name as first name','patients.lastname as last name','patients.varProfile')->join('patients','appointment.patient_id','patients.id')->where('dr_id',$userId)->where('chrIsAccepted','N')->where('chrIsRejected','N')->withoutClinicBookings()->whereDate('appointment.varAppointment','>=',$today)->orderBy('appointment.varAppointment', 'asc')->orderBy('appointment.startTime', 'asc')->paginate($limit, ['*'], 'page', $page);
        $requestResponse = [];
            if (isset($RequestData) && count($RequestData) > 0) {
                foreach ($RequestData as $rd) {
                    $isToday = $rd->date === $today->format('Y-m-d');
                    if ($isToday && $rd['end time'] >= now()->format('H:i')) {
                     $rd->varProfile = !empty($rd->varProfile) ? config('app.url') . 'api/patientprofile/' . $rd->varProfile : 'null';
                    $requestResponse[] = $rd;
                }else if(!$isToday){
                     $rd->varProfile = !empty($rd->varProfile) ? config('app.url') . 'api/patientprofile/' . $rd->varProfile : 'null';
                    $requestResponse[] = $rd;
                }
                }
                $RequestDataResponse = [
                    'current_page' => $RequestData->currentPage(),
                    'request' => $requestResponse,                                
                    'total' => count($requestResponse),
                ];
            }
            return response()->json([
                'message'=> 'successful!',
                'data'=>[
                    'doctor' => $user,
                    'requestList'=> isset($RequestDataResponse) && !empty($RequestDataResponse) ? $RequestDataResponse : new \stdClass(),              
                    ]
                ],200);
        }
         return response()->json([
                'message' => 'Your account is currently pending approval. Please contact your administration for further assistance.',
                'status' => 200
            ], 200);
    }


    public function getTodayAppointment(Request $request){
        $userData = $request->user();
        $nexAppointment = [];
        $TodaysAppointment = [];
        if($userData->chrApproval == 'Y'){
        $userId = $userData->id;
        $user = User::select('id','name as first_name','surname','category','country','state','email','gmc_registration_no','indemnity_insurance_provider','policy_no','india_registration_no','dha_reg','reg_no','chrSmartcard','varProfile as profile_picture','varSpeciality as speciality','varExperience as total_experience','varPostGraduation as post_graduation','varPostGraduationYear as pg_year','varGraduation as graduation','varGraduationYear as graduation_year')->where('id',$userId)->first();
        $current_work_org = $this->getCurrentWorkOrg($userId);
        $current_work_org = json_encode($current_work_org);
        $user->current_work_org = $current_work_org;
        if(!empty($user->profile_picture)){
            $user->profile_picture = config('app.url').'api/docterprofile/'.$user->profile_picture;
        }
        $limit = !empty($request->pageSize) ? $request->pageSize : 5;
        $page = !empty($request->pageNumber) ? $request->pageNumber : 1;
        $today = Carbon::today();
        $currentDateTime = now();
        $TodaysAppointment = Appointment::select(
            'appointment.id',
            'appointment.patient_id AS patient',
            'appointment.dr_id AS doctor',
            'appointment.varAppointment AS date',
            'appointment.startTime AS start_time',
            'appointment.endTime AS end_time',
            'appointment.varSympton AS sympton',
            'appointment.varSymptondesc AS description',
            'appointment.chrIsAccepted AS isAccepted',
            'appointment.charIsPaid AS isPaid',
            'patients.name AS first_name',
            'patients.lastname AS last_name',
            'patients.varProfile'
        )
        ->join('patients', 'appointment.patient_id', '=', 'patients.id')
        ->where('appointment.dr_id', $userId)
        ->where('appointment.chrIsAccepted', 'Y')
        ->where('appointment.charIsPaid', 'Y')
        ->where('appointment.chrIsCanceled', 'N')
        ->whereDate('appointment.varAppointment',$today)
         ->whereTime('appointment.endTime', '>=', $currentDateTime->format('H:i'))
        ->orderBy('appointment.varAppointment', 'asc')  // First, sort by date
        ->orderBy('appointment.startTime', 'asc')
        ->paginate($limit, ['*'], 'page', $page);

        if (isset($TodaysAppointment) && count($TodaysAppointment) > 0) {
            foreach ($TodaysAppointment as $tdata) {
                $tdata->varProfile = !empty($tdata->varProfile) ? config('app.url') . 'api/patientprofile/' . $tdata->varProfile : 'null';
            }
            $appointmentDataResponse = [
                'current_page' => $TodaysAppointment->currentPage(),
                'appointment' => $TodaysAppointment->items(),                                
                'total' => $TodaysAppointment->total(),
            ];
        }



      

        return response()->json([
            'message'=> 'successful!',
            'data'=>[
                'doctor' => $user,              
                'today-appointment' => isset($appointmentDataResponse) && !empty($appointmentDataResponse) ? $appointmentDataResponse : new \stdClass(),               
                ]
            ],200);
        }
         return response()->json([
                'message' => 'Your account is currently pending approval. Please contact your administration for further assistance.',
                'status' => 200
            ], 200);
    }


    public function getNextAppointment(Request $request){
        $userData = $request->user();    
        if($userData->chrApproval == 'Y'){
        $userId = $userData->id;
        $user = User::select('id','name as first_name','surname','category','country','state','email','gmc_registration_no','indemnity_insurance_provider','policy_no','india_registration_no','dha_reg','reg_no','chrSmartcard','varProfile as profile_picture','varSpeciality as speciality','varExperience as total_experience','varPostGraduation as post_graduation','varPostGraduationYear as pg_year','varGraduation as graduation','varGraduationYear as graduation_year')->where('id',$userId)->first();
        $current_work_org = $this->getCurrentWorkOrg($userId);
        $current_work_org = json_encode($current_work_org);
        $user->current_work_org = $current_work_org;
        if(!empty($user->profile_picture)){
            $user->profile_picture = config('app.url').'api/docterprofile/'.$user->profile_picture;
        }
        $limit = !empty($request->pageSize) ? $request->pageSize : 5;
        $page = !empty($request->pageNumber) ? $request->pageNumber : 1;
        $today = Carbon::today();
        $nexAppointment = Appointment::select(
            'appointment.id',
            'appointment.patient_id AS patient',
            'appointment.dr_id AS doctor',
            'appointment.varAppointment AS date',
            'appointment.startTime AS start_time',
            'appointment.endTime AS end_time',
            'appointment.varSympton AS sympton',
            'appointment.varSymptondesc AS description',
            'appointment.chrIsAccepted AS isAccepted',
            'appointment.charIsPaid AS isPaid',
            'patients.name AS first_name',
            'patients.lastname AS last_name',
            'patients.varProfile'
        )
        ->join('patients', 'appointment.patient_id', '=', 'patients.id')
        ->where('appointment.dr_id', $userId)
        ->where('appointment.chrIsAccepted', 'Y')
        ->where('appointment.charIsPaid', 'Y')
        ->where('appointment.chrIsCanceled', 'N')
        ->whereDate('appointment.varAppointment','>',$today)
        ->orderBy('appointment.varAppointment', 'asc')  // First, sort by date
        ->orderBy('appointment.startTime', 'asc')
        ->paginate($limit, ['*'], 'page', $page);

        if (isset($nexAppointment) && count($nexAppointment) > 0) {
            foreach ($nexAppointment as $tdata) {
                $tdata->varProfile = !empty($tdata->varProfile) ? config('app.url') . 'api/patientprofile/' . $tdata->varProfile : 'null';
            }
            $nextappointmentDataResponse = [
                'current_page' => $nexAppointment->currentPage(),
                'appointment' => $nexAppointment->items(),                                
                'total' => $nexAppointment->total(),
            ];
        }


      

        return response()->json([
            'message'=> 'successful!',
            'data'=>[
                'doctor' => $user,              
                'next-appointment' => isset($nextappointmentDataResponse) && !empty($nextappointmentDataResponse) ? $nextappointmentDataResponse : new \stdClass(),               
                ]
            ],200);
        }
         return response()->json([
                'message' => 'Your account is currently pending approval. Please contact your administration for further assistance.',
                'status' => 200
            ], 200);
    }



    public function register(Request $request)
    {
        try {
            $request->validate([
                'first_name' => 'required|string',
                'email' => 'required|string|email|unique:users|valid_email_domain',
                'password' => 'required|string',
                'language_ids' => 'nullable',
                'bio_handle' => 'nullable|string',
                'phoneNumber' => 'nullable|string|max:30',
                'city_id' => 'nullable|integer|exists:cities,id',
                // 'fcm_token' => 'required|string',
            ]);

            $cityValidationResponse = $this->validateDoctorCityId($request);
            if ($cityValidationResponse) {
                return $cityValidationResponse;
            }

            $languageIds = [];

            if ($request->has('language_ids') && !is_null($request->language_ids) && $request->language_ids !== '') {
                if (is_array($request->language_ids)) {
                    $languageIds = $request->language_ids;
                } else {
                    $rawLanguageIds = trim((string) $request->language_ids);
                    $decodedLanguageIds = json_decode($rawLanguageIds, true);

                    if (json_last_error() === JSON_ERROR_NONE && is_array($decodedLanguageIds)) {
                        $languageIds = $decodedLanguageIds;
                    } else {
                        // Handle values like "[1, 2]" or multiline bracketed input safely.
                        $normalizedLanguageIds = trim($rawLanguageIds, "[] \t\n\r\0\x0B");
                        $languageIds = array_map('trim', explode(',', $normalizedLanguageIds));
                    }
                }

                $languageIds = array_values(array_unique(array_map('intval', array_filter($languageIds, function ($id) {
                    return is_numeric($id) && (int) $id > 0;
                }))));
            

                if (!empty($languageIds)) {
                    $languageCount = Language::whereIn('id', $languageIds)->count();
                    if ($languageCount !== count($languageIds)) {
                        return response()->json([
                            'message' => 'Please Provide Valid details!',
                            'data' => [
                                'error' => 'One or more language_ids are invalid.',
                            ]
                        ], 400);
                    }
                }
            }
            $time_range = GeneralSetting::select('field_value')->where('field_name', 'time_duration')->first();
            $user = new User();
            $user->name = $request->first_name;
            $user->surname = $request->surname;
            $user->bio_handle = $request->bio_handle;
            $user->category = $request->category;
            $user->country = $request->country;
            $user->state = $request->state;
            $user->city_id = $this->resolveCityIdFromRequest($request);
            $user->email = $request->email;
            $user->phoneNumber = $this->getPhoneNumberFromRequest($request);
            $user->password = bcrypt($request->password);
            $user->gmc_registration_no = $request->gmc_registration_no;
            $user->indemnity_insurance_provider = $request->indemnity_insurance_provider;
            $user->policy_no = $request->policy_no;
            $user->india_registration_no = $request->india_registration_no;
            $user->dha_reg = $request->dha_reg;
            $user->reg_no = $request->reg_no;
            $user->chrSmartcard = $request->chrSmartcard;
            $user->varFees = $request->fees;
            $user->varTimeDuration = $time_range->field_value;
            $user->fcm_token = $request->fcm_token; // Save FCM token
            if (!empty($request->file('profile_picture'))) {
                $destinationPath = 'api/docterprofile';
                $myimage = time() . '_' . $request->profile_picture->getClientOriginalName();
                $request->profile_picture->move(public_path($destinationPath), $myimage);
                $user->varProfile =  $myimage;
            }
            $user->varSpeciality = $request->speciality;
            $user->varExperience = $request->total_experience;
            $user->varPostGraduation = $request->post_graduation;
            $user->varPostGraduationYear = $request->pg_year;
            $user->varGraduation = $request->graduation;
            $user->varGraduationYear = $request->graduation_year;
            $user->language_ids = !empty($languageIds) ? $languageIds : null;
            $user->save();
            if (isset($request->current_work_org) && !empty($request->current_work_org)) {
                $this->replaceCurrentWorkOrg($user->id, $request->current_work_org);
            }

                


              


            if (isset($request->current_work_org) && !empty($request->current_work_org)) {
                $current_work_org = $this->getCurrentWorkOrg($user->id, true);
                $current_work_org = json_encode($current_work_org);
                $user->current_work_org = $current_work_org;
            } else {
                $user->current_work_org = null;
            }
            if (!empty($user->varProfile)) {
                $user->varProfile = config('app.url') . 'api/docterprofile/' . $user->varProfile;
            }
             if (!empty($user)) {
                $user->isPaymentFlowRegistered = ($user->isPaymentFlowRegistered == 0)? 'false':'true';
            }

            $this->appendDoctorCityToProfile($user);

            // Send push notification using NotificationController
            if(isset($request->fcm_token) && !empty($request->fcm_token)){
                $notificationController = new NotificationController();
                $notificationController->sendPushNotification(
                    $user->fcm_token,
                    'Welcome to the platform!',
                    'Your registration was successful sent for approval.',
                    'doctor',
                    [],
                    'doctor_register'
                );
            }

            Mail::to($user->email)->send(new DoctorRegistrationReceivedMail($user));

            return response()->json([
                'message' => 'Your request has been sent successfully for approval!',
                'data' => [
                    'user' => $user
                ]
            ], 200);
        } catch (\Exception $e) {

            //   dd($e);
            if ($e instanceof \Illuminate\Validation\ValidationException) {
                // Check for the specific error on the email field
                $errors = $e->errors();
                if (isset($errors['email']) && in_array('The email has already been taken.', $errors['email'])) {
                    return response()->json([
                        'message' => 'This email is already registered!',
                        'data' => [
                            'error' => 'This email is already registered!',
                        ]
                    ], 400);
                }

                // Handle all other validation errors
                return response()->json([
                    'message' => 'Please Provide Valid details!',
                    'data' => [
                        'error' => 'Please Provide Valid details!',
                    ]
                ], 400);
            }


            return response()->json([
                'message' => 'Please Provide Valid details!',
                'data' => [
                    'error' => 'Please Provide Valid details!',
                ]
            ], 400);
        }
    }



    public function update(Request $request){
        $userId = $request->user()->id;
        if(isset($userId) && !empty($userId)){
            $user = User::find($userId);
            if (! $user) {
                return response()->json([
                    'message' => 'Invalid details!',
                    'data' => [
                        'error' => 'Invalid details!',
                    ],
                ], 400);
            }

            $request->validate([
                'city_id' => 'nullable|integer|exists:cities,id',
            ]);

            $cityValidationResponse = $this->validateDoctorCityId($request, $user);
            if ($cityValidationResponse) {
                return $cityValidationResponse;
            }

            $user->name = $request->first_name;
            $user->surname = $request->surname;
            $user->bio_handle = $request->bio_handle;
            $user->category = $request->category;
            $user->country = $request->country;
            $user->state = $request->state;
            if ($request->has('city_id')) {
                $user->city_id = $this->resolveCityIdFromRequest($request);
            }
            $this->syncDoctorCityAfterStateChange($user, $request);
            if ($this->requestHasPhoneNumber($request)) {
                $user->phoneNumber = $this->getPhoneNumberFromRequest($request);
            }
            $user->gmc_registration_no = $request->gmc_registration_no;
            $user->indemnity_insurance_provider = $request->indemnity_insurance_provider;
            $user->policy_no = $request->policy_no;
            $user->india_registration_no = $request->india_registration_no;
            $user->dha_reg = $request->dha_reg;
            $user->reg_no = $request->reg_no;
            $user->chrSmartcard = $request->chrSmartcard;
            $previousFees = $user->varFees;
            $user->varFees = $request->fees;
            $user->varTimeDuration = $request->consultation_time;
            if($request->hasFile('profile_picture') && !empty($request->file('profile_picture'))) {
                $destinationPath = 'api/docterprofile';
                $file_path = public_path() .'api/docterprofile'.$user->varProfile;
                if(Storage::exists($file_path)) {
                   unlink($file_path);
                }
                $myimage = time().'_'.$request->profile_picture->getClientOriginalName();
                $request->profile_picture->move(public_path($destinationPath), $myimage);            
            $user->varProfile =  $myimage;
            }
            $user->varSpeciality = $request->speciality;
            $user->varExperience = $request->total_experience;        
            $user->varPostGraduation = $request->post_graduation;  
            $user->varPostGraduationYear = $request->pg_year;  
            $user->varGraduation = $request->graduation;  
            $user->varGraduationYear = $request->graduation_year;
            $languageIds = [];
            if ($request->has('language_ids') && !is_null($request->language_ids) && $request->language_ids !== '') {
                if (is_array($request->language_ids)) {
                    $languageIds = $request->language_ids;
                } else {
                    $rawLanguageIds = trim((string) $request->language_ids);
                    $decodedLanguageIds = json_decode($rawLanguageIds, true);

                    if (json_last_error() === JSON_ERROR_NONE && is_array($decodedLanguageIds)) {
                        $languageIds = $decodedLanguageIds;
                    } else {
                        // Handle values like "[1, 2]" or multiline bracketed input safely.
                        $normalizedLanguageIds = trim($rawLanguageIds, "[] \t\n\r\0\x0B");
                        $languageIds = array_map('trim', explode(',', $normalizedLanguageIds));
                    }
                }

                $languageIds = array_values(array_unique(array_map('intval', array_filter($languageIds, function ($id) {
                    return is_numeric($id) && (int) $id > 0;
                }))));
            

                if (!empty($languageIds)) {
                    $languageCount = Language::whereIn('id', $languageIds)->count();
                    if ($languageCount !== count($languageIds)) {
                        return response()->json([
                            'message' => 'Please Provide Valid details!',
                            'data' => [
                                'error' => 'One or more language_ids are invalid.',
                            ]
                        ], 400);
                    }
                }
            } 
            $user->language_ids = !empty($languageIds) ? $languageIds : null;

            $user->save();

            if ((string) $previousFees !== (string) $user->varFees) {
                DoctorActivity::create([
                    'doctor_id' => $user->id,
                    'activity_type' => 'consultation_fee_updated',
                    'description' => 'Consultation fee updated from ' . $previousFees . ' to ' . $user->varFees . '.',
                    'meta' => [
                        'old_fee' => $previousFees,
                        'new_fee' => $user->varFees,
                    ],
                ]);
            }

            if(isset($request->current_work_org) && !empty($request->current_work_org)){
                $this->replaceCurrentWorkOrg($userId, $request->current_work_org);
            }

             if(isset($request->current_work_org) && !empty($request->current_work_org)){
            $current_work_org = $this->getCurrentWorkOrg($userId, true);
            $current_work_org = json_encode($current_work_org);
            $user->current_work_org = $current_work_org;
            }else{
                  $user->current_work_org = null;
            }
            if(!empty($user->varProfile)){
                $user->varProfile = config('app.url').'api/docterprofile/'.$user->varProfile;
            }

            $this->appendDoctorCityToProfile($user);

            return response()->json([
                'message' => 'Successfully Updated user!',
                'data' => [
                    'user' => $user
                ]
            ], 200);
        }
         return response()->json([
                'message' => 'Invalid details!',
                 'data' => [
                'error' => 'Invalid details!',
            ]], 400);
    }

    
    public function Availability(Request $request){
        $userId = $request->user()->id;
        if(isset($userId) && !empty($userId)){      
            $user = User::find($userId);       
            $user->chrIsAvailable = $request->isAvilable;   
            $user->save();           
            if(!empty($user->varProfile)){
                $user->varProfile = config('app.url').'api/docterprofile/'.$user->varProfile;
            }
            return response()->json([
                'message' => 'Success!',
                'data' => [
                    'user' => $user
                ]
            ], 200);
        }
         return response()->json([
                'message' => 'Invalid details!',
                 'data' => [
                'error' => 'Invalid details!',
            ]], 400);
    }


    public function patientRequest(Request $request){
        $userId = $request->user()->id;
        if(isset($userId) && !empty($userId)){      
            $user = User::find($userId);
            if(!empty($user->varProfile)){
                $user->varProfile = config('app.url').'api/docterprofile/'.$user->varProfile;
            }
            if(isset($request->requestId) && !empty($request->requestId)){
                $requestData = Appointment::find($request->requestId);
                if(isset($requestData) && !empty($requestData) && $requestData->patient_id == $request->patient) {
                    $patient = Patients::find($request->patient);
                    if(isset($request->isAccept) && $request->isAccept == 'Y'){
                        $requestData->chrIsAccepted = $request->isAccept;

                        if ((int) $requestData->is_freeslot === 1) {
                            $requestData->charIsPaid = 'Y';

                            if ($requestData->amount === null || $requestData->amount === '') {
                                $feeDoctor = User::find($requestData->dr_id);
                                if ($feeDoctor) {
                                    $requestData->amount = $feeDoctor->varFees ?? null;
                                }
                            }

                            $hasSuccessPayment = Payment::where('appointment_id', $requestData->id)
                                ->where('status', 'success')
                                ->exists();

                            if (! $hasSuccessPayment) {
                                Payment::create([
                                    'status'         => 'success',
                                    'transaction_id' => 'free_slot:' . $requestData->id,
                                    'patient_id'     => $requestData->patient_id,
                                    'doctor_id'      => $requestData->dr_id,
                                    'appointment_id' => $requestData->id,
                                    'created_at'     => now(),
                                ]);
                            }
                        }
                        
                        if (! empty($patient->fcm_token)) {
                            $notificationController = new NotificationController();
                            $notificationController->sendAfterResponse(
                                $patient->fcm_token,
                                'Appointment Accepted',
                                'Your appointment request has been accepted by Dr. ' . $user->name,
                                'patient',
                                [
                                    'type' => 'appointment_accepted',
                                    'appointmentId' => (string) $requestData->id,
                                ],
                                'appointment_accepted'
                            );
                        }
                        $message = "Appointment Accepted Successfully";
                        
                    }else{
                        $freeSlotRestored = false;
                        $freeSlotsLeft = null;

                        if ($requestData->chrIsRejected !== 'Y' && (int) $requestData->is_freeslot === 1) {
                            $freeSlotsLeft = $this->restoreGlobalFreeSlot();
                            $freeSlotRestored = true;
                        }

                        $requestData->chrIsAccepted = 'N';
                        $requestData->chrIsRejected = 'Y';
                        
                        if (! empty($patient->fcm_token)) {
                            $notificationController = new NotificationController();
                            $notificationController->sendAfterResponse(
                                $patient->fcm_token,
                                'Appointment Rejected',
                                'Your appointment request has been rejected by Dr. ' . $user->name . '. Reason: ' . $request->reason,
                                'patient',
                                [
                                    'type' => 'appointment_rejected',
                                    'appointmentId' => (string) $requestData->id,
                                ],
                                'appointment_rejected'
                            );
                        }
                        $message = "Appointment Declined Successfully";
                    }
                    $requestData->varReason = $request->reason;
                    $requestData->save();

                    if (isset($freeSlotRestored) && $freeSlotRestored) {
                        $requestData->free_slot_restored = true;
                        $requestData->free_slots_left = $freeSlotsLeft;
                    }
                }
            }
            if(isset($requestData) && !empty($requestData->varReason)){
                $requestData->reason = $requestData->varReason;
                unset($requestData->varReason);
            }
            return response()->json([
                'message' =>  $message,
                'data' => [
                    'user' => $user,
                    'request' => $requestData
                ]
            ], 200);
        }
         return response()->json([
                'message' => 'Invalid details!',
                 'data' => [
                'error' => 'Invalid details!',
            ]], 400);
    }


    public function countries(Request $request){
        $countries = DB::table('country_master')
                        ->where('chrPublish','Y')
                        ->get();
        foreach($countries as $key => $country){
            $countries[$key]->countryImage = config('app.url').'flags/'.strtolower($country->code).'.png';
            
        }
        return response()->json([
            'message' => 'success',
            'data'=>[
            'countries' => $countries]
        ], 200);
    }  


     public function speciality(Request $request){
        $category = DB::table('dr_category')
                        ->get();
        return response()->json([
            'message' => 'success',
            'data'=>[
            'speciality' => $category]
        ], 200);
    } 

    public function stateList(){
        $states = State::orderBy('name','asc')->get();
        return response()->json([
            'message' => 'success',
            'data'=>[
            'states' => $states]
        ], 200);
    }

    public function cityList(Request $request)
    {
        $validated = $request->validate([
            'state_id' => 'required|integer|exists:states,id',
        ]);

        $cities = City::query()
            ->where('state_id', $validated['state_id'])
            ->orderBy('name')
            ->get(['id', 'name', 'state_id']);

        return response()->json([
            'message' => 'success',
            'data' => [
                'cities' => $cities,
            ],
        ], 200);
    }


     public function getPatientData(Request $request)
    {
        $userId = $request->user()->id;
        if (isset($userId) && !empty($userId)) {
            $user = User::find($userId);
            $patient = Patients::where('id', $request->patient)->first();
            // Get the block data for the patient (if any)
             $block = Block::where('patient_id', $request->patient)->where('dr_id',$userId)->first();

            // If no block data exists, set 'blockpatient' to 'n'
            if (isset($patient) && !empty($patient)) {
                $patient->blockpatient = isset($block) && !empty($block) ? $block->chrIsBlock : 'n';
            }
            if (!empty($user->varProfile)) {
                $user->varProfile = config('app.url') . 'api/docterprofile/' . $user->varProfile;
            }
            if (!empty($patient->varProfile)) {
                $patient->varProfile = config('app.url') . 'api/patientprofile/' . $patient->varProfile;
            }
            $bookingHistory = Appointment::select('*')->where('patient_id', $request->patient)
                        ->where('dr_id', $userId)
                        ->where('chrIsAccepted','Y')
                        ->where('charIsPaid','Y')
                       ->orderBy('varAppointment', 'desc')
                        ->orderBy('startTime', 'desc')
                        ->get();
            $bookingHistoryResponse = [];
            $bookingHistoryResponseData = [];
            if (isset($bookingHistory) && count($bookingHistory) > 0) {
                foreach ($bookingHistory as $booking) {
                    $bookingHistoryResponse['startTime'] = $booking->startTime;
                    $bookingHistoryResponse['endTime'] = $booking->endTime;
                    $bookingHistoryResponse['appointmentDate'] = $booking->varAppointment;
                    $bookingHistoryResponse['sympton'] = $booking->varSympton;
                    $bookingHistoryResponse['sympton_description'] = $booking->varSymptondesc;
                    $bookingHistoryResponse['IsPaid'] = $booking->charIsPaid;
                     $bookingHistoryResponse['Presc_Sympton'] = $booking->typeSympton;
                    $bookingHistoryResponse['Prescription'] = $booking->varPrescription;
                    $bookingHistoryResponseData[] = $bookingHistoryResponse;
                }
            }
            // Get next appointment after the current date
            $nextAppointment = Appointment::select('*')
                ->where('patient_id', $request->patient)
                ->where('dr_id', $userId)
                ->whereDate('varAppointment', '>=', now())  // Filter for appointments after the current date
                ->whereTime('endTime', '>', now())
                ->where('chrIsAccepted','Y')
                ->where('charIsPaid','Y')
                ->orderBy('varAppointment', 'asc')     // Order by appointment date, ascending
                ->orderBy('startTime', 'asc')
                ->first();  // Get the next appointment only

            $nextAppointmentResponse = [];
            if ($nextAppointment) {
                $nextAppointmentResponse = [
                    'startTime' => $nextAppointment->startTime,
                    'endTime' => $nextAppointment->endTime,
                    'appointmentDate' => $nextAppointment->varAppointment,
                    'sympton' => $nextAppointment->varSympton,
                    'sympton_description' => $nextAppointment->varSymptondesc,
                    'IsPaid' => $nextAppointment->charIsPaid,
                ];
            }

            return response()->json([
                'message' => 'Success!',
                'data' => [
                    'user' => $user,
                    'patient' => isset($patient) && !empty($patient) ? $patient : new \stdClass(),
                    'bookingHistory' => (isset($bookingHistoryResponseData) && !empty($bookingHistoryResponseData)) ? $bookingHistoryResponseData : [],
                    'nextAppointment' => (isset($nextAppointmentResponse) && !empty($nextAppointmentResponse)) ? $nextAppointmentResponse : new \stdClass(), // Include next appointment data
                ]
            ], 200);
        }
        return response()->json([
            'message' => 'Invalid details!',
            'data' => [
                'error' => 'Invalid details!',
            ]
        ], 400);
    }

    // Patient Appointment History
    public function getPatientHistory(Request $request){
        $userId = $request->user()->id;
        if(isset($userId) && !empty($userId)){      
            $user = User::find($userId);
            $patient = Patients::find($request->patient);
            if(!empty($user->varProfile)){
                $user->varProfile = config('app.url').'api/docterprofile/'.$user->varProfile;
            }
            if(!empty($patient->varProfile)){
                $patient->varProfile = config('app.url').'api/patientprofile/'.$patient->varProfile;
            }   
            $bookingHistory = Appointment::select('*')->where('patient_id', $request->patient)
                                            ->where('dr_id', $userId)
                                            ->where('chrIsAccepted','Y')
                                            ->where('charIsPaid','Y')
                                            ->orderBy('varAppointment', 'desc')
                                            ->orderBy('startTime', 'desc')
                                            ->get();

            $bookingHistoryResponse = [];
            $bookingHistoryResponseData = [];
            if(isset($bookingHistory) && count($bookingHistory) > 0){
                foreach($bookingHistory as $booking){
                    $bookingHistoryResponse['startTime'] = $booking->startTime;
                    $bookingHistoryResponse['endTime'] = $booking->endTime;
                    $bookingHistoryResponse['appointmentDate'] = $booking->varAppointment;
                    $bookingHistoryResponse['sympton'] = $booking->varSympton;
                    $bookingHistoryResponse['sympton_description'] = $booking->varSymptondesc;
                    $bookingHistoryResponse['IsPaid'] = $booking->charIsPaid;
                     $bookingHistoryResponse['Presc_Sympton'] = $booking->typeSympton;
                    $bookingHistoryResponse['Prescription'] = $booking->varPrescription;
                    $bookingHistoryResponseData[] = $bookingHistoryResponse;
                }
            }
           // Get next appointment after the current date      
    
    return response()->json([
        'message' => 'Success!',
        'data' => [
            'user' => $user,
            'patient' => $patient,
            'bookingHistory' => $bookingHistoryResponseData,
        ]
    ], 200);
}
         return response()->json([
                'message' => 'Invalid details!',
                 'data' => [
                'error' => 'Invalid details!',
            ]], 400);
    }


    public function BlockUnblock(Request $request){
        $userId = $request->user()->id;
        if(isset($userId) && !empty($userId)){      
            $user = User::find($userId);
            if(!empty($user->varProfile)){
                $user->varProfile = config('app.url').'api/docterprofile/'.$user->varProfile;
            }
            if(isset($request->patient) && !empty($request->patient)){
                $blockData = Block::where('patient_id',$request->patient)->where('dr_id',$userId)->first();
                if(isset($blockData) && !empty($blockData)) {
                    if(isset($request->block) && !empty($request->block)){
                        $blockData->chrIsBlock = $request->block;
                    }
                    $blockData->varReason = $request->reason;
                    $blockData->save();  
                } else{
                    $blockData = new Block();
                    $blockData->patient_id = $request->patient;
                    $blockData->dr_id = $userId;
                    $blockData->chrIsBlock = $request->block;
                    $blockData->varReason = $request->reason;
                    $blockData->save();
                }
                
            }
            if(isset($blockData)){
                $blockData->reason = $blockData->varReason;
                unset($blockData->varReason);
            }
             if($request->block == 'Y'){
                $message = 'Patient blocked Successfully!';
            }else{
                $message = 'Patient unblock Successfully!';
            }
            return response()->json([
                'message' => $message,
                'data' => [
                    'user' => $user,
                    'blockData' => $blockData
                ]
            ], 200);
        }
         return response()->json([
                'message' => 'Invalid details!',
                 'data' => [
                'error' => 'Invalid details!',
            ]], 400);
    }
    
     //doctor Schedule
    public function getSchedule(Request $request){
        $userData = $request->user();
        try{
            $request->validate([
                'date' => 'required|date_format:Y-m-d',
            ]);
            if($userData->chrApproval == 'Y'){
            $userId = $userData->id;
            $user = User::select('id','name as first_name','surname','category','country','state','email','gmc_registration_no','indemnity_insurance_provider','policy_no','india_registration_no','dha_reg','reg_no','chrSmartcard','varProfile as profile_picture','varSpeciality as speciality','varExperience as total_experience','varPostGraduation as post_graduation','varPostGraduationYear as pg_year','varGraduation as graduation','varGraduationYear as graduation_year','varFees as fees','varTimeDuration as consultation_time')->where('id',$userId)->first();
            $current_work_org = $this->getCurrentWorkOrg($userId, true);
            $current_work_org = json_encode($current_work_org);
            $user->current_work_org = $current_work_org;
            if(!empty($user->profile_picture)){
                $user->profile_picture = config('app.url').'api/docterprofile/'.$user->profile_picture;
            }
            $date = $request->date;
            $scheduleData = Appointment::select(
                'appointment.id',
                'appointment.patient_id AS patient',
                'appointment.dr_id AS doctor',
                'appointment.varAppointment AS date',
                'appointment.startTime AS start_time',
                'appointment.endTime AS end_time',
                'appointment.varSympton AS sympton',
                'appointment.varSymptondesc AS description',
                'appointment.chrIsAccepted AS isAccepted',
                'appointment.charIsPaid AS isPaid',
                'patients.name AS first_name',
                'patients.lastname AS last_name'
            )
            ->join('patients', 'appointment.patient_id', '=', 'patients.id')
            ->where('appointment.dr_id', $userId)
            ->where('appointment.chrIsAccepted', 'Y')
            ->where('appointment.charIsPaid', 'Y')
            ->where('appointment.charIsPaid', 'Y')
            ->where('appointment.chrIsCanceled', 'N')
            ->whereDate('appointment.varAppointment','=',$date)
            ->orderBy('appointment.varAppointment', 'asc')  // First, sort by date
            ->orderBy('appointment.startTime', 'asc')
            ->get();
            return response()->json([
                'message'=> 'successful!',
                'data'=>[
                    'user' => $user,
                    'schedule'=> (isset($scheduleData) && !empty($scheduleData)) ? $scheduleData : new \stdClass()
                    ]
                ],200);
            }
             return response()->json([
                    'message' => 'Your account is currently pending approval. Please contact your administration for further assistance.',
                    'status' => 200
                ], 200);
        }catch(\Exception $e){
            return response()->json([
                'message' => 'Please Provide Valid details!',
                'data' => [
                    'error' => 'Please Provide Valid details!'
                ]
            ], 400);
        }
        
    }

    private function getCurrentWorkOrg(int $userId, bool $withCurrentWorkFlag = false)
    {
        $user = User::with(['experiences' => function ($query) use ($withCurrentWorkFlag) {
            $query->select(
                'user_id',
                'title as org_name',
                'startYear as start_year',
                'endYear as end_year',
                'varDescription as description'
            );

            if ($withCurrentWorkFlag) {
                $query->addSelect('isCurrentworkOrg');
            }
        }])->select('id')->find($userId);

        return $user?->experiences ?? collect();
    }

    private function replaceCurrentWorkOrg(int $userId, $currentWorkOrg): void
    {
        OrgExperience::where('user_id', $userId)->delete();

        $entries = is_array($currentWorkOrg) ? $currentWorkOrg : json_decode($currentWorkOrg, true);
        if (!is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            OrgExperience::create([
                'user_id' => $userId,
                'title' => $entry['org_name'] ?? null,
                'startYear' => $entry['start_year'] ?? null,
                'endYear' => $entry['end_year'] ?? null,
                'varDescription' => $entry['description'] ?? null,
                'isCurrentworkOrg' => $entry['isCurrentworkOrg'] ?? 'N',
            ]);
        }
    }

    private function restoreGlobalFreeSlot(): int
    {
        return DB::transaction(function () {
            $slotsSetting = GeneralSetting::where('field_name', 'app_user_free_slots')->lockForUpdate()->first();

            if (! $slotsSetting) {
                GeneralSetting::updateOrCreate(
                    ['field_name' => 'app_user_free_slots'],
                    ['field_value' => '1']
                );

                return 1;
            }

            $remaining = max(0, (int) $slotsSetting->field_value);
            $updated = $remaining + 1;
            $slotsSetting->field_value = (string) $updated;
            $slotsSetting->save();

            return $updated;
        });
    }


}
