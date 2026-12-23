<?php

namespace App\Services\Assessment;

use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\Employee;
use App\Models\OrganizationalUnit;
use App\Models\ScoringPolicy;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ParticipantPlans
{
    public function unitIds(AssessmentPeriod $period): array
    {
        $ids = array_values(array_unique(array_map('intval', $period->scope_unit_ids ?? [])));
        if (! $period->include_subunits || $ids === []) {
            return $ids;
        }
        $children = OrganizationalUnit::where('active', true)->get(['id', 'parent_id'])->groupBy('parent_id');
        $seen = array_fill_keys($ids, true);
        for ($index = 0; $index < count($ids); $index++) {
            foreach ($children->get($ids[$index], collect()) as $child) {
                if (! isset($seen[$child->id])) {
                    $seen[$child->id] = true;
                    $ids[] = $child->id;
                }
            }
        }

        return $ids;
    }

    public function eligible(AssessmentPeriod $period): Builder
    {
        $units = $this->unitIds($period);

        return Employee::query()->where('active', true)
            ->whereHas('organizationalUnit', fn (Builder $query) => $query->where('active', true))
            ->whereHas('position', fn (Builder $query) => $query->where('active', true))
            ->where(fn (Builder $query) => $query->whereIn('organizational_unit_id', $units)
                ->orWhereIn('id', $period->scope_employee_ids ?? []));
    }

    public function template(User $actor, int $id): array
    {
        $policy = ScoringPolicy::findOrFail($id);
        Gate::forUser($actor)->authorize('view', $policy);

        return ['missing_policy' => $policy->missing_policy, 'categories' => $policy->categories];
    }

    public function save(User $actor, int $periodId, array $employeeIds, array $data, ?int $sourcePolicyId = null): int
    {
        return DB::transaction(function () use ($actor, $periodId, $employeeIds, $data, $sourcePolicyId): int {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('update', $period);
            $ids = Validator::make(['employees' => $employeeIds], [
                'employees' => ['required', 'array', 'min:1', 'max:5000'],
                'employees.*' => ['required', 'integer', 'distinct', 'min:1'],
            ])->validate()['employees'];
            if ($this->eligible($period)->whereKey($ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['employees' => 'Semua pegawai harus aktif dan termasuk cakupan periode.']);
            }
            if ($sourcePolicyId !== null) {
                $this->template($actor, $sourcePolicyId);
            }
            $configuration = $this->normalize($data);
            $timestamp = now();
            foreach (array_chunk($ids, 200) as $chunk) {
                $rows = array_map(fn ($id): array => [
                    'assessment_period_id' => $period->id,
                    'employee_id' => $id,
                    'configuration' => json_encode($configuration, JSON_THROW_ON_ERROR),
                    'source_policy_id' => $sourcePolicyId,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ], $chunk);
                DB::table('participant_plans')->upsert($rows, ['assessment_period_id', 'employee_id'], ['configuration', 'source_policy_id', 'updated_at']);
            }
            AuditEntry::record('period.participant_configuration_saved', $period, $actor, ['count' => count($ids), 'template_id' => $sourcePolicyId, 'policy' => json_encode($configuration, JSON_THROW_ON_ERROR)]);

            return count($ids);
        }, 3);
    }

    public function reset(User $actor, int $periodId, array $employeeIds): int
    {
        return DB::transaction(function () use ($actor, $periodId, $employeeIds): int {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('update', $period);
            $count = $period->participantPlans()->whereIn('employee_id', $employeeIds)->delete();
            AuditEntry::record('period.participant_configuration_reset', $period, $actor, ['count' => $count]);

            return $count;
        }, 3);
    }

    public function snapshot(array $data, bool $lock = true): array
    {
        return ScoringConfiguration::snapshot(new ScoringPolicy([
            'missing_policy' => $data['missing_policy'] ?? null,
            'categories' => $data['categories'] ?? [],
        ]), $lock);
    }

    private function normalize(array $data): array
    {
        $snapshot = $this->snapshot($data);
        $categories = [];
        foreach ($snapshot['categories'] as $id => $item) {
            $categories[] = [
                'reviewer_category_id' => (int) $id,
                'weight' => $item['weight'],
                'minimum' => $item['minimum'],
                'instrument_version_id' => $item['instrument_version_id'] ?? null,
                ...array_intersect_key($item, array_flip(['anonymous', 'relationship_policy'])),
            ];
        }

        return ['missing_policy' => $snapshot['missing_policy'], 'categories' => $categories];
    }
}
