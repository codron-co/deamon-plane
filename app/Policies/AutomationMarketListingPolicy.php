<?php

namespace App\Policies;

use App\Enums\OpsRole;
use App\Models\AutomationMarketListing;
use App\Models\User;

class AutomationMarketListingPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, AutomationMarketListing $listing): bool
    {
        return true;
    }

    /** Verify, hide, close a report, stop a site from publishing. */
    public function review(User $user): bool
    {
        return $user->canWriteOps();
    }

    /** The badge that says "this is ours". */
    public function setOfficial(User $user): bool
    {
        return $user->hasRole(OpsRole::SuperAdmin->value);
    }
}
