<?php

namespace App\Services\Assessment;

use App\Enums\ResultStatus;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ResultInterpretationPolicy
{
    public const int MINIMUM_UNIT_SIZE = 3;

    public const array SELF_COMPARISONS = [
        'overall' => 'Agregat keseluruhan',
        'others' => 'Penilai lain (tanpa penilaian diri)',
        'none' => 'Tidak tampilkan selisih',
    ];

    public const array DEFAULTS = [
        'bands' => [], 'target' => null, 'self_comparison' => 'overall', 'unit_minimum' => self::MINIMUM_UNIT_SIZE,
    ];

    /** A null policy preserves the historical interpretation exactly. */
    public static function normalize(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $key = 'result_interpretation_policy';
        $data = Validator::make([$key => $value], [
            $key => ['array:bands,target,self_comparison,unit_minimum'],
            "$key.bands" => ['nullable', 'array', 'max:20'],
            "$key.bands.*" => ['array:label,minimum_score'],
            "$key.bands.*.label" => ['required', 'string', 'max:80'],
            "$key.bands.*.minimum_score" => ['required', 'numeric', 'decimal:0,2', 'between:0,100'],
            "$key.target" => ['nullable', 'numeric', 'decimal:0,2', 'between:0,100'],
            "$key.self_comparison" => ['nullable', 'in:overall,others,none'],
            "$key.unit_minimum" => ['nullable', 'integer', 'between:3,10000'],
        ])->validate()[$key];

        $bands = [];
        $labels = [];
        $bounds = [];
        foreach ($data['bands'] ?? [] as $band) {
            $label = trim($band['label']);
            $minimum = (float) $band['minimum_score'];
            $bound = (int) round($minimum * 100);
            if ($label === '' || isset($labels[mb_strtolower($label)]) || isset($bounds[$bound])) {
                throw ValidationException::withMessages(["$key.bands" => 'Nama predikat dan batas bawah wajib unik.']);
            }
            $labels[mb_strtolower($label)] = true;
            $bounds[$bound] = true;
            $bands[] = ['label' => $label, 'minimum_score' => $minimum];
        }
        usort($bands, fn (array $a, array $b): int => $a['minimum_score'] <=> $b['minimum_score']);
        if ($bands !== [] && $bands[0]['minimum_score'] !== 0.0) {
            throw ValidationException::withMessages(["$key.bands" => 'Predikat pertama wajib mulai dari 0 agar seluruh rentang skor tercakup.']);
        }
        $policy = [
            'bands' => $bands,
            'target' => isset($data['target']) ? (float) $data['target'] : null,
            'self_comparison' => $data['self_comparison'] ?? 'overall',
            'unit_minimum' => (int) ($data['unit_minimum'] ?? self::MINIMUM_UNIT_SIZE),
        ];

        return $policy === self::DEFAULTS ? null : $policy;
    }

    public static function settings(?array $policy): array
    {
        return array_replace(self::DEFAULTS, $policy ?? []);
    }

    /** Interpret released scores only; never read responses or change the scoring snapshot. */
    public static function interpret(array $report, ?array $policy): array
    {
        $settings = self::settings($policy);
        $score = ($report['overall']['status'] ?? null) === ResultStatus::Valid->value ? ($report['overall']['score'] ?? null) : null;
        $band = null;
        $targetMet = null;
        $gap = null;
        if ($score !== null) {
            foreach ($settings['bands'] as $range) {
                if ($score >= $range['minimum_score']) {
                    $band = $range['label'];
                }
            }
            $targetMet = $settings['target'] !== null ? $score >= $settings['target'] : null;
            $gap = match ($settings['self_comparison']) {
                'overall' => $report['self_gap'] ?? null,
                'others' => self::otherReviewerGap($report['categories']),
                default => null,
            };
        }

        return [
            'band' => $band, 'target' => $settings['target'], 'target_met' => $targetMet,
            'self_comparison' => $settings['self_comparison'], 'self_gap' => $gap,
        ];
    }

    private static function otherReviewerGap(array $categories): ?float
    {
        $self = null;
        $weighted = 0.0;
        $weight = 0.0;
        foreach ($categories as $category) {
            $valid = $category['status'] === ResultStatus::Valid->value && $category['score'] !== null;
            if ($category['attributable_self']) {
                $self = $valid ? $category['score'] : null;

                continue;
            }
            // A historical report without weights cannot support a new comparator.
            if (! isset($category['weight'])) {
                return null;
            }
            if ($category['weight'] > 0) {
                if (! $valid) {
                    return null;
                }
                $weighted += $category['score'] * $category['weight'];
                $weight += $category['weight'];
            }
        }

        return $self !== null && $weight > 0 ? round($self - ($weighted / $weight), 2) : null;
    }
}
