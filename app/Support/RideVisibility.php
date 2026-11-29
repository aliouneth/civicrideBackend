<?php

namespace App\Support;

use App\Models\Ride;
use App\Models\User;

/** Single source of truth for direct ride-detail access. */
final class RideVisibility
{
    public static function canView(User $user, Ride $ride): bool
    {
        if ($user->isRole('support_team')) {
            return $ride->supportUsers()->whereKey($user->id)->exists();
        }

        if ($ride->isSubmitted()) {
            return $user->canDo('rides.review_submissions');
        }

        return true;
    }
}
