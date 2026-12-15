<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/


use App\Http\Controllers\PaymentController;

Route::get('/sentry-test', function () {
    throw new Exception("Sentry test error!");
});

Route::get('payment', [PaymentController::class, 'showPaymentForm']);
Route::post('payment', [PaymentController::class, 'storePayment'])->name('payment.store');
Route::get('payment/success', [PaymentController::class, 'success'])->name('payment.success');
Route::get('payment/failure', [PaymentController::class, 'failure'])->name('payment.failure');

Route::get('/', [App\Http\Controllers\AdminAuthController::class, 'showLoginForm']);

// Public clinic token page (no login): the patient's link with their token, or the clinic's QR code.
Route::get('/clinic/{clinic}', [App\Http\Controllers\PublicClinicController::class, 'clinic'])
    ->whereNumber('clinic')->name('public.clinic');
Route::get('/clinic/{clinic}/doctor/{doctor}', [App\Http\Controllers\PublicClinicController::class, 'show'])
    ->whereNumber(['clinic', 'doctor'])->name('public.clinic.doctor');
Route::get('/clinic/{clinic}/doctor/{doctor}/token/{token}', [App\Http\Controllers\PublicClinicController::class, 'token'])
    ->whereNumber(['clinic', 'doctor', 'token'])->name('public.clinic.token');
Route::get('/clinic/{clinic}/doctor/{doctor}/board', [App\Http\Controllers\PublicClinicController::class, 'boardJson'])
    ->whereNumber(['clinic', 'doctor'])->middleware('throttle:300,1')->name('public.clinic.board');

Route::get('/privacy-policy', function () {
    return view('privacy-policy');
});
Route::get('api/terms-and-conditions', function () {
    return view('terms-condition');
});
Route::get('/terms-and-conditions-patient', function () {
    return view('terms-condition-patients');
});
Route::get('/terms-and-conditions-doctor', function () {
    return view('terms-condition-doctors');
});
Route::get('/about-us', function () {
    return view('about-us');
});
Route::get('/contact-us', function () {
    return view('contact-us');
});
Route::get('/refund-policy', function () {
    return view('refund-policy');
});
Route::get('/disclaimer', function () {
    return view('disclaimer');
});

// Affiliate referral (public)
Route::get('/refer/{code}', [App\Http\Controllers\ReferralController::class, 'show'])->name('referral.show');
Route::post('/refer/{code}', [App\Http\Controllers\ReferralController::class, 'register'])->name('referral.register');
Route::post('/refer/{code}/check-email', [App\Http\Controllers\ReferralController::class, 'checkEmail'])->name('referral.check-email');
Route::get('admin/login', [App\Http\Controllers\AdminAuthController::class, 'showLoginForm'])->name('admin.login');
Route::post('admin/login', [App\Http\Controllers\AdminAuthController::class, 'login']);
Route::get('admin/logout', [App\Http\Controllers\AdminAuthController::class, 'logout'])->name('admin.logout');

