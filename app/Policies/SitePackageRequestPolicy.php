<?php

namespace App\Policies;

use App\Models\SitePackageRequest;
use App\Models\User;

class SitePackageRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, SitePackageRequest $request): bool
    {
        return true;
    }

    /** The receipt shows a customer's bank details: operators and Super Admin. */
    public function downloadReceipt(User $user, SitePackageRequest $request): bool
    {
        return $user->canWriteOps();
    }

    /** Approve and apply, or decline. */
    public function decide(User $user): bool
    {
        return $user->can('ops.packages');
    }
}
