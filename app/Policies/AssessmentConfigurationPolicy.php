<?php

namespace App\Policies;

use App\Enums\PeriodStatus;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\InstrumentVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AssessmentConfigurationPolicy
{
    public function viewAny(User $user): bool
    {
        return ApplicationSetting::enabled('configuration') && $user->hasPermission('configuration');
    }

    public function view(User $user, Model $record): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Model $record): bool
    {
        return $this->viewAny($user) && match (true) {
            $record instanceof AssessmentPeriod => $record->status === PeriodStatus::Draft,
            $record instanceof InstrumentVersion => $record->frozen_at === null,
            default => true,
        };
    }

    public function transition(User $user, AssessmentPeriod $period): bool
    {
        return $this->viewAny($user);
    }
}
