<?php

namespace App\Policies;

use App\Enums\PeriodStatus;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\User;

class AggregateResultPolicy
{
    public function viewAny(User $user): bool
    {
        return ApplicationSetting::enabled('results') && $user->hasPermission('results');
    }

    public function view(User $user, AggregateResult $result): bool
    {
        return $this->viewAny($user) && in_array($result->period->status, [PeriodStatus::Published, PeriodStatus::Archived], true);
    }

    public function publish(User $user, AssessmentPeriod $period): bool
    {
        return ApplicationSetting::enabled('results') && $user->hasPermission('publication');
    }
}
