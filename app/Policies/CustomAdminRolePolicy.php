<?php

namespace App\Policies;

use App\Models\CustomAdminRole;
use App\Models\User;

class CustomAdminRolePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('system');
    }

    public function create(User $actor): bool
    {
        return $this->viewAny($actor);
    }

    public function update(User $actor, CustomAdminRole $role): bool
    {
        return $this->viewAny($actor);
    }
}
