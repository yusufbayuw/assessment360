<?php

namespace App\Services\Assessment;

use App\Enums\PeriodStatus;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\Employee;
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

            $policy = ScoringConfiguration::snapshot($period->scoringPolicy()->lockForUpdate()->firstOrFail());
            $this->freezeConfiguration($period, $policy);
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

    private function freezeConfiguration(AssessmentPeriod $period, array $policy): void
    {
        $unitIds = array_values(array_unique(array_map('intval', $period->scope_unit_ids)));
        $employeeIds = array_values(array_unique(array_map('intval', $period->scope_employee_ids)));
        $this->require(OrganizationalUnit::whereKey($unitIds)->where('active', true)->count() === count($unitIds), 'Seluruh unit yang dipilih harus aktif.');
        $participants = Employee::query()->with(['organizationalUnit', 'position'])
            ->where('active', true)->where(function ($query) use ($unitIds, $employeeIds): void {
                $query->whereIn('organizational_unit_id', $unitIds)->orWhereIn('id', $employeeIds);
            })->get();
        $this->require($participants->isNotEmpty() && collect($employeeIds)->diff($participants->modelKeys())->isEmpty(), 'Pilih pegawai aktif untuk periode ini.');

        $rules = $period->instrumentRules()->get();
        $positions = $participants->pluck('position_id')->unique();
        foreach ($rules as $rule) {
            $this->require($positions->contains($rule->position_id) && isset($policy['categories'][$rule->reviewer_category_id]), 'Aturan instrumen harus mengacu pada jabatan peserta dan kategori dalam kebijakan.');
        }

        $byPosition = $rules->groupBy('position_id');
        foreach ($positions as $positionId) {
            $categoryIds = $byPosition->get($positionId, collect())->pluck('reviewer_category_id');
            foreach ($policy['categories'] as $categoryId => $category) {
                $this->require($category['weight'] <= 0 || $categoryIds->contains($categoryId), 'Aturan instrumen diperlukan untuk setiap jabatan dan kategori berbobot.');
            }
        }

        $versions = InstrumentVersion::whereKey($rules->pluck('instrument_version_id')->unique()->all())->orderBy('id')->lockForUpdate()->get();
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
                ],
            ]);
        }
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
