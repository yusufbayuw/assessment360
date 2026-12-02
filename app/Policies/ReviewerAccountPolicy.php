<?php

namespace App\Policies;

use App\Models\ApplicationSetting;
use App\Models\ReviewerAccount;
use App\Models\User;

class ReviewerAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return ApplicationSetting::enabled('reviewers') && $user->hasPermission('reviewers');
    }

    public function view(User $user, ReviewerAccount $account): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $user->hasPermission('recipients');
    }

    public function update(User $user, ReviewerAccount $account): bool
    {
        return $this->create($user);
    }

    public function print(User $user, ReviewerAccount $account): bool
    {
        return $this->create($user);
    }
}
