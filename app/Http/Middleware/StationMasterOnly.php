<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a Station Master inside the Attendance module of the portal.
 *
 * Runs on every web request (appended to the "web" group in bootstrap/app.php)
 * and does nothing for any other role. For a Station Master it lets through
 * only Driver Attendance, Vehicle Attendance (including their monthly views
 * and exports) and logout. Any other page they open is sent back to their
 * attendance list; any other form post or AJAX call is refused with 403.
 */
class StationMasterOnly
{
    /** URL paths a Station Master may use. */
    private const ALLOWED_PATHS = [
        'driverAttendances',
        'driverAttendances/*',
        'vehicleAttendances',
        'vehicleAttendances/*',
        'logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->isStationMaster()) {
            return $next($request);
        }

        if ($request->is(...self::ALLOWED_PATHS)) {
            return $next($request);
        }

        if ($request->isMethod('GET') && ! $request->expectsJson()) {
            return redirect()->route(
                $user->hasPermission('driver_attendances') ? 'driverAttendances.index' : 'vehicleAttendances.index'
            );
        }

        abort(403, 'Unauthorized: Station Masters can only use the Attendance module.');
    }
}
