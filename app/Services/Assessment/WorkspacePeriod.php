<?php

namespace App\Services\Assessment;

use App\Enums\PeriodStatus;
use App\Models\AssessmentPeriod;
use Illuminate\Database\Eloquent\Builder;

final class WorkspacePeriod
{
    public static function operational(): Builder
    {
        return AssessmentPeriod::query()->where('status', '!=', PeriodStatus::Draft->value)
            ->orderByRaw('case when status in (?, ?) and ends_at > ? then 0 when status in (?, ?) then 1 else 2 end', [
                PeriodStatus::Open->value, PeriodStatus::Scheduled->value, now(), PeriodStatus::Closed->value, PeriodStatus::Finalized->value,
            ])->latest('starts_at')->latest('id');
    }

    public static function published(): Builder
    {
        return AssessmentPeriod::query()->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value])->latest('starts_at')->latest('id');
    }
}
