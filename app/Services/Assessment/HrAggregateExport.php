<?php

namespace App\Services\Assessment;

use App\Enums\PeriodStatus;
use App\Enums\ResultStatus;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class HrAggregateExport
{
    public const VERSION = 'a360-hr-v1';

    public const HEADERS = ['schema_version', 'source_organization', 'source_period_id', 'source_period_name', 'starts_on', 'ends_on', 'published_on', 'source_result_id', 'employee_number', 'employee_name', 'status', 'score_100', 'comparability_key'];

    public static function allowed(User $actor, AssessmentPeriod $period): bool
    {
        return Gate::forUser($actor)->allows('viewAny', AggregateResult::class)
            && Gate::forUser($actor)->allows('publish', [AggregateResult::class, $period])
            && in_array($period->status, [PeriodStatus::Published, PeriodStatus::Archived], true)
            && $period->published_at !== null;
    }

    public function download(User $actor, int $periodId): BinaryFileResponse
    {
        return DB::transaction(function () use ($actor, $periodId) {
            $period = AssessmentPeriod::whereKey($periodId)->lockForUpdate()->firstOrFail();
            abort_unless(self::allowed($actor, $period), 403);
            $results = AggregateResult::published()->where('assessment_period_id', $period->id)->with('participant')->orderBy('id');
            $count = $results->count();
            if ($count === 0 || $count > 1000 || $count !== $period->participants()->count()) {
                throw ValidationException::withMessages(['period_id' => 'Ekspor HR memerlukan 1–1.000 snapshot peserta lengkap dalam satu periode.']);
            }
            $settings = ApplicationSetting::current();
            $tz = $settings->timezone;
            $metadata = [self::VERSION, $settings->organization_name, (string) $period->id, $period->name,
                $period->starts_at->timezone($tz)->toDateString(),
                $period->ends_at->subMicrosecond()->timezone($tz)->toDateString(),
                $period->published_at->timezone($tz)->toDateString()];
            $rows = [];
            $numbers = [];
            $counts = [];
            foreach ($results->lazyById(200) as $result) {
                $participant = $result->participant;
                $identity = $participant?->identity_snapshot;
                $number = $identity['number'] ?? null;
                $name = $identity['name'] ?? null;
                if (! $participant || (int) $participant->assessment_period_id !== (int) $period->id || ! is_string($number) || trim($number) === '' ||
                    ! is_string($name) || trim($name) === '' || isset($numbers[mb_strtolower(trim($number))])) {
                    throw ValidationException::withMessages(['period_id' => 'Snapshot identitas peserta tidak lengkap atau nomor pegawai ganda.']);
                }
                $numbers[mb_strtolower(trim($number))] = true;
                [$status,$score,$key] = $this->aggregate($period, $result);
                $rows[] = [...$metadata, (string) $result->id, $number, $name, $status, $score, $key];
                $counts[$status] = ($counts[$status] ?? 0) + 1;
            }
            $path = tempnam(sys_get_temp_dir(), 'a360-hr-');
            if ($path === false) {
                throw new \RuntimeException('Berkas sementara tidak tersedia.');
            }
            chmod($path, 0600);
            try {
                app(Workbook::class)->write($path, self::HEADERS, $rows);
                AuditEntry::record('results.hr_aggregate_exported', $period, $actor, ['rows' => $count, 'numeric_rows' => $counts['valid'] ?? 0, 'withheld_rows' => $counts['withheld'] ?? 0]);

                return response()->download($path, 'assessment360-hr-'.$period->id.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store, max-age=0'])->deleteFileAfterSend(true);
            } catch (\Throwable $e) {
                @unlink($path);
                throw $e;
            }
        }, 3);
    }

    /** Only the published overall. Never query responses, assignments or reviewer accounts. */
    private function aggregate(AssessmentPeriod $period, AggregateResult $result): array
    {
        $overall = $result->report['overall'] ?? [];
        $status = ResultStatus::tryFrom((string) ($overall['status'] ?? ''));
        if (! $status) {
            throw ValidationException::withMessages(['period_id' => 'Status snapshot hasil tidak dikenal.']);
        }
        if ($status !== ResultStatus::Valid) {
            return [$status->value, '', ''];
        }
        $config = $result->participant->scoringConfiguration($period);
        $weighted = false;
        $totalWeight = 0.0;
        foreach ($config['categories'] ?? [] as $id => $category) {
            if (! isset($category['weight'],$category['minimum'],$category['is_self']) || ! is_numeric($category['weight'])) {
                return ['withheld', '', ''];
            }
            if ((float) $category['weight'] <= 0) {
                continue;
            }
            $weighted = true;
            $totalWeight += (float) $category['weight'];
            // A deliberately stronger export floor than a local publication.
            if (! CategoryPrivacy::anonymous($category) || CategoryPrivacy::effectiveMinimum($category) < 3
                || ($result->report['categories'][$id]['status'] ?? null) !== ResultStatus::Valid->value) {
                return ['withheld', '', ''];
            }
        }
        if (! $weighted || abs($totalWeight - 100) > 0.000001) {
            return ['withheld', '', ''];
        }
        $score = $overall['score'] ?? null;
        if (! is_numeric($score) || ! is_finite((float) $score) || (float) $score < 0 || (float) $score > 100
            || ! preg_match('/^[a-f0-9]{64}$/D', (string) $result->comparability_key)) {
            throw ValidationException::withMessages(['period_id' => 'Skor atau kunci perbandingan snapshot tidak valid.']);
        }

        return ['valid', number_format((float) $score, 2, '.', ''), $result->comparability_key];
    }
}
