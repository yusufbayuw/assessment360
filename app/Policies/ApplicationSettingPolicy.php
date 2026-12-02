<?php

namespace App\Policies;

use App\Models\ApplicationSetting;
use App\Models\User;

class ApplicationSettingPolicy
{
    public function update(User $user, ApplicationSetting $setting): bool
    {
        return $user->hasPermission('system');
    }
}
