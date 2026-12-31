<?php

namespace App\Http\Controllers\API\Frontend;

use App\Http\Controllers\Controller;
use App\Models\DriverCnic;
use App\Models\DriverLicense;
use App\Models\DriverSelfie;
use App\Models\DriverVehicle;
use App\Models\DriverVerification;
use App\Models\Profile;
use App\Models\VehicleType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class DriverDetailsController extends Controller
{
    /** Vehicle video upload limit (a 10-minute 720p phone video). */
    private const MAX_VIDEO_MB = 300;

    /**
     * KYC documents are locked once submitted (under review) or approved.
     * They become editable again only if the admin rejects the verification.
     */
    private function documentsLocked(User $user): bool
    {
        $verification = $user->driverVerification;

        // Verified by an admin without ever submitting: they can still add
        // documents (jobs need a saved vehicle).
        return $verification?->status === 'submitted'
            || ($verification?->status === 'approved' && $verification->submitted_at !== null);
    }

    private function lockedResponse(User $user)
    {
        return response()->json([
            'message' => 'Your KYC documents are ' . ($user->driverVerification->status === 'approved' ? 'approved' : 'under review') . ' and cannot be changed.',
            'verification_status' => $user->driverVerification->status,
            'locked' => true,
        ], Response::HTTP_FORBIDDEN);
    }

    private function lockMeta(User $user): array
    {
        return [
            'verification_status' => $user->driverVerification->status ?? 'not_submitted',
            'locked' => $this->documentsLocked($user),
        ];
    }

    public function getVehicleDetails(Request $request)
    {
        try {
            $user = $request->user();

            $driverVehicle = DriverVehicle::with('vehicleType')->where('driver_id', $user->id)->first();

            // Get only id and name of active vehicle types
            $vehicleTypes = VehicleType::where('is_active', 'active')
                ->select('id', 'name', 'requires_vehicle_video')
                ->get();

            $data = null;

            if ($driverVehicle) {
                $images = [];

                if (!empty($driverVehicle->vehicle_images)) {
                    $decodedImages = json_decode($driverVehicle->vehicle_images, true);

                    if (is_array($decodedImages)) {
                        foreach ($decodedImages as $img) {
                            // Correct way for storage images
                            $images[] = Storage::url($img);
                        }
                    }
                }

                // Prepare response data
                $data = [
                    'vehicle_type' => $driverVehicle->vehicleType->name,
                    'vehicle_type_id' => $driverVehicle->vehicle_type_id,
                    'requires_vehicle_video' => (bool) $driverVehicle->vehicleType?->requires_vehicle_video,
                    'vehicle_name' => $driverVehicle->vehicle_name,
                    'vehicle_make' => $driverVehicle->vehicle_make,
                    'vehicle_model' => $driverVehicle->vehicle_model,
                    'vehicle_color' => $driverVehicle->vehicle_color,
                    'vehicle_year' => $driverVehicle->vehicle_year,
                    'vehicle_plate_number' => $driverVehicle->vehicle_plate_number,
                    'vehicle_images' => $images,
                    'registration_paper' => $driverVehicle->registration_paper ? Storage::url($driverVehicle->registration_paper) : null,
                    'vehicle_video' => $driverVehicle->vehicle_video ? Storage::url($driverVehicle->vehicle_video) : null,
                ];
            }


            return response()->json([
                'vehicle' => $data,
                'vehicle_types' => $vehicleTypes,
                'can_edit_vehicle' => $user->driverVerification?->status !== 'submitted',
            ] + $this->lockMeta($user), Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Vehicle Details failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Delivery riders (Rider app, bikes only) have shorter vehicle KYC than
     * taxi drivers: 1 vehicle photo, no video, plate required.
     */
    private function isRider($user): bool
    {
        return $user->hasRole('rider');
    }

    public function updateVehicleDetails(Request $request)
    {
        $user = $request->user();
        $verification = $user->driverVerification;

        // While already under review, keep locked so admin reviews a stable snapshot.
        // Approved drivers ARE allowed to change their vehicle type/details --
        // saving resets verification back to 'submitted' for admin re-approval.
        if ($verification?->status === 'submitted') {
            return $this->lockedResponse($user);
        }

        $isRider = $this->isRider($user);
        $existingVehicle = DriverVehicle::where('driver_id', $user->id)->first();
        $hasExistingImages = $existingVehicle && !empty(json_decode((string) $existingVehicle->vehicle_images, true));
        $hasExistingRegPaper = $existingVehicle && !empty($existingVehicle->registration_paper);

        // Delivery riders only ride bikes, so the app doesn't have to ask.
        if ($isRider && !$request->filled('vehicle_type_id')) {
            $request->merge([
                'vehicle_type_id' => VehicleType::where('is_active', 'active')->where('name', 'like', '%bike%')->orderBy('id')->value('id'),
            ]);
        }

        $validator = Validator::make($request->all(), [
            'vehicle_type_id' => 'required|exists:vehicle_types,id',
            'vehicle_name' => $isRider ? 'nullable|string' : 'required|string',
            'vehicle_make' => 'nullable|string',
            'vehicle_model' => 'nullable|string',
            'vehicle_color' => 'nullable|string',
            'vehicle_year' => 'nullable|string',
            'vehicle_plate_number' => $isRider ? 'required|string' : 'nullable|string',
            'vehicle_images' => $hasExistingImages
                ? ($isRider ? 'nullable|array|min:1|max:4' : 'nullable|array|size:4')
                : ($isRider ? 'required|array|min:1|max:4' : 'required|array|size:4'),
            'vehicle_images.*' => 'image|mimes:jpeg,png,jpg,gif,svg|max_size',
            'registration_paper' => (($isRider || $hasExistingRegPaper) ? 'nullable' : 'required') . '|image|mimes:jpeg,png,jpg,gif,svg|max_size',
            // Size checked below (videos get their own, bigger limit).
            'vehicle_video' => 'nullable|file|mimes:mp4,mov,avi,3gp,mkv,webm',
        ]);

        $validator->after(function ($v) use ($request, $isRider) {
            $type = VehicleType::find($request->vehicle_type_id);
            if (!$type) {
                return;
            }
            $existing = DriverVehicle::where('driver_id', $request->user()->id)
                ->where('vehicle_type_id', $type->id)
                ->value('vehicle_video');
            if (!$isRider && $type->requires_vehicle_video && !$request->hasFile('vehicle_video') && !$existing) {
                $v->errors()->add('vehicle_video', 'A vehicle video (up to 10 minutes) is required for this vehicle type.');
            }
            if ($request->hasFile('vehicle_video') && $request->file('vehicle_video')->getSize() > self::MAX_VIDEO_MB * 1024 * 1024) {
                $v->errors()->add('vehicle_video', 'The vehicle video must be ' . self::MAX_VIDEO_MB . ' MB or smaller (up to 10 minutes).');
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $driverVehicle = $existingVehicle ?: new DriverVehicle();
            $driverVehicle->driver_id = $user->id;

            $driverVehicle->vehicle_type_id = $request->input('vehicle_type_id');
            $driverVehicle->vehicle_name = $request->input('vehicle_name') ?: VehicleType::find($request->vehicle_type_id)->name;
            $driverVehicle->vehicle_make = $request->input('vehicle_make');
            $driverVehicle->vehicle_model = $request->input('vehicle_model');
            $driverVehicle->vehicle_color = $request->input('vehicle_color');
            $driverVehicle->vehicle_year = $request->input('vehicle_year');
            $driverVehicle->vehicle_plate_number = $request->input('vehicle_plate_number');

            // Replace photos only when new ones are uploaded; otherwise keep existing.
            if ($request->hasFile('vehicle_images')) {
                $images = [];
                foreach ($request->file('vehicle_images') as $image) {
                    $images[] = $image->store('uploads/vehicle-images', 'public');
                }
                $driverVehicle->vehicle_images = json_encode($images);
            } else {
                $images = json_decode((string) $driverVehicle->vehicle_images, true) ?: [];
            }

            if ($request->hasFile('registration_paper')) {
                $driverVehicle->registration_paper = $request->file('registration_paper')->store('uploads/vehicle-registration', 'public');
            }

            $vehicleType = VehicleType::find($request->vehicle_type_id);
            if (!$vehicleType->requires_vehicle_video) {
                $driverVehicle->vehicle_video = null; // bikes: no video
            } elseif ($request->hasFile('vehicle_video')) {
                $driverVehicle->vehicle_video = $request->file('vehicle_video')->store('uploads/vehicle-videos', 'public');
            }

            $driverVehicle->save();

            // If driver was already approved, any vehicle change requires admin re-approval.
            $requiresReapproval = false;
            if ($verification && $verification->status === 'approved') {
                $verification->status = 'submitted';
                $verification->submitted_at = now();
                $verification->reviewed_by = null;
                $verification->reviewed_at = null;
                $verification->rejection_reason = null;
                $verification->save();
                $requiresReapproval = true;

                try {
                    $who = $isRider ? 'Rider' : 'Driver';
                    $admins = User::role(\App\Http\Controllers\Dashboard\User\UserController::ADMIN_PANEL_ROLES)->get();
                    if ($admins->isNotEmpty()) {
                        app('notificationService')->notifyUsers(
                            $admins,
                            "{$who} Vehicle Updated — Review Required",
                            "{$user->name} changed their vehicle details ({$driverVehicle->vehicleType->name}). Please re-verify.",
                            'drivers',
                            $user->id,
                            'pending_verifications'
                        );
                    }
                } catch (\Throwable $e) {
                    Log::warning('Vehicle update admin notification failed', ['driver_id' => $user->id, 'error' => $e->getMessage()]);
                }
            }

            return response()->json([
                'message' => $requiresReapproval
                    ? 'Vehicle details updated and sent for admin approval.'
                    : 'Vehicle details updated successfully',
                'requires_reapproval' => $requiresReapproval,
                'verification_status' => $user->fresh()->driverVerification?->status ?? 'not_submitted',
                'vehicle' => [
                    'vehicle_type' => $driverVehicle->vehicleType->name,
                    'vehicle_type_id' => $driverVehicle->vehicle_type_id,
                    'requires_vehicle_video' => (bool) $vehicleType->requires_vehicle_video,
                    'vehicle_name' => $driverVehicle->vehicle_name,
                    'vehicle_make' => $driverVehicle->vehicle_make,
                    'vehicle_model' => $driverVehicle->vehicle_model,
                    'vehicle_color' => $driverVehicle->vehicle_color,
                    'vehicle_year' => $driverVehicle->vehicle_year,
                    'vehicle_plate_number' => $driverVehicle->vehicle_plate_number,
                    'vehicle_images' => array_map(fn ($img) => Storage::url($img), $images),
                    'registration_paper' => $driverVehicle->registration_paper ? Storage::url($driverVehicle->registration_paper) : null,
                    'vehicle_video' => $driverVehicle->vehicle_video ? Storage::url($driverVehicle->vehicle_video) : null,
                ]
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Update Vehicle Details failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getLicenseDetails(Request $request)
    {
        try {
            $user = $request->user();

            $driverLicense = DriverLicense::where('driver_id', $user->id)->first();

            $data = null;

            if ($driverLicense) {
                // Prepare response data
                $data = [
                    'name' => $driverLicense->name,
                    'license_number' => $driverLicense->license_number,
                    'address' => $driverLicense->address,
                    'front_picture' => Storage::url($driverLicense->front_picture),
                    'back_picture' => Storage::url($driverLicense->back_picture),
                ];
            }

            return response()->json([
                'license' => $data,
            ] + $this->lockMeta($user), Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API License Details failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function updateLicenseDetails(Request $request)
    {
        if ($this->documentsLocked($request->user())) {
            return $this->lockedResponse($request->user());
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string',
            'license_number' => 'required|string',
            'address' => $this->isRider($request->user()) ? 'nullable|string' : 'required|string',
            'front_picture' => 'required|image|mimes:jpeg,png,jpg,gif,svg|max_size',
            'back_picture' => 'required|image|mimes:jpeg,png,jpg,gif,svg|max_size',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $user = $request->user();

            $driverLicense = DriverLicense::where('driver_id', $user->id)->first();

            if (!$driverLicense) {
                $driverLicense = new DriverLicense();
                $driverLicense->driver_id = $user->id;
            }

            $driverLicense->name = $request->input('name');
            $driverLicense->license_number = $request->input('license_number');
            $driverLicense->address = $request->input('address');

            if ($request->hasFile('front_picture')) {
                $path = $request->file('front_picture')->store('uploads/license-images', 'public');
                $driverLicense->front_picture = $path;
            }

            if ($request->hasFile('back_picture')) {
                $path = $request->file('back_picture')->store('uploads/license-images', 'public');
                $driverLicense->back_picture = $path;
            }

            $driverLicense->save();

            return response()->json([
                'message' => 'License details updated successfully',
                'license' => [
                    'name' => $driverLicense->name,
                    'license_number' => $driverLicense->license_number,
                    'address' => $driverLicense->address,
                    'front_picture' => url($driverLicense->front_picture),
                    'back_picture' => url($driverLicense->back_picture),
                ]
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Update License Details failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getPersonalInformation(Request $request)
    {
        try {
            $user = $request->user();
            $profile = Profile::where('user_id', $user->id)->first();

            $data = null;
            if ($profile) {
                // Prepare response data
                $data = [
                    'first_name' => $profile->first_name,
                    'last_name' => $profile->last_name,
                    'dob' => $profile->dob,
                    'gender' => $profile->gender,
                    'profile_image' => url($profile->profile_image),
                ];
            }

            return response()->json([
                'personal_information' => $data,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Personal Information failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function updatePersonalInformation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string',
            'last_name' => 'nullable|string',
            'dob' => 'nullable|date',
            'gender' => 'nullable|string',
            'profile_image' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max_size',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $user = $request->user();

            $profile = Profile::where('user_id', $user->id)->first();

            if (!$profile) {
                $profile = new Profile();
                $profile->user_id = $user->id;
            }

            $profile->first_name = $request->input('first_name');
            $profile->last_name = $request->input('last_name');
            $profile->dob = $request->input('dob') ? date('Y-m-d', strtotime($request->input('dob'))) : null;
            $profile->gender = $request->input('gender');

            if ($request->hasFile('profile_image')) {
                if (isset($profile->profile_image) && File::exists(public_path($profile->profile_image))) {
                    File::delete(public_path($profile->profile_image));
                }

                $profileImage = $request->file('profile_image');
                $profileImage_ext = $profileImage->getClientOriginalExtension();
                $profileImage_name = time() . '_profileImage.' . $profileImage_ext;

                $profileImage_path = 'uploads/profile-images';
                $profileImage->move(public_path($profileImage_path), $profileImage_name);
                $profile->profile_image = $profileImage_path . "/" . $profileImage_name;
            }

            $profile->save();

            $user = User::where('id', $user->id)->first();
            $user->name = $request->input('first_name') . ' ' . $request->input('last_name');
            $user->save();

            return response()->json([
                'message' => 'Personal information updated successfully',
                'personal_information' => [
                    'first_name' => $profile->first_name,
                    'last_name' => $profile->last_name,
                    'dob' => $profile->dob,
                    'gender' => $profile->gender,
                    'profile_image' => url($profile->profile_image),
                ]
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Update Personal Information failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getCNICDetails(Request $request)
    {
        try {
            $user = $request->user();

            $driverCNIC = DriverCnic::where('driver_id', $user->id)->first();

            $data = null;

            if ($driverCNIC) {
                // Prepare response data
                $data = [
                    'name' => $driverCNIC->name,
                    'cnic_number' => $driverCNIC->cnic_number,
                    'issue_date' => $driverCNIC->issue_date,
                    'front_picture' => Storage::url($driverCNIC->front_picture),
                    'back_picture' => Storage::url($driverCNIC->back_picture),
                ];
            }

            return response()->json([
                'cnic' => $data,
            ] + $this->lockMeta($user), Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API CNIC Details failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function updateCNICDetails(Request $request)
    {
        if ($this->documentsLocked($request->user())) {
            return $this->lockedResponse($request->user());
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string',
            'cnic_number' => 'required|string',
            'issue_date' => 'nullable|string',
            'front_picture' => 'required|image|mimes:jpeg,png,jpg,gif,svg|max_size',
            'back_picture' => 'required|image|mimes:jpeg,png,jpg,gif,svg|max_size',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $user = $request->user();

            $driverCNIC = DriverCnic::where('driver_id', $user->id)->first();

            if (!$driverCNIC) {
                $driverCNIC = new DriverCnic();
                $driverCNIC->driver_id = $user->id;
            }

            $driverCNIC->name = $request->input('name');
            $driverCNIC->cnic_number = $request->input('cnic_number');
            $driverCNIC->issue_date = $request->input('issue_date') ? date('Y-m-d', strtotime($request->input('issue_date'))) : null;

            if ($request->hasFile('front_picture')) {
                $path = $request->file('front_picture')->store('uploads/cnic-images', 'public');
                $driverCNIC->front_picture = $path;
            }

            if ($request->hasFile('back_picture')) {
                $path = $request->file('back_picture')->store('uploads/cnic-images', 'public');
                $driverCNIC->back_picture = $path;
            }

            $driverCNIC->save();

            return response()->json([
                'message' => 'CNIC details updated successfully',
                'cnic' => [
                    'name' => $driverCNIC->name,
                    'cnic_number' => $driverCNIC->cnic_number,
                    'issue_date' => $driverCNIC->issue_date,
                    'front_picture' => url($driverCNIC->front_picture),
                    'back_picture' => url($driverCNIC->back_picture),
                ]
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Update CNIC Details failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function updateDriverStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'driver_status' => 'required|in:busy,available',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $user = $request->user();

            // See DispatchSettingsService::driverVerificationEnabled(),
            // the single switch for every verification gate in the app.
            if (\App\Services\DispatchSettingsService::driverVerificationEnabled() && $request->driver_status === 'available' && $user->driverVerification?->status !== 'approved') {
                return response()->json([
                    'message' => 'You cannot go online until your verification is approved.',
                ], Response::HTTP_FORBIDDEN);
            }

            $user->driver_status = $request->driver_status;
            $user->save();

            return response()->json([
                'message' => 'Driver status updated successfully.',
                'driver_status' => $user->driver_status,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Update Driver Status failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Batch 3 Part 4 -- go online (start receiving offers). Optional
     * latitude/longitude so the first offer can be matched by distance
     * immediately.
     */
    public function goOnline(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $user = $request->user();

            if (\App\Services\DispatchSettingsService::driverVerificationEnabled() && $user->driverVerification?->status !== 'approved') {
                return response()->json([
                    'message' => 'You cannot go online until your verification is approved.',
                ], Response::HTTP_FORBIDDEN);
            }

            if ($user->hasRole('driver') && !$user->hasRole('rider')) {
                $paymentHold = \App\Services\TaxiBalanceService::paymentHoldStatus($user);
                if ($paymentHold['is_on_hold']) {
                    return response()->json([
                        'message' => 'Clear your dues/payment',
                        'offer_block_reason' => 'weekly_payment_hold',
                        'payment_hold' => $paymentHold,
                    ], Response::HTTP_FORBIDDEN);
                }
            }

            \App\Services\DriverPresenceService::goOnline(
                $user,
                $request->filled('latitude') ? (float) $request->latitude : null,
                $request->filled('longitude') ? (float) $request->longitude : null
            );

            return response()->json(array_merge(
                ['message' => 'You are online and will receive new jobs.'],
                \App\Services\DriverPresenceService::payload($user->fresh())
            ), Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Go Online failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function goOffline(Request $request)
    {
        try {
            $user = $request->user();
            \App\Services\DriverPresenceService::goOffline($user, 'manual');
            // Deliberate tap only (auto-offline doesn't come through here).
            \App\Services\FoodDispatchService::releaseOffersFor($user);

            return response()->json(array_merge(
                ['message' => 'You are offline and will not receive new jobs.'],
                \App\Services\DriverPresenceService::payload($user->fresh())
            ), Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Go Offline failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getOnlineStatus(Request $request)
    {
        $user = $request->user();
        $payload = \App\Services\DriverPresenceService::payload($user);
        if ($user->hasRole('driver') && !$user->hasRole('rider')) {
            $payload['payment_hold'] = \App\Services\TaxiBalanceService::paymentHoldStatus($user);
        }

        return response()->json($payload, Response::HTTP_OK);
    }

    public function updateSelfie(Request $request)
    {
        if ($this->documentsLocked($request->user())) {
            return $this->lockedResponse($request->user());
        }

        $validator = Validator::make($request->all(), [
            'picture' => 'required|image|mimes:jpeg,png,jpg,gif,svg|max_size',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $user = $request->user();

            $driverSelfie = DriverSelfie::where('driver_id', $user->id)->first();

            if (!$driverSelfie) {
                $driverSelfie = new DriverSelfie();
                $driverSelfie->driver_id = $user->id;
            }

            $driverSelfie->picture = $request->file('picture')->store('uploads/selfie-images', 'public');
            $driverSelfie->save();

            return response()->json([
                'message' => 'Selfie updated successfully',
                'selfie' => [
                    'picture' => Storage::url($driverSelfie->picture),
                ]
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Update Selfie failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Marks the driver's verification as submitted for admin review. Requires
     * every document (CNIC, license, vehicle incl. registration paper +
     * video, selfie) to already be uploaded via their own endpoints -- this
     * endpoint doesn't accept files itself, it just flips the gate once
     * everything else is in place.
     */
    public function submitVerification(Request $request)
    {
        try {
            $user = $request->user();

            if ($this->documentsLocked($user)) {
                return $this->lockedResponse($user);
            }

            // Already verified by an admin: submitting must not undo that.
            if ($user->driverVerification?->status === 'approved') {
                return response()->json([
                    'message' => 'Your account is already verified.',
                    'status' => 'approved',
                ], Response::HTTP_OK);
            }

            $isRider = $this->isRider($user);
            $missing = [];
            if (!$user->driverCnic || !$user->driverCnic->front_picture || !$user->driverCnic->back_picture) {
                $missing[] = 'cnic';
            }
            if (!$user->driverLicense || blank($user->driverLicense->license_number) || !$user->driverLicense->front_picture || !$user->driverLicense->back_picture) {
                $missing[] = 'license';
            }
            if (!$user->driverSelfie || !$user->driverSelfie->picture) {
                $missing[] = 'selfie';
            }
            $vehicle = $user->driverVehicle;
            $vehicleImageCount = $vehicle && $vehicle->vehicle_images ? count(json_decode($vehicle->vehicle_images, true) ?: []) : 0;
            $vehicleIncomplete = $isRider
                ? (!$vehicle || $vehicleImageCount < 1 || !$vehicle->vehicle_plate_number)
                : (!$vehicle || $vehicleImageCount < 4 || !$vehicle->registration_paper
                    || ($vehicle->vehicleType?->requires_vehicle_video && !$vehicle->vehicle_video));
            if ($vehicleIncomplete) {
                $missing[] = 'vehicle';
            }

            if (!empty($missing)) {
                return response()->json([
                    'message' => 'Please complete all required documents before submitting.',
                    'missing' => $missing,
                ], Response::HTTP_BAD_REQUEST);
            }

            $verification = DriverVerification::firstOrNew(['driver_id' => $user->id]);
            $verification->driver_id = $user->id;
            $verification->status = 'submitted';
            $verification->rejection_reason = null;
            $verification->submitted_at = now();
            $verification->reviewed_by = null;
            $verification->reviewed_at = null;
            $verification->save();

            $who = $user->hasRole('rider') ? 'Rider' : 'Driver';
            $admins = \App\Models\User::role(\App\Http\Controllers\Dashboard\User\UserController::ADMIN_PANEL_ROLES)->get();
            app('notificationService')->notifyUsers(
                $admins,
                "New {$who} Verification Request",
                "{$user->name} submitted documents for KYC verification.",
                'drivers',
                $user->id,
                'pending_verifications'
            );

            if ($user->email) {
                try {
                    $partnerType = $user->hasRole('rider') ? 'rider' : 'driver';
                    \Illuminate\Support\Facades\Mail::to($user->email)->send(new \App\Mail\KycSubmittedMail($user, $partnerType));
                } catch (\Throwable $mailError) {
                    Log::warning('KYC submitted email failed', [
                        'user_id' => $user->id,
                        'error' => $mailError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'message' => 'Verification submitted successfully.',
                'status' => $verification->status,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Submit Verification failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Backs the driver app's "waiting for approval" screen.
     */
    public function getVerificationStatus(Request $request)
    {
        try {
            $user = $request->user();
            $verification = $user->driverVerification;

            return response()->json([
                'status' => $verification->status ?? 'not_submitted',
                'rejection_reason' => $verification->rejection_reason ?? null,
                'submitted_at' => $verification?->submitted_at?->toIso8601String(),
                'reviewed_at' => $verification?->reviewed_at?->toIso8601String(),
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Verification Status failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Everything submitted for KYC in one call -- backs the app's Documents
     * screen (read-only while locked).
     */
    public function getDocuments(Request $request)
    {
        try {
            $user = $request->user();
            $url = fn ($path) => $path ? Storage::url($path) : null;
            $cnic = $user->driverCnic;
            $license = $user->driverLicense;
            $vehicle = $user->driverVehicle;
            $images = $vehicle && $vehicle->vehicle_images ? (json_decode($vehicle->vehicle_images, true) ?: []) : [];

            return response()->json($this->lockMeta($user) + [
                'rejection_reason' => $user->driverVerification->rejection_reason ?? null,
                'cnic' => $cnic ? [
                    'name' => $cnic->name,
                    'cnic_number' => $cnic->cnic_number,
                    'issue_date' => $cnic->issue_date,
                    'front_picture' => $url($cnic->front_picture),
                    'back_picture' => $url($cnic->back_picture),
                ] : null,
                'license' => $license ? [
                    'name' => $license->name,
                    'license_number' => $license->license_number,
                    'address' => $license->address,
                    'front_picture' => $url($license->front_picture),
                    'back_picture' => $url($license->back_picture),
                ] : null,
                'selfie' => $user->driverSelfie ? ['picture' => $url($user->driverSelfie->picture)] : null,
                'vehicle' => $vehicle ? [
                    'vehicle_type_id' => $vehicle->vehicle_type_id,
                    'vehicle_type' => $vehicle->vehicleType?->name,
                    'requires_vehicle_video' => (bool) $vehicle->vehicleType?->requires_vehicle_video,
                    'vehicle_name' => $vehicle->vehicle_name,
                    'vehicle_make' => $vehicle->vehicle_make,
                    'vehicle_model' => $vehicle->vehicle_model,
                    'vehicle_color' => $vehicle->vehicle_color,
                    'vehicle_year' => $vehicle->vehicle_year,
                    'vehicle_plate_number' => $vehicle->vehicle_plate_number,
                    'vehicle_images' => array_map($url, $images),
                    'registration_paper' => $url($vehicle->registration_paper),
                    'vehicle_video' => $url($vehicle->vehicle_video),
                ] : null,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Documents failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
