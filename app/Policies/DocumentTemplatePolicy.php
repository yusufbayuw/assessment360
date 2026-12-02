<?php

namespace App\Policies;

use App\Models\ApplicationSetting;
use App\Models\DocumentTemplate;
use App\Models\User;

class DocumentTemplatePolicy
{
    public function viewAny(User $user): bool
    {
        return ApplicationSetting::enabled('reviewers') && $user->hasPermission('system');
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, DocumentTemplate $template): bool
    {
        return $this->viewAny($user);
    }
}
