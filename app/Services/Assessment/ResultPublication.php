<?php

namespace App\Services\Assessment;

use App\Enums\PeriodStatus;
use App\Enums\PublicationApprovalPolicy;
use App\Enums\ResultStatus;
use App\Enums\ResultValidity;
use App\Models\AggregateResult;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\InstrumentVersion;
use App\Models\PeriodEmployee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ResultPublication
{
    public function __construct(private PrivacyAggregation $aggregation) {}

    public function process(User $actor, int $periodId): void
    {
        DB::transaction(function () use ($actor, $periodId): void {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('process', [AggregateResult::class, $period]);
            $this->require($period->status === PeriodStatus::Closed && $period->ends_at <= now(), 'Tutup periode sebelum pengolahan.');
            $this->require(! AggregateResult::where('assessment_period_id', $period->id)->exists(), 'Snapshot periode sudah ada.');
            $this->transition($period, PeriodStatus::Processing, $actor);

            $rules = $period->instrumentRules()->with('version')->get()->keyBy(fn ($rule): string => $rule->position_id.':'.$rule->reviewer_category_id);
            $period->participants()->chunkById(100, function ($participants) use ($period, $rules): void {
                $ids = $participants->flatMap(fn (PeriodEmployee $participant): array => array_filter(array_column($participant->scoringConfiguration($period)['categories'], 'instrument_version_id')))->unique()->values()->all();
                $versions = InstrumentVersion::whereKey($ids)->get()->keyBy('id');
                $used = $versions->values();
                if ($participants->contains(fn (PeriodEmployee $participant): bool => $participant->frozen_configuration === null)) {
                    $used = $used->concat($rules->pluck('version'));
                }
                foreach ($used as $version) {
                    if ($version->frozen_at === null || $version->checksum !== $this->aggregation->checksum($version->definition)) {
                        throw new \DomainException('Checksum versi instrumen tidak cocok.');
                    }
                }
                foreach ($participants as $participant) {
                    /** @var PeriodEmployee $participant */
                    $result = $this->aggregation->generate($period, $participant, $rules, $versions);
                    AggregateResult::create([
                        ...$result,
                        'assessment_period_id' => $period->id,
                        'period_employee_id' => $participant->id,
                        'checksum' => $this->aggregation->checksum($result['report']),
                    ]);
                }
            });
            $period->forceFill(['processed_by' => $actor->id, 'processed_at' => now()])->save();
            $this->transition($period, PeriodStatus::Finalized, $actor);
        }, 3);
    }

    /** Counts from finalized snapshots, not a second scoring run or a preview of private answers. */
    public function publicationSummary(User $actor, int $periodId): array
    {
        $period = AssessmentPeriod::findOrFail($periodId);
        Gate::forUser($actor)->authorize('reviewPublication', [AggregateResult::class, $period]);
        $this->require($period->status === PeriodStatus::Finalized, 'Hasil belum siap ditinjau untuk publikasi.');
        $counts = array_fill_keys(array_column(ResultStatus::cases(), 'value'), 0);
        $unknown = 0;
        foreach (AggregateResult::where('assessment_period_id', $period->id)->select(['id', 'report'])->lazyById(200) as $result) {
            $status = $result->report['overall']['status'] ?? null;
            if (is_string($status) && array_key_exists($status, $counts)) {
                $counts[$status]++;
            } else {
                $unknown++;
            }
        }

        return [
            'participants' => $period->participants()->count(),
            'snapshots' => array_sum($counts) + $unknown,
            'counts' => $counts,
            'unknown' => $unknown,
        ];
    }

    public function publish(User $actor, int $periodId): void
    {
        DB::transaction(function () use ($actor, $periodId): void {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('publish', [AggregateResult::class, $period]);
            $this->require($period->result_validity === ResultValidity::Normal, 'Hasil ditahan atau digantikan.');
            $this->require($period->status === PeriodStatus::Finalized && $period->published_at === null, 'Hasil belum siap atau sudah dipublikasikan.');
            $this->require($period->approval_return_reason === null, 'Hasil masih menunggu klarifikasi dan harus diajukan kembali.');
            $this->require($period->publish_not_before === null || $period->publish_not_before <= now(), 'Waktu publikasi belum tiba.');
            $this->require(AggregateResult::where('assessment_period_id', $period->id)->count() === $period->participants()->count(), 'Snapshot periode belum lengkap.');

            $source = app(ResultCorrection::class)->validateReplacement($period, $actor);
            $period->forceFill(['published_at' => now(), 'published_by' => $actor->id])->save();
            $this->transition($period, PeriodStatus::Published, $actor);
            if ($source !== null) {
                app(ResultCorrection::class)->complete($source, $period, $actor);
            }
            AuditEntry::record('publication.approved', $period, $actor, [
                'policy' => $period->publication_policy->value,
                'processed_by' => $period->processed_by,
                'submitted_by' => $period->approval_submitted_by,
            ]);
        }, 3);
    }

    public function returnForClarification(User $actor, int $periodId, string $reason): void
    {
        DB::transaction(function () use ($actor, $periodId, $reason): void {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('publish', [AggregateResult::class, $period]);
            $this->require($period->result_validity === ResultValidity::Normal && $period->status === PeriodStatus::Finalized && $period->published_at === null
                && $period->publication_policy === PublicationApprovalPolicy::MakerChecker
                && $period->approval_return_reason === null, 'Hasil tidak dapat dikembalikan.');
            $reason = $this->validatedReason($reason);
            $period->forceFill(['approval_return_reason' => $reason])->save();
            AuditEntry::record('publication.returned', $period, $actor, ['reason' => $reason]);
        }, 3);
    }

    public function resubmit(User $actor, int $periodId, string $reason): void
    {
        DB::transaction(function () use ($actor, $periodId, $reason): void {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('process', [AggregateResult::class, $period]);
            $this->require($period->result_validity === ResultValidity::Normal && $period->status === PeriodStatus::Finalized && $period->published_at === null
                && $period->publication_policy === PublicationApprovalPolicy::MakerChecker
                && $period->processed_by !== null && $period->approval_return_reason !== null, 'Tidak ada klarifikasi yang dapat diajukan kembali.');
            $reason = $this->validatedReason($reason);
            $period->forceFill(['approval_return_reason' => null, 'approval_submitted_by' => $actor->id])->save();
            AuditEntry::record('publication.resubmitted', $period, $actor, ['reason' => $reason]);
        }, 3);
    }

    private function validatedReason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Alasan wajib diisi, maksimal 500 karakter.']);
        }

        return $reason;
    }

    private function transition(AssessmentPeriod $period, PeriodStatus $status, User $actor): void
    {
        $before = $period->status;
        $period->forceFill(['status' => $status])->save();
        AuditEntry::record('period.transitioned', $period, $actor, ['from' => $before->value, 'to' => $status->value]);
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['period' => $message]);
        }
    }
}
