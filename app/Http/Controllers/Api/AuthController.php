<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
            'password' => Hash::make($validated['password']),
        ]);

        $token = $user->createToken('mobile-app')->plainTextToken;

        return response()->json([
            'message' => 'Account created successfully.',
            'token' => $token,
            'user' => $user,
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mobile' => ['required', 'string', 'max:20'],
            'role' => ['required', Rule::in(['resident', 'official'])],
            'password' => ['required', 'string'],
        ]);

        $normalizedMobile = preg_replace('/\D/', '', $validated['mobile']);
        $user = User::where('role', $validated['role'])
            ->where('mobile', $normalizedMobile)
            ->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'mobile' => ['Invalid credentials.'],
            ]);
        }

        $token = $user->createToken('mobile-app')->plainTextToken;

        return response()->json([
            'message' => 'Login successful.',
            'token' => $token,
            'user' => $user,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'Logout successful.',
        ]);
    }
}
