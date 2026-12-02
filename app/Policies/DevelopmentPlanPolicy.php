<?php

namespace App\Policies;

use App\Models\ApplicationSetting;
use App\Models\DevelopmentPlan;
use App\Models\User;

class DevelopmentPlanPolicy
{
    public function viewAny(User $user): bool
    {
        return ApplicationSetting::enabled('development') && $user->hasPermission('development');
    }

    public function view(User $user, DevelopmentPlan $plan): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, DevelopmentPlan $plan): bool
    {
        return $this->viewAny($user);
    }
}
