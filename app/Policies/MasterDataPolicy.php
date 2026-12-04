<?php

namespace App\Policies;

use App\Enums\AdminRole;
use App\Models\ApplicationSetting;
use App\Models\MasterRecord;
use App\Models\User;

class MasterDataPolicy
{
    public function viewAny(User $user): bool
    {
        return ApplicationSetting::enabled('master') && $user->hasPermission('master.read');
    }

    public function view(User $user, MasterRecord $record): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return ApplicationSetting::enabled('master') && $user->hasPermission('master.write');
    }

    public function update(User $user, MasterRecord $record): bool
    {
        return $this->create($user);
    }

    public function delete(User $user, MasterRecord $record): bool
    {
        return $this->create($user) && $user->role === AdminRole::SuperAdministrator && ! $record->active;
    }
}
