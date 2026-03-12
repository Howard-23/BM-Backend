<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OfficialActivationProfile;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'mobile' => ['required', 'string', 'max:20'],
            'role' => ['required', Rule::in(['resident', 'official'])],
            'province' => ['nullable', 'string', 'max:100'],
            'city_municipality' => ['nullable', 'string', 'max:100'],
            'barangay' => ['nullable', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'suffix' => ['nullable', 'string', 'max:20'],
            'religion' => ['nullable', 'string', 'max:100'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);

        $normalizedMobile = preg_replace('/\D/', '', $validated['mobile']);
        $exists = User::where('role', $validated['role'])
            ->where('mobile', $normalizedMobile)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'mobile' => ['Account already exists for this role and mobile number.'],
            ]);
        }

        $user = User::create([
            'name' => $validated['name'],
            'email' => sprintf(
                '%s+%s@barangaymo.local',
                $validated['role'],
                $normalizedMobile
            ),
            'mobile' => $normalizedMobile,
            'role' => $validated['role'],
            'province' => $validated['province'] ?? null,
            'city_municipality' => $validated['city_municipality'] ?? null,
            'barangay' => $validated['barangay'] ?? null,
            'middle_name' => $validated['middle_name'] ?? null,
            'suffix' => $validated['suffix'] ?? null,
            'religion' => $validated['religion'] ?? null,
            'password' => Hash::make($validated['password']),
        ]);

        $this->issueOtp($user);

        return response()->json([
            'message' => 'Account created successfully. Enter the OTP to verify your account.',
            'otp_required' => true,
            'otp_expires_at' => $user->otp_expires_at?->toIso8601String(),
            'otp_debug_code' => $this->debugOtpCode($user),
            'user' => $user->fresh(),
        ], 201);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mobile' => ['required', 'string', 'max:20'],
            'role' => ['required', Rule::in(['resident', 'official'])],
            'otp' => ['required', 'digits:6'],
        ]);

        $user = $this->findUser($validated['mobile'], $validated['role']);
        if (! $user) {
            throw ValidationException::withMessages([
                'mobile' => ['Account not found for this role and mobile number.'],
            ]);
        }

        if ($user->otp_verified_at !== null) {
            $token = $user->createToken('mobile-app')->plainTextToken;

            return response()->json([
                'message' => 'Account already verified.',
                'token' => $token,
                'user' => $user,
            ]);
        }

        if ($user->otp_expires_at === null || $user->otp_expires_at->isPast()) {
            $this->issueOtp($user);

            return response()->json([
                'message' => 'OTP expired. A new OTP has been generated.',
                'otp_required' => true,
                'otp_expires_at' => $user->otp_expires_at?->toIso8601String(),
                'otp_debug_code' => $this->debugOtpCode($user),
            ], 422);
        }

        if (! hash_equals((string) $user->otp_code, (string) $validated['otp'])) {
            throw ValidationException::withMessages([
                'otp' => ['Invalid OTP code.'],
            ]);
        }

        $user->forceFill([
            'otp_code' => null,
            'otp_expires_at' => null,
            'otp_verified_at' => now(),
        ])->save();

        $token = $user->createToken('mobile-app')->plainTextToken;

        return response()->json([
            'message' => 'OTP verified successfully.',
            'token' => $token,
            'user' => $user->fresh(),
        ]);
    }

    public function resendOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mobile' => ['required', 'string', 'max:20'],
            'role' => ['required', Rule::in(['resident', 'official'])],
        ]);

        $user = $this->findUser($validated['mobile'], $validated['role']);
        if (! $user) {
            throw ValidationException::withMessages([
                'mobile' => ['Account not found for this role and mobile number.'],
            ]);
        }

        if ($user->otp_verified_at !== null) {
            return response()->json([
                'message' => 'Account already verified. Please log in.',
            ]);
        }

        $this->issueOtp($user);

        return response()->json([
            'message' => 'A new OTP has been generated.',
            'otp_required' => true,
            'otp_expires_at' => $user->otp_expires_at?->toIso8601String(),
            'otp_debug_code' => $this->debugOtpCode($user),
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mobile' => ['required', 'string', 'max:20'],
            'role' => ['required', Rule::in(['resident', 'official'])],
            'password' => ['required', 'string'],
        ]);

        $user = $this->findUser($validated['mobile'], $validated['role']);

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'mobile' => ['Invalid credentials.'],
            ]);
        }

        if ($user->otp_verified_at === null) {
            if ($user->otp_expires_at === null || $user->otp_expires_at->isPast()) {
                $this->issueOtp($user);
            }

            return response()->json([
                'message' => 'Verify your OTP before logging in.',
                'otp_required' => true,
                'otp_expires_at' => $user->otp_expires_at?->toIso8601String(),
                'otp_debug_code' => $this->debugOtpCode($user),
                'user' => $user,
            ], 403);
        }

        $token = $user->createToken('mobile-app')->plainTextToken;

        return response()->json([
            'message' => 'Login successful.',
            'token' => $token,
            'user' => $user,
        ]);
    }

    public function completeActivation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'province' => ['required', 'string', 'max:100'],
            'city_municipality' => ['required', 'string', 'max:100'],
            'barangay' => ['required', 'string', 'max:100'],
            'secretary_first_name' => ['required', 'string', 'max:100'],
            'secretary_middle_name' => ['nullable', 'string', 'max:100'],
            'secretary_last_name' => ['required', 'string', 'max:100'],
            'secretary_suffix' => ['nullable', 'string', 'max:20'],
            'id_type' => ['required', 'string', 'max:100'],
            'valid_id_file_name' => ['nullable', 'string', 'max:255'],
            'secretary_mobile' => ['nullable', 'string', 'max:20'],
            'secretary_email' => ['nullable', 'email', 'max:255'],
            'punong_first_name' => ['required', 'string', 'max:100'],
            'punong_middle_name' => ['nullable', 'string', 'max:100'],
            'punong_last_name' => ['required', 'string', 'max:100'],
            'punong_suffix' => ['nullable', 'string', 'max:20'],
            'signature' => ['required', 'string', 'max:255'],
            'accepted_certification' => ['required', 'boolean'],
            'population' => ['nullable', 'integer', 'min:0'],
            'households' => ['nullable', 'integer', 'min:0'],
            'division_type' => ['nullable', 'string', 'max:50'],
            'founded' => ['nullable', 'string', 'max:100'],
        ]);

        if (! $validated['accepted_certification']) {
            throw ValidationException::withMessages([
                'accepted_certification' => ['You must accept certification terms.'],
            ]);
        }

        /** @var User|null $user */
        $user = $request->user();
        if (! $user) {
            return response()->json([
                'message' => 'Unauthorized.',
            ], 401);
        }

        $user->forceFill([
            'activation_completed' => true,
            'province' => $validated['province'],
            'city_municipality' => $validated['city_municipality'],
            'barangay' => $validated['barangay'],
        ])->save();

        OfficialActivationProfile::updateOrCreate(
            ['user_id' => $user->id],
            [
                'payload' => $validated,
                'completed_at' => now(),
            ]
        );

        return response()->json([
            'message' => 'Activation details saved successfully.',
            'user' => $user->fresh(),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'Logout successful.',
        ]);
    }

    private function findUser(string $mobile, string $role): ?User
    {
        $normalizedMobile = preg_replace('/\D/', '', $mobile);

        return User::where('role', $role)
            ->where('mobile', $normalizedMobile)
            ->first();
    }

    private function issueOtp(User $user): void
    {
        $user->forceFill([
            'otp_code' => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'otp_expires_at' => Carbon::now()->addMinutes(5),
            'otp_verified_at' => null,
        ])->save();
    }

    private function debugOtpCode(User $user): ?string
    {
        if (app()->environment(['local', 'testing'])) {
            return $user->otp_code;
        }

        return null;
    }
}
