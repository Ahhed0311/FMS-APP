<?php

namespace App\Http\Middleware;

use App\Models\MobileApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Signs in API requests from the FMS mobile app by their bearer token.
 *
 * 
 * 
 * 
 * 
 * The user is set on the default guard, so auth()->user(), hasPermission()
 * and the CheckPermission middleware behave exactly as they do for the portal.
 */
class AuthenticateMobileToken
{
    public function handle(Request $request, Closure $next)
    {
        $plain = $request->bearerToken();
        $token = $plain ? MobileApiToken::with('user')->where('token', hash('sha256', $plain))->first() : null;

        if (! $token || $token->isExpired() || ! $token->user || (int) $token->user->is_active !== 1) {
            return response()->json([
                'message' => 'Your session has ended. Please sign in again.',
            ], 401);
        }

        Auth::setUser($token->user);
        $request->attributes->set('mobile_api_token', $token);

        // One write a minute at most, rather than one per request.
        if (! $token->last_used_at || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $next($request);
    }
}
