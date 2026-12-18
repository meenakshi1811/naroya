<?php

namespace App\Http\Middleware;

use App\Models\Clinic;
use App\Models\ClinicSubscription;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Doctor-app access for clinics that signed up themselves (clinics.owner_id is set): their
 * doctors and employees can use the app only while the clinic has an active subscription
 * (trial or paid period). Doctors outside such clinics, and clinics the admin created,
 * are not affected. Login, profile, the clinic sign-up and the subscription APIs stay
 * open so a clinic can always pay or renew.
 */
class EnsureClinicSubscription
{
    /** Paths (under /api) a clinic without a subscription can still use. */
    private const ALWAYS_OPEN = [
        'user',
        'logout',
        'update-profile',
        'my-clinic',
        'my-clinic/doctors',
        'clinic/signup/clinic',
        'clinic/profile',
        'clinic/profile/update',
        'clinic/details',
        'clinic/update',
        'subscription/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->clinic_id || $request->is(...array_map(fn ($path) => 'api/' . $path, self::ALWAYS_OPEN))) {
            return $next($request);
        }

        $selfSignedUp = Clinic::whereKey($user->clinic_id)->whereNotNull('owner_id')->exists();

        if (! $selfSignedUp) {
            return $next($request);
        }

        $active = ClinicSubscription::where('clinic_id', $user->clinic_id)
            ->where('payment_status', 'paid')
            ->where('end_date', '>', now())
            ->exists();

        if ($active) {
            return $next($request);
        }

        return response()->json([
            'success' => false,
            'code' => 'subscription_inactive',
            'message' => 'Your clinic has no active subscription. Please choose a plan to continue.',
            'data' => ['error' => 'Your clinic has no active subscription.'],
        ], 403);
    }
}
