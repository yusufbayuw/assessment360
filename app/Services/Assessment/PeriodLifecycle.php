<?php

namespace App\Services\Assessment;

use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Models\AggregateResult;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentResponse;
use App\Models\AuditEntry;
use App\Models\InstrumentBuilderDraft;
use App\Models\InstrumentVersion;
use App\Models\OrganizationalUnit;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PeriodLifecycle
{
    public const array DEADLINE_REASONS = [
        'technical' => 'Gangguan teknis',
        'operational' => 'Kebutuhan operasional',
        'calendar' => 'Perubahan kalender',
    ];

    public function schedule(User $actor, int $periodId): AssessmentPeriod
    {
        return DB::transaction(function () use ($actor, $periodId): AssessmentPeriod {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('transition', $period);
            $this->require($period->status === PeriodStatus::Draft, 'Hanya periode draf yang dapat dijadwalkan.');
            $this->require($period->starts_at < $period->ends_at && $period->ends_at > now(), 'Tanggal mulai dan tenggat tidak valid.');
            $this->require($period->publish_not_before === null || $period->publish_not_before >= $period->ends_at, 'Tanggal publikasi harus setelah tenggat.');

            $policy = $this->freezeConfiguration($period);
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
            $this->require(array_key_exists($reason, self::DEADLINE_REASONS), 'Alasan perubahan diperlukan.');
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
                'reason_code' => $reason,
            ]);

            return $period;
        }, 3);
    }

    public function returnToDraft(User $actor, int $periodId, string $reason): AssessmentPeriod
    {
        return DB::transaction(function () use ($actor, $periodId, $reason): AssessmentPeriod {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('transition', $period);
            $this->require(array_key_exists($reason, self::DEADLINE_REASONS), 'Alasan perubahan diperlukan.');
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
                'reason_code' => $reason, 'pending_assignments_removed' => $removed, 'participant_snapshots_removed' => $participants,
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

    private function freezeConfiguration(AssessmentPeriod $period): array
    {
        $service = app(ParticipantPlans::class);
        $unitIds = array_values(array_unique(array_map('intval', $period->scope_unit_ids ?? [])));
        $employeeIds = array_values(array_unique(array_map('intval', $period->scope_employee_ids ?? [])));
        $this->require(OrganizationalUnit::whereKey($unitIds)->where('active', true)->count() === count($unitIds), 'Seluruh unit yang dipilih harus aktif.');
        $participants = $service->eligible($period)->with(['organizationalUnit', 'position'])->get();
        $this->require($participants->isNotEmpty() && collect($employeeIds)->diff($participants->modelKeys())->isEmpty(), 'Pilih pegawai dengan unit dan jabatan aktif untuk periode ini.');

        $plans = $period->participantPlans()->get()->keyBy('employee_id');
        $this->require($plans->keys()->diff($participants->modelKeys())->isEmpty(), 'Konfigurasi peserta di luar cakupan masih ada. Hapus override yang tidak digunakan.');
        $default = ['engine' => 1, 'missing_policy' => 'strict', 'categories' => []];
        if ($participants->contains(fn ($employee): bool => ! $plans->has($employee->id))) {
            $this->require($period->scoring_policy_id !== null, 'Lengkapi konfigurasi seluruh peserta atau pilih templat default.');
            $default = ScoringConfiguration::snapshot($period->scoringPolicy()->lockForUpdate()->firstOrFail());
        }
        $rules = $period->instrumentRules()->get()->keyBy(fn ($rule): string => $rule->position_id.':'.$rule->reviewer_category_id);
        $configurations = [];
        $versionIds = [];
        foreach ($participants as $employee) {
            $plan = $plans->get($employee->id);
            $configuration = $plan === null ? $default : $service->snapshot($plan->configuration);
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
        $versions = InstrumentVersion::whereKey($versionIds)->orderBy('id')->lockForUpdate()->get();
        $this->require($versions->count() === count($versionIds), 'Versi instrumen tidak ditemukan.');
        foreach ($versions as $version) {
            $this->require(InstrumentBuilderDraft::where('instrument_version_id', $version->id)->lockForUpdate()->first() === null, 'Selesaikan atau batalkan draf penyusun instrumen sebelum menjadwalkan periode.');
            InstrumentDefinition::validate($version->definition);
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