Route::middleware(['auth:web'])->group(function () {
    Route::get('/admin', function () {
        return view('admin.dashboard'); // Create this view
    });
    Route::get('/admin/doctor',[App\Http\Controllers\Admin\DoctorController::class, 'index'])->name('admin.doctor');
    Route::get('/admin/doctor/{id}/activities',[App\Http\Controllers\Admin\DoctorController::class, 'activities'])->name('admin.doctor.activities');
    Route::get('/admin/pending-doctor',[App\Http\Controllers\Admin\DoctorController::class, 'PendingList'])->name('admin.doctor.pending');
    Route::post('/admin/doctor',[App\Http\Controllers\Admin\DoctorController::class, 'updateData'])->name('admin.approval');
    Route::delete('/admin/doctor/delete/{id}', [App\Http\Controllers\Admin\DoctorController::class, 'destroy'])->name('admin.doctor.delete');
    Route::post('/admin/doctor/{id}/reset-password', [App\Http\Controllers\Admin\UserPasswordController::class, 'resetDoctor'])->name('admin.doctor.reset-password');
    Route::get('/admin/patient',[App\Http\Controllers\PatientController::class, 'listData'])->name('admin.patient');
    Route::post('/admin/patient/{id}/reset-password', [App\Http\Controllers\Admin\UserPasswordController::class, 'resetPatient'])->name('admin.patient.reset-password');
    Route::post('/admin/update-payment', [App\Http\Controllers\Admin\DoctorController::class, 'updatePayment'])->name('admin.updatePayment');
    Route::delete('/admin/delete-doctor/{id}', [App\Http\Controllers\Admin\DoctorController::class, 'destroy'])->name('admin.delete-doctor');
Route::delete('/admin/delete-patient/{id}', [App\Http\Controllers\PatientController::class, 'deletePatient'])
    ->name('admin.patient.delete');

    
    //Country
    Route::get('/admin/country',[App\Http\Controllers\Admin\CountryController::class, 'listData'])->name('admin.country');
    Route::get('/admin/country/add', [App\Http\Controllers\Admin\CountryController::class, 'create'])->name('admin.country.add');
    Route::post('/admin/country', [App\Http\Controllers\Admin\CountryController::class, 'store'])->name('admin.country.store');
    Route::get('/admin/country/{id}/edit', [App\Http\Controllers\Admin\CountryController::class,  'edit'])->name('admin.country.edit');
    Route::put('/admin/country/{id}', [App\Http\Controllers\Admin\CountryController::class,  'update'])->name('admin.country.update');
    Route::delete('/admin/country/{id}', [App\Http\Controllers\Admin\CountryController::class,  'Delete'])->name('admin.country.delete');


    //Languages
    Route::get('/admin/language',[App\Http\Controllers\Admin\LanguageController::class, 'listData'])->name('admin.language');
    Route::get('/admin/language/add', [App\Http\Controllers\Admin\LanguageController::class, 'create'])->name('admin.language.add');
    Route::post('/admin/language', [App\Http\Controllers\Admin\LanguageController::class, 'store'])->name('admin.language.store');
    Route::get('/admin/language/{id}/edit', [App\Http\Controllers\Admin\LanguageController::class,  'edit'])->name('admin.language.edit');
    Route::put('/admin/language/{id}', [App\Http\Controllers\Admin\LanguageController::class,  'update'])->name('admin.language.update');
    Route::delete('/admin/language/{id}', [App\Http\Controllers\Admin\LanguageController::class,  'Delete'])->name('admin.language.delete');

    //Speciality Admin
    Route::get('/admin/speciality',[App\Http\Controllers\Admin\SpecialityController::class, 'listData'])->name('admin.speciality');
    Route::get('/admin/speciality/add', [App\Http\Controllers\Admin\SpecialityController::class, 'create'])->name('admin.speciality.add');
    Route::post('/admin/speciality', [App\Http\Controllers\Admin\SpecialityController::class, 'store'])->name('admin.speciality.store');
    Route::get('/admin/speciality/{id}/edit', [App\Http\Controllers\Admin\SpecialityController::class,  'edit'])->name('speciality.edit');
    Route::put('/admin/speciality/{id}', [App\Http\Controllers\Admin\SpecialityController::class,  'update'])->name('speciality.update');
    Route::delete('/admin/speciality/{id}', [App\Http\Controllers\Admin\SpecialityController::class,  'Delete'])->name('admin.speciality.delete');

    //appointment Admin
    Route::get('/admin/appointment',[App\Http\Controllers\Admin\AppointmentController::class, 'index'])->name('admin.appointment');
    Route::get('/admin/appointments/filter', [App\Http\Controllers\Admin\AppointmentController::class, 'filter'])->name('appointments.filter');
    Route::get('/admin/request-appointment',[App\Http\Controllers\Admin\AppointmentController::class, 'requestIndex'])->name('admin.appointment.requests');
    Route::get('/admin/appointment-requests/filter', [App\Http\Controllers\Admin\AppointmentController::class, 'requestFilter'])->name('appointments.requests.filter');
    Route::get('/admin/specialities/list', [App\Http\Controllers\Admin\AppointmentController::class, 'getSpecialities'])->name('specialities.list');
    //Setting
    Route::get('/admin/settings',[App\Http\Controllers\Admin\SettingController::class, 'index'])->name('admin.settings');
    Route::post('/admin/settings/update',[App\Http\Controllers\Admin\SettingController::class, 'update'])->name('admin.settings.update');
    Route::post('/admin/settings/offer/update',[App\Http\Controllers\Admin\SettingController::class, 'updateAppUserOffer'])->name('admin.settings.offer.update');

    // Admin profile
    Route::get('/admin/profile', [App\Http\Controllers\Admin\ProfileController::class, 'index'])->name('admin.profile');
    Route::put('/admin/profile', [App\Http\Controllers\Admin\ProfileController::class, 'update'])->name('admin.profile.update');
    
    
    //PaymentLogs
    Route::get('/admin/payment-log',[App\Http\Controllers\Admin\PaymentLogController::class, 'showPaymentLogs'])->name('admin.payment-log');
    Route::get('/admin/payment-ledger',[App\Http\Controllers\Admin\PaymentLogController::class, 'showPaymentLedger'])->name('admin.payment-ledger');
    Route::get('/admin/payment-ledger/{id}',[App\Http\Controllers\Admin\PaymentLogController::class, 'showDoctorPaymentLedger'])->name('admin.payment-ledger.doctor');
    Route::post('/admin/payment-ledger/mark-monthly-paid',[App\Http\Controllers\Admin\PaymentLogController::class, 'markMonthlyPayoutAsPaid'])->name('admin.payment-ledger.mark-monthly-paid');
    Route::post('/admin/refund', [PaymentController::class, 'processRefund']);

    // Affiliates
    Route::get('/admin/affiliate', [App\Http\Controllers\Admin\AffiliateController::class, 'index'])->name('admin.affiliate');
    Route::get('/admin/affiliate/generate-code', [App\Http\Controllers\Admin\AffiliateController::class, 'generateCode'])->name('admin.affiliate.generate-code');
    Route::post('/admin/affiliate/default-commission', [App\Http\Controllers\Admin\AffiliateController::class, 'updateDefaultCommission'])->name('admin.affiliate.default-commission');
    Route::post('/admin/affiliate', [App\Http\Controllers\Admin\AffiliateController::class, 'store'])->name('admin.affiliate.store');
    Route::put('/admin/affiliate/{affiliate}', [App\Http\Controllers\Admin\AffiliateController::class, 'update'])->name('admin.affiliate.update');
    Route::delete('/admin/affiliate/{affiliate}', [App\Http\Controllers\Admin\AffiliateController::class, 'destroy'])->name('admin.affiliate.destroy');

    // Clinics
    Route::get('/admin/clinic', [App\Http\Controllers\Admin\ClinicController::class, 'index'])->name('admin.clinic');
    Route::get('/admin/clinic/create', [App\Http\Controllers\Admin\ClinicController::class, 'create'])->name('admin.clinic.create');
    Route::post('/admin/clinic', [App\Http\Controllers\Admin\ClinicController::class, 'store'])->name('admin.clinic.store');
    Route::get('/admin/clinic/{clinic}', [App\Http\Controllers\Admin\ClinicController::class, 'show'])->name('admin.clinic.show');
    Route::get('/admin/clinic/{clinic}/edit', [App\Http\Controllers\Admin\ClinicController::class, 'edit'])->name('admin.clinic.edit');
    Route::get('/admin/clinic/{clinic}/appointments', [App\Http\Controllers\Admin\ClinicController::class, 'appointments'])->name('admin.clinic.appointments');
    Route::get('/admin/subscription-plans', [App\Http\Controllers\Admin\SubscriptionPlanController::class, 'index'])->name('admin.subscription-plans');
    Route::post('/admin/subscription-plans', [App\Http\Controllers\Admin\SubscriptionPlanController::class, 'store'])->name('admin.subscription-plans.store');
    Route::put('/admin/subscription-plans/{plan}', [App\Http\Controllers\Admin\SubscriptionPlanController::class, 'update'])->name('admin.subscription-plans.update');
    Route::put('/admin/clinic/{clinic}', [App\Http\Controllers\Admin\ClinicController::class, 'update'])->name('admin.clinic.update');
    Route::delete('/admin/clinic/{clinic}', [App\Http\Controllers\Admin\ClinicController::class, 'destroy'])->name('admin.clinic.destroy');

    // Clinic members (doctors and employees)
    Route::get('/admin/clinic/{clinic}/members/create', [App\Http\Controllers\Admin\ClinicMemberController::class, 'create'])->name('admin.clinic.members.create');
    Route::post('/admin/clinic/{clinic}/members', [App\Http\Controllers\Admin\ClinicMemberController::class, 'store'])->name('admin.clinic.members.store');
    Route::post('/admin/clinic/{clinic}/members/link', [App\Http\Controllers\Admin\ClinicMemberController::class, 'link'])->name('admin.clinic.members.link');
    Route::get('/admin/clinic/{clinic}/members/{member}/edit', [App\Http\Controllers\Admin\ClinicMemberController::class, 'edit'])->name('admin.clinic.members.edit');
    Route::put('/admin/clinic/{clinic}/members/{member}', [App\Http\Controllers\Admin\ClinicMemberController::class, 'update'])->name('admin.clinic.members.update');
    Route::delete('/admin/clinic/{clinic}/members/{member}', [App\Http\Controllers\Admin\ClinicMemberController::class, 'destroy'])->name('admin.clinic.members.destroy');

});

Route::get('password/reset/{token}', [\App\Http\Controllers\ResePasswordController::class, 'create'])
    ->name('password.reset');

Route::post('password/reset', [\App\Http\Controllers\ResePasswordController::class, 'update'])
    ->name('password.update');

Route::get('password/reset-success', [\App\Http\Controllers\ResePasswordController::class, 'success'])
    ->name('password.reset.success');
// Route::get('/admin', function () {
//     return view('admin.dashboard'); // Create a dashboard view
// });

// Flutter / SPA fallback: serve index.html for client-side routes only.
// Exclude static asset extensions so Laravel does not swallow .js/.json/etc.
Route::get('/{any}', function () {
    $indexPath = public_path('index.html');

    if (! file_exists($indexPath)) {
        abort(404);
    }

    return response()->file($indexPath);
})->where('any', '^(?!.*\.(js|json|css|png|jpg|jpeg|gif|webp|ico|svg|wasm|woff|woff2|ttf|map)$).*$');
