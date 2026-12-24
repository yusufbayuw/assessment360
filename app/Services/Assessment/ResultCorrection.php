<?php

namespace App\Services\Assessment;

use App\Enums\PeriodStatus;
use App\Enums\ResultValidity;
use App\Models\AggregateResult;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ResultCorrection
{
    public static function canRequest(User $actor, AssessmentPeriod $period): bool
    {
        return Gate::forUser($actor)->allows('process', [AggregateResult::class, $period])
            && $period->result_validity === ResultValidity::Normal
            && in_array($period->status, [PeriodStatus::Finalized, PeriodStatus::Published, PeriodStatus::Archived], true);
    }

    public static function canDecide(User $actor, AssessmentPeriod $period): bool
    {
        return Gate::forUser($actor)->allows('reviewPublication', [AggregateResult::class, $period])
            && $period->correction_requested_by !== null && (int) $period->correction_requested_by !== (int) $actor->id;
    }

    public function request(User $actor, int $periodId, string $reason): void
    {
        DB::transaction(function () use ($actor, $periodId, $reason): void {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('process', [AggregateResult::class, $period]);
            $this->require(self::canRequest($actor, $period), 'Hasil tidak dapat ditahan.');
            $period->forceFill(['result_validity' => ResultValidity::Review, 'correction_requested_by' => $actor->id])->save();
            $this->expireExports($period);
            AuditEntry::record('correction.requested', $period, $actor, ['reason' => $this->reason($reason)]);
        }, 3);
    }

    public function restore(User $actor, int $periodId, string $reason): void
    {
        DB::transaction(function () use ($actor, $periodId, $reason): void {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            abort_unless(self::canDecide($actor, $period), 403);
            $this->require($period->result_validity === ResultValidity::Review, 'Batalkan hubungan pengganti terlebih dahulu.');
            $period->forceFill(['result_validity' => ResultValidity::Normal, 'correction_requested_by' => null])->save();
            AuditEntry::record('correction.restored', $period, $actor, ['reason' => $this->reason($reason)]);
        }, 3);
    }

    public function approve(User $actor, int $periodId, int $replacementId, string $reason): void
    {
        DB::transaction(function () use ($actor, $periodId, $replacementId, $reason): void {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            abort_unless(self::canDecide($actor, $period), 403);
            $this->require($period->result_validity === ResultValidity::Review && $periodId !== $replacementId, 'Periode tidak dapat diganti.');
            $replacement = AssessmentPeriod::lockForUpdate()->findOrFail($replacementId);
            $this->require($replacement->status === PeriodStatus::Draft && $replacement->result_validity === ResultValidity::Normal
                && ! AssessmentPeriod::where('replacement_period_id', $replacementId)->exists()
                && AuditEntry::where('event', 'period.duplicated')->where('subject_type', 'AssessmentPeriod')
                    ->where('subject_id', $replacementId)->where('context->source_period_id', $periodId)->exists(),
                'Pilih draf yang diduplikasi dari periode ini dan belum terhubung.');
            $period->forceFill(['result_validity' => ResultValidity::ReplacementPending, 'replacement_period_id' => $replacementId])->save();
            AuditEntry::record('correction.approved', $period, $actor, ['reason' => $this->reason($reason), 'replacement_period_id' => $replacementId]);
        }, 3);
    }

    /** Unlink only a still-editable draft, not a collected or published assessment. */
    public function unlink(User $actor, int $periodId, string $reason): void
    {
        DB::transaction(function () use ($actor, $periodId, $reason): void {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            abort_unless(self::canDecide($actor, $period), 403);
            $this->require($period->result_validity === ResultValidity::ReplacementPending, 'Tidak ada pengganti aktif.');
            $replacement = AssessmentPeriod::lockForUpdate()->findOrFail($period->replacement_period_id);
            $this->require($replacement->status === PeriodStatus::Draft, 'Hanya draf pengganti yang dapat dilepas.');
            AuditEntry::record('correction.replacement_unlinked', $period, $actor, ['reason' => $this->reason($reason), 'replacement_period_id' => $replacement->id]);
            $period->forceFill(['result_validity' => ResultValidity::Review, 'replacement_period_id' => null])->save();
        }, 3);
    }

    /** Called inside the existing schedule/publish transaction after freezing the participants. */
    public function validateReplacement(AssessmentPeriod $replacement, ?User $checker = null): ?AssessmentPeriod
    {
        $source = AssessmentPeriod::where('replacement_period_id', $replacement->id)->lockForUpdate()->first();
        if ($source === null) {
            return null;
        }
        $this->require($source->result_validity === ResultValidity::ReplacementPending, 'Hubungan pengganti tidak berlaku.');
        if ($checker !== null) {
            abort_unless(self::canDecide($checker, $source), 403);
        }
        $roster = fn (AssessmentPeriod $period): array => $period->participants()->orderBy('employee_id')->get(['employee_id', 'organizational_unit_id'])->map(fn ($person): array => [(int) $person->employee_id, (int) $person->organizational_unit_id])->all();
        $this->require($roster($source) === $roster($replacement), 'Cakupan pegawai dan unit pengganti harus sama dengan snapshot asal.');

        return $source;
    }

    public function complete(AssessmentPeriod $source, AssessmentPeriod $replacement, User $actor): void
    {
        $source->forceFill(['result_validity' => ResultValidity::Superseded])->save();
        AuditEntry::record('correction.superseded', $source, $actor, ['replacement_period_id' => $replacement->id]);
    }

    private function expireExports(AssessmentPeriod $period): void
    {
        ReportExport::where('expires_at', '>', now())->where(function ($query) use ($period): void {
            $query->where(fn ($q) => $q->whereIn('type', ['unit', 'period', 'aggregates'])->where('parameters->period_id', $period->id))
                ->orWhere(fn ($q) => $q->where('type', 'individual')->whereIn('parameters->result_id', AggregateResult::where('assessment_period_id', $period->id)->select('id')));
        })->update(['expires_at' => now()]);
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        $this->require($reason !== '' && mb_strlen($reason) <= 500, 'Alasan wajib diisi, maksimal 500 karakter.');

        return $reason;
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['reason' => $message]);
        }
    }
}
