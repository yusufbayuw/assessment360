<?php

namespace App\Policies;

use App\Enums\PeriodStatus;
use App\Enums\PublicationApprovalPolicy;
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
        return $this->viewAny($user) && ($user->scope_unit_id === null || in_array((int) $result->participant->organizational_unit_id, $user->unitScopeIds(), true)) && in_array($result->period->status, [PeriodStatus::Published, PeriodStatus::Archived], true);
    }

    public function process(User $user, AssessmentPeriod $period): bool
    {
        return ApplicationSetting::enabled('results') && $user->hasPermission('results.process');
    }

    public function reviewPublication(User $user, AssessmentPeriod $period): bool
    {
        return ApplicationSetting::enabled('results') && $user->hasPermission('publication');
    }

    public function publish(User $user, AssessmentPeriod $period): bool
    {
        return $this->reviewPublication($user, $period)
            && ($period->publication_policy === PublicationApprovalPolicy::Direct
                || ($period->processed_by !== null && (int) $period->processed_by !== (int) $user->id
                    && (int) $period->approval_submitted_by !== (int) $user->id));
    }
}
