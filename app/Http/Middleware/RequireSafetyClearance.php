<?php

namespace App\Http\Middleware;

use App\Services\DriverSafetyService;
use App\Support\UserTimezone;
use Closure;
use Illuminate\Http\Request;

/**
 * Blocks driver dispatch/API access until the daily safety inspection has
 * passed and all previous safety defects have photo-backed resolutions.
 * Non-driver roles (and platform admins) pass straight through.
 */
class RequireSafetyClearance
{
    public function __construct(private readonly DriverSafetyService $safety)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (! $user || $user->is_platform_admin || ! $user->isRole('driver')) {
            return $next($request);
        }

        $status = $this->safety->statusFor($user, UserTimezone::fromRequest($request));
        if (! ($status['blocked'] ?? false)) {
            return $next($request);
        }

        $needsResolution = (bool) $status['requiresResolution'];

        return response()->json([
            'message' => $needsResolution
                ? 'Resolve your previous safety issues before continuing.'
                : 'Complete your daily safety inspection before starting your shift.',
            'code' => $needsResolution ? 'SAFETY_DEFECTS_OPEN' : 'SAFETY_CHECK_REQUIRED',
            'safety_status' => $status,
        ], 403);
    }
}
