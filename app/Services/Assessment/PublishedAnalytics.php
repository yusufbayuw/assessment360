<?php

namespace App\Services\Assessment;

use App\Enums\PeriodStatus;
use App\Enums\ResultStatus;
use App\Models\AggregateResult;
use App\Models\AssessmentPeriod;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class PublishedAnalytics
{
    public function historical(User $actor, AggregateResult $result): Collection
    {
        Gate::forUser($actor)->authorize('view', $result);
        if ($result->report['overall']['status'] !== ResultStatus::Valid->value) {
            return collect();
        }

        return AggregateResult::published()->visibleTo($actor)->with('period')
            ->where('comparability_key', $result->comparability_key)
            ->whereHas('participant', fn ($query) => $query->where('employee_id', $result->participant->employee_id))
            ->whereHas('period', fn ($query) => $query->where('starts_at', '<', $result->period->starts_at))
            ->get()->filter(fn (AggregateResult $other): bool => $other->report['overall']['status'] === ResultStatus::Valid->value)
            ->sortByDesc(fn (AggregateResult $other) => $other->period->starts_at)->take(10)->values();
    }

    public function unitSummaries(User $actor, AssessmentPeriod $period): Collection
    {
        Gate::forUser($actor)->authorize('viewAny', AggregateResult::class);
        $period = AssessmentPeriod::visibleTo($actor)->whereKey($period->id)->firstOrFail();
        abort_unless(in_array($period->status, [PeriodStatus::Published, PeriodStatus::Archived], true), 404);

        $groups = AggregateResult::published()->visibleTo($actor)->where('assessment_period_id', $period->id)
            ->with('participant')->get()->groupBy('participant.organizational_unit_id');

        $minimum = max(ResultInterpretationPolicy::MINIMUM_UNIT_SIZE, ResultInterpretationPolicy::settings($period->result_interpretation_policy)['unit_minimum']);

        return $groups->map(function (Collection $group) use ($minimum): array {
            $included = $group->count() >= $minimum && $group->pluck('comparability_key')->unique()->count() === 1
                && $group->every(fn (AggregateResult $item): bool => $item->report['overall']['status'] === ResultStatus::Valid->value);

            return [
                'unit' => $group->first()->participant->identity_snapshot['unit'],
                'status' => $included ? ResultStatus::Valid->value : ResultStatus::Suppressed->value,
                'score' => $included ? round($group->avg(fn (AggregateResult $item): float => $item->report['overall']['score']), 2) : null,
            ];
        })->sortBy('unit')->values();
    }
}
