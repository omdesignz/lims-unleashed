<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VAPLab;
use App\Services\LabNetworkAccess;

/**
 * Laboratories are created, changed and closed by an administrator, who passes every check
 * before this policy is asked. Everyone else may at most consult them.
 */
class VAPLabPolicy
{
    public function __construct(private readonly LabNetworkAccess $laboratories) {}

    public function viewAny(User $user): bool
    {
        return $user->can('view_departments');
    }

    /** Whoever manages the settings of a laboratory they work in sets its approvals on this page. */
    public function view(User $user, VAPLab $lab): bool
    {
        return $this->viewAny($user)
            || ($user->can('edit_settings') && $this->laboratories->memberships($user)->contains('id', $lab->id));
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, VAPLab $lab): bool
    {
        return false;
    }

    public function delete(User $user, VAPLab $lab): bool
    {
        return false;
    }

    public function restore(User $user, VAPLab $lab): bool
    {
        return false;
    }
}
