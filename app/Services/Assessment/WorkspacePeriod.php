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
            ->orderByRaw('case when status = ? and starts_at <= ? and ends_at > ? then 0 when status = ? and ends_at > ? then 1 when status in (?, ?, ?) then 2 else 3 end', [
                PeriodStatus::Open->value, now(), now(), PeriodStatus::Scheduled->value, now(),
                PeriodStatus::Closed->value, PeriodStatus::Processing->value, PeriodStatus::Finalized->value,
            ])->orderByRaw('case when status = ? and ends_at > ? then starts_at end asc', [PeriodStatus::Scheduled->value, now()])
            ->latest('starts_at')->latest('id');
    }

    public static function issuable(): Builder
    {
        return self::operational()->whereIn('status', [PeriodStatus::Scheduled->value, PeriodStatus::Open->value])->where('ends_at', '>', now());
    }

    public static function published(): Builder
    {
        return AssessmentPeriod::query()->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value])->latest('starts_at')->latest('id');
    }
}
