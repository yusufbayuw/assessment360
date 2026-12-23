<?php

namespace App\Services\Assessment;

use App\Enums\AssignmentStatus;
use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\ReviewerAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class CompletionMonitoring
{
    public static function allowed(?User $user): bool
    {
        return ApplicationSetting::enabled('monitoring') && ($user?->hasPermission('monitoring') ?? false);
    }

    public function summary(User $actor, AssessmentPeriod $period): array
    {
        abort_unless(self::allowed($actor), 403);
        $base = $this->assignments($actor, $period);
        $counts = (clone $base)->selectRaw('status, count(*) as count')->groupBy('status')->pluck('count', 'status');
        $completeStatus = AssignmentStatus::Completed->value;
        $total = (int) $counts->sum();
        $complete = (int) ($counts[$completeStatus] ?? 0);
        $scopedParticipants = $actor->limitParticipantUnits($period->participants()->getQuery());
        $participants = (clone $scopedParticipants)->count();
        $categories = $period->frozenCategories($actor);
        $units = $scopedParticipants->get(['id', 'organizational_unit_id', 'identity_snapshot', 'frozen_configuration'])->groupBy('organizational_unit_id');
        $byUnit = (clone $base)->join('period_employees', 'period_employees.id', '=', 'assessment_assignments.period_employee_id')
            ->selectRaw('period_employees.organizational_unit_id, assessment_assignments.status, count(*) as count')
            ->groupBy('period_employees.organizational_unit_id', 'assessment_assignments.status')->get()->groupBy('organizational_unit_id');
        $byCategory = (clone $base)->selectRaw('reviewer_category_id, status, count(*) as count')
            ->groupBy('reviewer_category_id', 'status')->get()->groupBy('reviewer_category_id');
        $completeByTeam = (clone $base)->where('status', $completeStatus)
            ->selectRaw('period_employee_id, reviewer_category_id, count(*) as count')->groupBy('period_employee_id', 'reviewer_category_id')->get();
        $insufficient = 0;
        $completed = $completeByTeam->keyBy(fn ($row): string => $row->period_employee_id.':'.$row->reviewer_category_id);
        foreach ($units->flatten(1) as $participant) {
            foreach ($participant->scoringConfiguration($period)['categories'] as $id => $category) {
                if ($category['weight'] > 0 && ($completed->get($participant->id.':'.$id)?->count ?? 0) < CategoryPrivacy::effectiveMinimum($category)) {
                    $insufficient++;
                }
            }
        }

        return [
            'participants' => $participants,
            'reviewers' => $actor->scope_unit_id === null ? ReviewerAccount::where('assessment_period_id', $period->id)->count() : (clone $base)->distinct()->count('reviewer_account_id'),
            'assignments' => $total,
            'complete' => $complete,
            'incomplete' => $total - $complete,
            'percentage' => $total > 0 ? round(100 * $complete / $total, 1) : 0,
            'below_threshold' => $insufficient,
            'remaining_minutes' => max(0, (int) ceil(now()->diffInMinutes($period->ends_at, false))),
            'units' => $units->map(fn ($items, $id): array => [
                'name' => $items->first()->identity_snapshot['unit'],
                'total' => (int) $byUnit->get($id, collect())->sum('count'),
                'complete' => (int) $byUnit->get($id, collect())->filter(fn (AssessmentAssignment $row): bool => $row->status === AssignmentStatus::Completed)->sum('count'),
            ])->values()->all(),
            'categories' => collect($categories)->map(fn (array $item, $id): array => [
                'name' => $item['name'],
                'total' => (int) $byCategory->get($id, collect())->sum('count'),
                'complete' => (int) $byCategory->get($id, collect())->filter(fn (AssessmentAssignment $row): bool => $row->status === AssignmentStatus::Completed)->sum('count'),
            ])->values()->all(),
        ];
    }

    public function assignments(User $actor, AssessmentPeriod $period): Builder
    {
        abort_unless(self::allowed($actor), 403);

        abort_unless(AssessmentPeriod::visibleTo($actor)->whereKey($period->id)->exists(), 404);

        return AssessmentAssignment::where('assessment_assignments.assessment_period_id', $period->id)->visibleTo($actor);
    }
}
