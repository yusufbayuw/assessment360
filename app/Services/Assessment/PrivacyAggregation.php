<?php

namespace App\Services\Assessment;

use App\Enums\ResultStatus;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentResponse;
use App\Models\InstrumentVersion;
use App\Models\PeriodEmployee;
use Illuminate\Support\Collection;

class PrivacyAggregation
{
    public function __construct(private ScoringEngine $scoring) {}

    public function generate(AssessmentPeriod $period, PeriodEmployee $employee, Collection $rules, ?Collection $versions = null): array
    {
        $configuration = $employee->scoringConfiguration($period);
        if ($configuration['engine'] !== ScoringEngine::VERSION) {
            throw new \DomainException('Versi mesin penilaian tidak tersedia.');
        }
        $categories = $configuration['categories'];
        ksort($categories);
        $release = [];
        $comparison = ['engine' => $configuration['engine'], 'missing_policy' => $configuration['missing_policy']];
        $weighted = [];
        $self = null;
        $unavailable = [];
        foreach ($categories as $id => $settings) {
            $rule = $rules->get($employee->position_id.':'.$id);
            $version = $employee->frozen_configuration === null
                ? $rule?->version
                : ($versions ?? collect())->get($settings['instrument_version_id'] ?? 0);
            if (isset($settings['instrument_version_id']) && $employee->frozen_configuration !== null && $version === null) {
                throw new \DomainException('Versi instrumen peserta tidak tersedia.');
            }
            unset($settings['instrument_version_id']);
            $category = $version === null ? $this->status(ResultStatus::Missing) : $this->category($period, $employee, $id, $version, $settings, $configuration['missing_policy']);
            $release[$id] = ['name' => $settings['name'], 'attributable_self' => $settings['is_self'], ...$category];
            if (array_key_exists('anonymous', $settings)) {
                $release[$id]['anonymous'] = CategoryPrivacy::anonymous($settings);
                $release[$id]['anonymity_threshold'] = CategoryPrivacy::threshold($settings);
                $release[$id]['minimum'] = $settings['minimum'];
                $release[$id]['weight'] = $settings['weight'];
            }
            $comparable = $settings;
            // Reuse the historical representation where the unified minimum is
            // equivalent. Do not change the key algorithm for older frozen policies.
            if (array_key_exists('anonymous', $settings) && ! array_key_exists('anonymity_threshold', $settings)) {
                $comparable['anonymity_threshold'] = CategoryPrivacy::anonymous($settings)
                    ? min(CategoryPrivacy::DEFAULT_THRESHOLD, $settings['minimum']) : null;
            }
            // Explicit policies equivalent to the old policy keep its historical comparison key.
            if (($settings['is_self'] && $settings['weight'] == 0)
                || (CategoryPrivacy::anonymous($settings) && CategoryPrivacy::threshold($comparable) === CategoryPrivacy::DEFAULT_THRESHOLD && $settings['minimum'] >= CategoryPrivacy::DEFAULT_THRESHOLD)) {
                unset($comparable['anonymous'], $comparable['anonymity_threshold']);
            }
            $comparison['categories'][$id] = [...$comparable, 'checksum' => $version?->checksum];
            if ($settings['is_self']) {
                $self = $category;
            }
            if ($settings['weight'] > 0) {
                if ($category['status'] === ResultStatus::Valid->value) {
                    $weighted[] = [$category, $settings['weight']];
                } else {
                    $unavailable[] = $category['status'];
                }
            }
        }

        $overall = $unavailable === [] && $weighted !== [] ? $this->overall($weighted) : $this->status($this->overallStatus($unavailable));
        $gap = isset($self['score'], $overall['score']) ? round($self['score'] - $overall['score'], 2) : null;

        return [
            'comparability_key' => $this->checksum($comparison),
            'report' => [
                'engine' => ScoringEngine::VERSION,
                'overall' => $overall,
                'categories' => $release,
                'self_gap' => $gap,
            ],
        ];
    }

    public function checksum(array $payload): string
    {
        return PayloadChecksum::of($payload);
    }

    private function category(AssessmentPeriod $period, PeriodEmployee $employee, int $categoryId, InstrumentVersion $version, array $settings, string $missingPolicy): array
    {
        $minimum = CategoryPrivacy::effectiveMinimum($settings);
        $group = AssessmentResponse::where('assessment_period_id', $period->id)->where('period_employee_id', $employee->id)->where('reviewer_category_id', $categoryId);
        $submitted = (clone $group)->count();
        if ($submitted < $minimum) {
            return $this->status($submitted === 0 ? ResultStatus::Missing : ResultStatus::Suppressed);
        }

        $valid = 0;
        $allNotApplicable = true;
        $score = 0.0;
        $dimensions = [];
        $indicators = [];
        foreach ($group->orderBy('id')->cursor() as $response) {
            if ($response->instrument_version_id !== $version->id) {
                throw new \DomainException('Versi tanggapan berbeda dari versi instrumen beku.');
            }
            $grade = $this->scoring->grade($version->definition, $response->answers, $missingPolicy);
            $allNotApplicable = $allNotApplicable && $grade['all_not_applicable'];
            if (! $grade['complete']) {
                continue;
            }
            $valid++;
            $score += $grade['overall'];
            $this->sumMetrics($dimensions, $grade['dimensions']);
            $this->sumMetrics($indicators, $grade['indicators']);
        }
        if ($valid < $minimum) {
            return $this->status($allNotApplicable ? ResultStatus::NotApplicable : ResultStatus::Insufficient);
        }

        return [
            'status' => ResultStatus::Valid->value,
            'score' => round($score / $valid, 2),
            'dimensions' => $this->meanMetrics($dimensions, $valid),
            'indicators' => $this->meanMetrics($indicators, $valid),
        ];
    }

    private function overall(array $weighted): array
    {
        $total = array_sum(array_map(fn (array $item): float => $item[0]['score'] * $item[1], $weighted));
        $result = ['status' => ResultStatus::Valid->value, 'score' => round($total / 100, 2), 'dimensions' => [], 'indicators' => []];

        foreach (['dimensions', 'indicators'] as $level) {
            foreach ($weighted[0][0][$level] as $code => $metric) {
                $metricSum = 0.0;
                foreach ($weighted as [$category, $weight]) {
                    $other = $category[$level][$code] ?? null;
                    if ($other === null || $other['label'] !== $metric['label']) {
                        continue 2;
                    }
                    $metricSum += $other['score'] * $weight;
                }
                $result[$level][$code] = ['label' => $metric['label'], 'score' => round($metricSum / 100, 2)];
            }
        }

        return $result;
    }

    private function overallStatus(array $unavailable): ResultStatus
    {
        foreach ([ResultStatus::Suppressed, ResultStatus::Insufficient, ResultStatus::Missing, ResultStatus::NotApplicable] as $status) {
            if (in_array($status->value, $unavailable, true)) {
                return $status;
            }
        }

        return ResultStatus::Missing;
    }

    private function status(ResultStatus $status): array
    {
        return ['status' => $status->value, 'score' => null, 'dimensions' => [], 'indicators' => []];
    }

    private function sumMetrics(array &$sums, array $metrics): void
    {
        foreach ($metrics as $code => $metric) {
            $sums[$code] ??= ['label' => $metric['label'], 'score' => 0.0];
            $sums[$code]['score'] += $metric['score'];
        }
    }

    private function meanMetrics(array $metrics, int $count): array
    {
        foreach ($metrics as &$metric) {
            $metric['score'] = round($metric['score'] / $count, 2);
        }

        return $metrics;
    }
}
