<?php

namespace App\Policies;

use App\Enums\AdminRole;
use App\Models\User;

class SystemPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('system');
    }

    public function view(User $actor, User $record): bool
    {
        return $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return $this->viewAny($actor);
    }

    public function update(User $actor, User $record): bool
    {
        return $this->viewAny($actor) && ($record->role !== AdminRole::SuperAdministrator || $actor->is($record));
    }
}
