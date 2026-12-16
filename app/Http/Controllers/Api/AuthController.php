<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MobileApiToken;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Sign-in for the FMS mobile app. Uses the same accounts, passwords and
 * "is_active" rule as the portal's login page (CustomLoginController).
 */
class AuthController extends Controller
{
    /** Portal permissions the app has screens for. */
    public const APP_PERMISSIONS = ['driver_attendances', 'vehicle_attendances'];

    public function login(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        $user = User::with('role.permissions')
            ->where('email', $request->input('email'))
            ->where('is_active', 1)
            ->first();

        if (! $user || ! Hash::check($request->input('password'), $user->password)) {
            return response()->json([
                'message' => 'Invalid login credentials or account is inactive.',
            ], 422);
        }

        $permissions = $this->permissionsFor($user);

        if (! in_array(true, $permissions, true)) {
            return response()->json([
                'message' => 'Your account does not have access to Driver Attendance or Vehicle Attendance. Ask your administrator to allow it for your role.',
            ], 403);
        }

        [$token, $plain] = MobileApiToken::issue($user, $request->input('device_name'));

        return response()->json([
            'token' => $plain,
            'expires_at' => optional($token->expires_at)->toIso8601String(),
            'user' => $this->userPayload($user),
            'permissions' => $permissions,
            'server' => $this->serverPayload(),
        ]);
    }

    public function me(Request $request)
    {
        $user = $request->user()->loadMissing('role.permissions');

        return response()->json([
            'user' => $this->userPayload($user),
            'permissions' => $this->permissionsFor($user),
            'server' => $this->serverPayload(),
        ]);
    }

    public function logout(Request $request)
    {
        $token = $request->attributes->get('mobile_api_token');
        $token?->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    private function permissionsFor(User $user): array
    {
        $permissions = [];
        foreach (self::APP_PERMISSIONS as $label) {
            $permissions[$label] = $user->hasPermission($label);
        }

        return $permissions;
    }

    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->name,
        ];
    }

    private function serverPayload(): array
    {
        return [
            'date' => now()->toDateString(),
            'timezone' => config('app.timezone'),
        ];
    }
}
