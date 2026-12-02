<?php

namespace App\Services\Assessment;

use App\Enums\PeriodStatus;
use App\Models\AggregateResult;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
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
            Gate::forUser($actor)->authorize('publish', [AggregateResult::class, $period]);
            $this->require($period->status === PeriodStatus::Closed && $period->ends_at <= now(), 'Tutup periode sebelum pengolahan.');
            $this->require(! AggregateResult::where('assessment_period_id', $period->id)->exists(), 'Snapshot periode sudah ada.');
            $this->transition($period, PeriodStatus::Processing, $actor);

            $rules = $period->instrumentRules()->with('version')->get()->keyBy(fn ($rule): string => $rule->position_id.':'.$rule->reviewer_category_id);
            foreach ($rules as $rule) {
                if ($rule->version->frozen_at === null || $rule->version->checksum !== $this->aggregation->checksum($rule->version->definition)) {
                    throw new \DomainException('Checksum versi instrumen tidak cocok.');
                }
            }
            $period->participants()->chunkById(100, function ($participants) use ($period, $rules): void {
                foreach ($participants as $participant) {
                    /** @var PeriodEmployee $participant */
                    $result = $this->aggregation->generate($period, $participant, $rules);
                    AggregateResult::create([
                        ...$result,
                        'assessment_period_id' => $period->id,
                        'period_employee_id' => $participant->id,
                        'checksum' => $this->aggregation->checksum($result['report']),
                    ]);
                }
            });
            $this->transition($period, PeriodStatus::Finalized, $actor);
        }, 3);
    }

    public function publish(User $actor, int $periodId): void
    {
        DB::transaction(function () use ($actor, $periodId): void {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('publish', [AggregateResult::class, $period]);
            $this->require($period->status === PeriodStatus::Finalized && $period->published_at === null, 'Hasil belum siap atau sudah dipublikasikan.');
            $this->require($period->publish_not_before === null || $period->publish_not_before <= now(), 'Waktu publikasi belum tiba.');
            $this->require(AggregateResult::where('assessment_period_id', $period->id)->count() === $period->participants()->count(), 'Snapshot periode belum lengkap.');

            $period->forceFill(['published_at' => now(), 'published_by' => $actor->id])->save();
            $this->transition($period, PeriodStatus::Published, $actor);
        }, 3);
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
