<?php

namespace App\Services\Assessment;

use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

final class AssignmentReadiness
{
    public const array STATUSES = [
        'shortfall' => 'Kurang penugasan aktif',
        'closed_shortfall' => 'Minimum pengiriman belum tercapai',
        'waiting' => 'Menunggu penyelesaian',
        'complete' => 'Minimum pengiriman tercapai',
    ];

    public static function allowed(?User $actor): bool
    {
        return $actor !== null && (Gate::forUser($actor)->allows('viewAny', AssessmentAssignment::class) || CompletionMonitoring::allowed($actor));
    }

    /** Planning counts only. Never open a draft, response, or recipient identity. */
    public function rows(User $actor, AssessmentPeriod $period): Collection
    {
        abort_unless(self::allowed($actor), 403);
        abort_unless(AssessmentPeriod::visibleTo($actor)->whereKey($period->id)->exists(), 404);
        abort_unless($period->status !== PeriodStatus::Draft, 422);
        $active = in_array($period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && now() < $period->ends_at;
        $counts = AssessmentAssignment::query()->visibleTo($actor)->where('assessment_assignments.assessment_period_id', $period->id)
            ->join('reviewer_accounts', 'reviewer_accounts.id', '=', 'assessment_assignments.reviewer_account_id')
            ->selectRaw('period_employee_id, reviewer_category_id, count(*) as assigned')
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as submitted', [AssignmentStatus::Completed->value])
            ->selectRaw('sum(case when status != ? and reviewer_accounts.revoked_at is null and (reviewer_accounts.expires_at is null or reviewer_accounts.expires_at > ?) then 1 else 0 end) as reachable', [AssignmentStatus::Completed->value, now()])
            ->groupBy('period_employee_id', 'reviewer_category_id')->get()
            ->keyBy(fn ($row): string => $row->period_employee_id.':'.$row->reviewer_category_id);
        $rows = collect();
        foreach ($actor->limitParticipantUnits($period->participants()->getQuery())->lazyById(250) as $person) {
            foreach ($person->scoringConfiguration($period)['categories'] as $categoryId => $category) {
                if ($category['weight'] <= 0 && ! isset($category['relationship_policy'])) {
                    continue;
                }
                $key = $person->id.':'.$categoryId;
                $count = $counts->get($key);
                $minimum = CategoryPrivacy::effectiveMinimum($category);
                $submitted = (int) ($count?->submitted ?? 0);
                $assigned = (int) ($count?->assigned ?? 0);
                $reachable = $active ? (int) ($count?->reachable ?? 0) : 0;
                $target = $category['relationship_policy']['target'] ?? null;
                $rows->put($key, [
                    'target' => $target, 'maximum' => $category['relationship_policy']['maximum'] ?? null,
                    'target_gap' => $target === null ? null : max(0, $target - $submitted - $reachable),
                    'participant_id' => $person->id, 'period_id' => $period->id, 'category_id' => (int) $categoryId,
                    'participant' => $person->identity_snapshot['name'], 'unit' => $person->identity_snapshot['unit'],
                    'category' => $category['name'], 'minimum' => $minimum, 'assigned' => $assigned,
                    'submitted' => $submitted, 'reachable' => $reachable,
                    'unavailable' => max(0, $assigned - $submitted - $reachable),
                    'gap' => max(0, $minimum - $submitted - $reachable),
                    'status' => $submitted >= $minimum ? 'complete' : (! $active ? 'closed_shortfall' : ($submitted + $reachable < $minimum ? 'shortfall' : 'waiting')),
                ]);
            }
        }

        return $rows->sortBy([['gap', 'desc'], ['participant', 'asc'], ['category', 'asc']]);
    }

    public function summary(Collection $rows): array
    {
        $shortfall = $rows->whereIn('status', ['shortfall', 'closed_shortfall']);

        return [
            'cohorts' => $rows->count(),
            'shortfall' => $shortfall->count(),
            'people' => $shortfall->pluck('participant_id')->unique()->count(),
            'missing' => (int) $shortfall->sum('gap'),
            'waiting' => $rows->where('status', 'waiting')->count(),
            'complete' => $rows->where('status', 'complete')->count(),
        ];
    }
}
