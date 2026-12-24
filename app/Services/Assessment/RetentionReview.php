<?php

namespace App\Services\Assessment;

use App\Enums\PeriodStatus;
use App\Enums\ResultValidity;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class RetentionReview
{
    public const array LABELS = [
        'responses' => 'Respons terkirim',
        'snapshots' => 'Snapshot hasil',
        'acknowledgements' => 'Teks konfirmasi dan klarifikasi',
        'audit' => 'Log audit',
    ];

    public static function normalize(?array $policy): ?array
    {
        $rules = array_fill_keys(array_keys(self::LABELS), ['nullable', 'integer', 'min:1', 'max:36500']);
        $policy = Validator::make($policy ?? [], $rules)->validate();
        $values = [];
        foreach (array_keys(self::LABELS) as $key) {
            $values[$key] = isset($policy[$key]) ? (int) $policy[$key] : null;
        }

        return array_filter($values, fn ($value) => $value !== null) === [] ? null : $values;
    }

    public static function allowed(?User $actor): bool
    {
        return $actor?->hasPermission('system') ?? false;
    }

    public static function settled(Builder $query): Builder
    {
        return $query->whereNull('retention_hold_at')
            ->where(fn ($q) => $q->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value])->where('result_validity', ResultValidity::Normal->value)
                ->orWhere('result_validity', ResultValidity::Superseded->value))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('employee_result_acknowledgements as a')
                ->join('aggregate_results as r', 'r.id', '=', 'a.aggregate_result_id')
                ->whereColumn('r.assessment_period_id', 'assessment_periods.id')
                ->where('a.clarification_requested', true)->whereNull('a.resolved_at'));
    }

    public static function due(Builder $query, ?array $policy = null): Builder
    {
        $policy ??= ApplicationSetting::current()->retention_review_policy ?? [];

        return self::settled($query)->where(function ($q) use ($policy): void {
            $q->whereRaw('1 = 0');
            if (isset($policy['responses'])) {
                $q->orWhere(fn ($p) => $p->where('processed_at', '<=', now()->subDays($policy['responses']))
                    ->whereExists(fn ($r) => $r->selectRaw('1')->from('assessment_responses')->whereColumn('assessment_period_id', 'assessment_periods.id')));
            }
            if (isset($policy['snapshots'])) {
                $q->orWhere(fn ($p) => $p->whereRaw('COALESCE(published_at, processed_at) <= ?', [now()->subDays($policy['snapshots'])])
                    ->whereExists(fn ($r) => $r->selectRaw('1')->from('aggregate_results')->whereColumn('assessment_period_id', 'assessment_periods.id')));
            }
            if (isset($policy['acknowledgements'])) {
                $q->orWhereExists(fn ($r) => $r->selectRaw('1')->from('employee_result_acknowledgements as a')
                    ->join('aggregate_results as r', 'r.id', '=', 'a.aggregate_result_id')
                    ->whereColumn('r.assessment_period_id', 'assessment_periods.id')
                    ->where(fn ($text) => $text->whereNotNull('a.response')->orWhereNotNull('a.resolution'))
                    ->whereRaw('COALESCE(a.resolved_at, a.confirmed_at) <= ?', [now()->subDays($policy['acknowledgements'])]));
            }
        });
    }

    public static function status(AssessmentPeriod $period): string
    {
        if ($period->retention_hold_at !== null) {
            return 'Ditahan';
        }
        $policy = ApplicationSetting::current()->retention_review_policy ?? [];
        if (! array_filter(array_intersect_key($policy, array_flip(['responses', 'snapshots', 'acknowledgements'])))) {
            return 'Belum diatur';
        }
        if (! self::settled(AssessmentPeriod::whereKey($period->id))->exists()) {
            return 'Belum memenuhi syarat';
        }
        if ((isset($policy['responses']) && $period->processed_at === null)
            || (isset($policy['snapshots']) && $period->published_at === null && $period->processed_at === null)) {
            return 'Perlu verifikasi tanggal';
        }

        return self::due(AssessmentPeriod::whereKey($period->id), $policy)->exists() ? 'Perlu tinjauan' : 'Belum jatuh tempo';
    }

    public static function preview(User $actor): string
    {
        abort_unless(self::allowed($actor), 403);
        $policy = ApplicationSetting::current()->retention_review_policy ?? [];
        $items = [];
        foreach (self::LABELS as $key => $label) {
            if (! isset($policy[$key])) {
                $items[] = $label.': belum diatur';

                continue;
            }
            $count = $key === 'audit'
                ? AuditEntry::where('created_at', '<=', now()->subDays($policy[$key]))->count()
                : self::due(AssessmentPeriod::query(), [$key => $policy[$key]])->count();
            $items[] = $label.': '.$count.($key === 'audit' ? ' entri untuk tinjauan kebijakan (bukan izin penghapusan)' : ' periode perlu tinjauan');
        }

        return implode(' · ', $items);
    }

    public function setHold(User $actor, int $periodId, bool $hold, string $reason): void
    {
        abort_unless(self::allowed($actor), 403);
        DB::transaction(function () use ($actor, $periodId, $hold, $reason): void {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            $reason = trim($reason);
            if ($reason === '' || mb_strlen($reason) > 500 || ($period->retention_hold_at !== null) === $hold) {
                throw ValidationException::withMessages(['reason' => 'Isi alasan dan pastikan status penahanan masih sesuai.']);
            }
            $period->forceFill(['retention_hold_at' => $hold ? now() : null])->save();
            AuditEntry::record($hold ? 'retention.hold' : 'retention.released', $period, $actor, ['reason' => $reason]);
        }, 3);
    }
}
