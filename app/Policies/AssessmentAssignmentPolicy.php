<?php

namespace App\Policies;

use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\ReviewerAccount;
use App\Models\User;

class AssessmentAssignmentPolicy
{
    public function viewAny(User $user): bool
    {
        return ApplicationSetting::enabled('assignments') && $user->hasPermission('assignments');
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $user->hasPermission('recipients');
    }

    public function answer(ReviewerAccount $reviewer, AssessmentAssignment $assignment): bool
    {
        return ApplicationSetting::enabled('reviewer_portal') && $reviewer->id === $assignment->reviewer_account_id;
    }
}
