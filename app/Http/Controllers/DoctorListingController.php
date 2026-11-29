<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The doctor's own switch for being listed in the patient app's doctor lists.
 */
class DoctorListingController extends Controller
{
    /**
     * POST /api/doctor/listing-visibility with status 1 (show in the patient app's doctor
     * listing, the default) or 0 (hide). Patients can still open the doctor's profile
     * through a direct link and book their clinic tokens.
     */
    public function update(Request $request): JsonResponse
    {
        $doctor = $request->user();

        if ($doctor->isEmployee()) {
            return $this->error('Only doctors can change their listing.', 403);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:0,1',
        ]);

        if ($validator->fails()) {
            return $this->error('status must be 0 (hide) or 1 (show).');
        }

        $doctor->show_in_listing = (int) $request->input('status');
        $doctor->save();

        return response()->json([
            'message' => $doctor->show_in_listing
                ? 'Your profile is now shown in the doctor listing.'
                : 'Your profile is now hidden from the doctor listing.',
            'data' => [
                'doctor_id' => $doctor->id,
                'show_in_listing' => (int) $doctor->show_in_listing,
            ],
        ], 200);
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
