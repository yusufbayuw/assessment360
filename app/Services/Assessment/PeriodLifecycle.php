<?php

namespace App\Services\Assessment;

use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentResponse;
use App\Models\AuditEntry;
use App\Models\Employee;
use App\Models\InstrumentBuilderDraft;
use App\Models\InstrumentVersion;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\ReviewerCategory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PeriodLifecycle
{
    /** Copy editable preparation only; the new period always requires review and scheduling. */
    public function duplicate(User $actor, int $sourceId, array $details): array
    {
        Gate::forUser($actor)->authorize('create', AssessmentPeriod::class);
        $data = Validator::make($details, [
            'name' => ['required', 'string', 'max:255', 'unique:assessment_periods,name'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ])->validate();

        return DB::transaction(function () use ($actor, $sourceId, $data): array {
            $source = AssessmentPeriod::lockForUpdate()->findOrFail($sourceId);
            Gate::forUser($actor)->authorize('view', $source);
            Gate::forUser($actor)->authorize('create', AssessmentPeriod::class);
            $start = CarbonImmutable::parse($data['starts_at'], 'UTC')->utc();
            $end = CarbonImmutable::parse($data['ends_at'], 'UTC')->utc();
            $this->require($end > $start && $end > now(), 'Tanggal mulai dan tenggat baru tidak valid.');
            $year = $start->timezone(ApplicationSetting::current()->timezone)->year;
            $this->require($year >= 2000 && $year <= 2200, 'Tahun periode harus antara 2000 dan 2200.');
            $unitIds = OrganizationalUnit::whereKey($source->scope_unit_ids ?? [])->where('active', true)->orderBy('id')->pluck('id')->all();
            $employeeIds = Employee::whereKey($source->scope_employee_ids ?? [])->where('active', true)
                ->whereHas('organizationalUnit', fn ($query) => $query->where('active', true))
                ->whereHas('position', fn ($query) => $query->where('active', true))->orderBy('id')->pluck('id')->all();
            $period = AssessmentPeriod::create([
                'name' => $data['name'], 'description' => $source->description, 'year' => $year,
                'starts_at' => $start, 'ends_at' => $end, 'publish_not_before' => null,
                'scope_unit_ids' => $unitIds, 'scope_employee_ids' => $employeeIds,
                'include_subunits' => $source->include_subunits, 'scoring_policy_id' => $source->scoring_policy_id,
                'result_interpretation_policy' => $source->result_interpretation_policy,
                'employee_portal_policy' => $source->employee_portal_policy,
            ]);
            $rules = $source->instrumentRules()->get();
            $positions = Position::whereKey($rules->pluck('position_id'))->where('active', true)->pluck('id')->flip();
            $categories = ReviewerCategory::whereKey($rules->pluck('reviewer_category_id'))->where('active', true)->pluck('id')->flip();
            $copiedRules = $rules->filter(fn ($rule): bool => $positions->has($rule->position_id) && $categories->has($rule->reviewer_category_id));
            $period->instrumentRules()->createMany($copiedRules->map(fn ($rule): array => $rule->only(['position_id', 'reviewer_category_id', 'instrument_version_id']))->all());
            $eligible = app(ParticipantPlans::class)->eligible($period)->pluck('id')->flip();
            $copied = 0;
            $skippedPlans = 0;
            foreach ($source->participantPlans()->lazyById(200) as $plan) {
                if (! $eligible->has($plan->employee_id)) {
                    $skippedPlans++;

                    continue;
                }
                $period->participantPlans()->create($plan->only(['employee_id', 'source_policy_id', 'configuration']));
                $copied++;
            }
            $summary = [
                'skipped_units' => count($source->scope_unit_ids ?? []) - count($unitIds),
                'skipped_employees' => count($source->scope_employee_ids ?? []) - count($employeeIds),
                'skipped_rules' => $rules->count() - $copiedRules->count(),
                'copied_plans' => $copied, 'skipped_plans' => $skippedPlans,
            ];
            AuditEntry::record('period.duplicated', $period, $actor, ['source_period_id' => $source->id, ...$summary]);

            return ['period' => $period, ...$summary];
        }, 3);
    }

    public function schedule(User $actor, int $periodId): AssessmentPeriod
    {
        return DB::transaction(function () use ($actor, $periodId): AssessmentPeriod {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('transition', $period);
            $this->validateSchedule($period);

            $policy = $this->freezeConfiguration($period);
            app(ResultCorrection::class)->validateReplacement($period);
            $period->forceFill(['frozen_scoring_policy' => $policy])->save();
            $this->transition($period, PeriodStatus::Scheduled, $actor);

            return $period;
        }, 3);
    }

    public function advance(int $periodId): void
    {
        DB::transaction(function () use ($periodId): void {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            $now = now();
            if (in_array($period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && $period->ends_at <= $now) {
                $this->transition($period, PeriodStatus::Closed);
            } elseif ($period->status === PeriodStatus::Scheduled && $period->starts_at <= $now) {
                $this->transition($period, PeriodStatus::Open);
            }
        }, 3);
    }

    public function advanceDuePeriods(): void
    {
        $now = now();
        AssessmentPeriod::query()->where(function ($due) use ($now): void {
            $due->where(function ($query) use ($now): void {
                $query->where('status', PeriodStatus::Scheduled->value)->where('starts_at', '<=', $now);
            })->orWhere(function ($query) use ($now): void {
                $query->where('status', PeriodStatus::Open->value)->where('ends_at', '<=', $now);
            });
        })->select('id')->chunkById(100, function ($periods): void {
            foreach ($periods as $period) {
                $this->advance($period->id);
            }
        });
    }

    public function changeDeadline(User $actor, int $periodId, CarbonInterface $deadline, string $reason): AssessmentPeriod
    {
        return DB::transaction(function () use ($actor, $periodId, $deadline, $reason): AssessmentPeriod {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('transition', $period);
            $reasonLabel = AdministrativeMasterData::reasonLabel('period', $reason);
            $this->require(in_array($period->status, [PeriodStatus::Scheduled, PeriodStatus::Open, PeriodStatus::Closed], true), 'Status periode tidak mengizinkan perpanjangan.');
            $this->require($deadline > now() && $deadline > $period->ends_at, 'Tenggat baru harus lebih lambat dari tenggat lama dan waktu saat ini.');

            $oldDeadline = $period->ends_at;
            $period->forceFill([
                'ends_at' => $deadline->toImmutable()->utc(),
                'publish_not_before' => $period->publish_not_before?->lessThan($deadline) ? $deadline->toImmutable()->utc() : $period->publish_not_before,
            ])->save();

            if ($period->status === PeriodStatus::Closed) {
                $this->transition($period, PeriodStatus::Open, $actor);
            }
            AuditEntry::record('period.deadline_extended', $period, $actor, [
                'old_deadline' => $oldDeadline->toIso8601String(),
                'new_deadline' => $deadline->toIso8601String(),
                'reason_code' => $reason, 'reason_label' => $reasonLabel,
            ]);

            return $period;
        }, 3);
    }

    public function returnToDraft(User $actor, int $periodId, string $reason): AssessmentPeriod
    {
        return DB::transaction(function () use ($actor, $periodId, $reason): AssessmentPeriod {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('transition', $period);
            $reasonLabel = AdministrativeMasterData::reasonLabel('period', $reason);
            $this->require(in_array($period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && $period->ends_at > now(),
                'Hanya periode terjadwal atau dibuka yang belum berakhir dapat dikembalikan ke draf.');
            $assignments = AssessmentAssignment::where('assessment_period_id', $period->id);
            $this->require(! (clone $assignments)->where(function ($query): void {
                $query->where('status', '!=', AssignmentStatus::Pending->value)->orWhere('revision', '!=', 0)->orWhereHas('draft');
            })->exists() && ! AssessmentResponse::where('assessment_period_id', $period->id)->exists()
                && ! AggregateResult::where('assessment_period_id', $period->id)->exists(),
                'Tidak dapat kembali ke draf: penilaian telah dimulai atau hasil telah tersedia.');
            // Period lock serializes all mapping and submission writes. Only
            // untouched pending assignments and their participant snapshots go.
            $removed = $assignments->delete();
            $participants = $period->participants()->delete();
            $period->forceFill(['frozen_scoring_policy' => null])->save();
            $this->transition($period, PeriodStatus::Draft, $actor);
            AuditEntry::record('period.returned_to_draft', $period, $actor, [
                'reason_code' => $reason, 'reason_label' => $reasonLabel, 'pending_assignments_removed' => $removed, 'participant_snapshots_removed' => $participants,
            ]);

            return $period;
        }, 3);
    }

    public function archive(User $actor, int $periodId): AssessmentPeriod
    {
        return DB::transaction(function () use ($actor, $periodId): AssessmentPeriod {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('transition', $period);
            $this->require($period->status === PeriodStatus::Published, 'Hanya periode yang sudah dipublikasikan dapat diarsipkan.');
            $this->transition($period, PeriodStatus::Archived, $actor);

            return $period;
        }, 3);
    }

    private function validateSchedule(AssessmentPeriod $period): void
    {
        ResultInterpretationPolicy::normalize($period->result_interpretation_policy);
        EmployeePortalPolicy::normalize($period->employee_portal_policy);
        $this->require($period->status === PeriodStatus::Draft, 'Hanya periode draf yang dapat dijadwalkan.');
        $this->require($period->starts_at < $period->ends_at && $period->ends_at > now(), 'Tanggal mulai dan tenggat tidak valid.');
        $this->require($period->publish_not_before === null || $period->publish_not_before >= $period->ends_at, 'Tanggal publikasi harus setelah tenggat.');
    }

    /**
     * Advisory checklist, using the same validation as scheduling, without freezing
     * anything or creating participant snapshots. A later schedule revalidates.
     */
    public function configurationReadiness(User $actor, AssessmentPeriod $period): array
    {
        Gate::forUser($actor)->authorize('transition', $period);
        $checks = [
            'dates' => 'Jadwal periode',
            'scope' => 'Cakupan peserta dan master data',
            'policy' => 'Pembobotan dan konfigurasi peserta',
            'instruments' => 'Instrumen dan versi yang digunakan',
        ];
        $passed = [];
        $message = null;
        try {
            $this->validateSchedule($period);
            $passed[] = 'dates';
            $this->prepareConfiguration($period, false, function (string $step) use (&$passed): void {
                $passed[] = $step;
            });
        } catch (ValidationException $exception) {
            $message = $exception->validator->errors()->first();
        }

        return ['checks' => $checks, 'passed' => $passed, 'message' => $message, 'ready' => $message === null];
    }

    private function freezeConfiguration(AssessmentPeriod $period): array
    {
        [$default, $participants, $configurations, $versions] = $this->prepareConfiguration($period, true);
        foreach ($versions as $version) {
            $version->freeze();
        }
        foreach ($participants as $employee) {
            $period->participants()->create([
                'employee_id' => $employee->id,
                'organizational_unit_id' => $employee->organizational_unit_id,
                'position_id' => $employee->position_id,
                'identity_snapshot' => [
                    'number' => $employee->employee_number,
                    'name' => $employee->full_name,
                    'unit' => $employee->organizationalUnit->name,
                    'position' => $employee->position->name,
                    'supervisor_id' => $employee->supervisor_id,
                    'position_parent_id' => $employee->position->parent_id,
                    'unit_parent_id' => $employee->organizationalUnit->parent_id,
                ],
                'frozen_configuration' => $configurations[$employee->id],
            ]);
        }

        return $default;
    }

    private function prepareConfiguration(AssessmentPeriod $period, bool $lock, ?callable $checked = null): array
    {
        $service = app(ParticipantPlans::class);
        $unitIds = array_values(array_unique(array_map('intval', $period->scope_unit_ids ?? [])));
        $employeeIds = array_values(array_unique(array_map('intval', $period->scope_employee_ids ?? [])));
        $this->require(OrganizationalUnit::whereKey($unitIds)->where('active', true)->count() === count($unitIds), 'Seluruh unit yang dipilih harus aktif.');
        $participants = $service->eligible($period)->with(['organizationalUnit', 'position'])->get();
        $this->require($participants->isNotEmpty() && collect($employeeIds)->diff($participants->modelKeys())->isEmpty(), 'Pilih pegawai dengan unit dan jabatan aktif untuk periode ini.');
        $checked && $checked('scope');

        $plans = $period->participantPlans()->get()->keyBy('employee_id');
        $this->require($plans->keys()->diff($participants->modelKeys())->isEmpty(), 'Konfigurasi peserta di luar cakupan masih ada. Hapus override yang tidak digunakan.');
        $default = ['engine' => 1, 'missing_policy' => 'strict', 'categories' => []];
        if ($participants->contains(fn ($employee): bool => ! $plans->has($employee->id))) {
            $this->require($period->scoring_policy_id !== null, 'Lengkapi konfigurasi seluruh peserta atau pilih templat default.');
            $default = ScoringConfiguration::snapshot($period->scoringPolicy()->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail(), $lock);
        }
        $rules = $period->instrumentRules()->get()->keyBy(fn ($rule): string => $rule->position_id.':'.$rule->reviewer_category_id);
        $configurations = [];
        $versionIds = [];
        foreach ($participants as $employee) {
            $plan = $plans->get($employee->id);
            $configuration = $plan === null ? $default : $service->snapshot($plan->configuration, $lock);
            $configurations[$employee->id] = $configuration;
        }
        $checked && $checked('policy');
        foreach ($participants as $employee) {
            $configuration = $configurations[$employee->id];
            foreach ($configuration['categories'] as $id => &$category) {
                $versionId = $category['instrument_version_id'] ?? $rules->get($employee->position_id.':'.$id)?->instrument_version_id;
                $this->require($category['weight'] <= 0 || $versionId !== null, 'Instrumen untuk '.$employee->full_name.' / '.$category['name'].' belum tersedia.');
                if ($versionId !== null) {
                    $category['instrument_version_id'] = (int) $versionId;
                    $versionIds[] = (int) $versionId;
                }
            }
            unset($category);
            $configurations[$employee->id] = $configuration;
        }
        $versionIds = array_values(array_unique($versionIds));
        $versions = InstrumentVersion::whereKey($versionIds)->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        $this->require($versions->count() === count($versionIds), 'Versi instrumen tidak ditemukan.');
        foreach ($versions as $version) {
            $this->require(InstrumentBuilderDraft::where('instrument_version_id', $version->id)->when($lock, fn ($query) => $query->lockForUpdate())->first() === null, 'Selesaikan atau batalkan draf penyusun instrumen sebelum menjadwalkan periode.');
            InstrumentDefinition::validate($version->definition);
        }
        $checked && $checked('instruments');

        return [$default, $participants, $configurations, $versions];
    }

    private function transition(AssessmentPeriod $period, PeriodStatus $status, ?User $actor = null): void
    {
        $from = $period->status;
        $period->forceFill(['status' => $status])->save();
        AuditEntry::record('period.transitioned', $period, $actor, ['from' => $from->value, 'to' => $status->value]);
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['period' => $message]);
        }
    }
}
