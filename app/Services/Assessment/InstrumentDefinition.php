<?php

namespace App\Services\Assessment;

use App\Enums\QuestionType;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InstrumentDefinition
{
    public const NOT_APPLICABLE = '__na';

    public static function validate(array $definition, bool $draft = false): void
    {
        $nodes = [
            'array' => [$draft ? 'present' : 'required', 'array', $draft ? 'min:0' : 'min:1'],
            'code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{0,39}$/D'],
            'label' => ['required', 'string', 'max:255'],
            'weight' => ['required', 'numeric', 'between:0,100'],
        ];
        $rules = ['definition' => [...$nodes['array'], 'max:15']];

        foreach (['definition.*', 'definition.*.indicators.*', 'definition.*.indicators.*.questions.*'] as $path) {
            foreach (['code', 'label', 'weight'] as $field) {
                $rules[$path.'.'.$field] = $nodes[$field];
            }
        }
        $question = 'definition.*.indicators.*.questions.*';
        Validator::make(['definition' => $definition], [
            ...$rules,
            'definition.*.indicators' => [...$nodes['array'], 'max:20'],
            'definition.*.indicators.*.questions' => [...$nodes['array'], 'max:30'],
            $question.'.type' => ['required', Rule::enum(QuestionType::class)],
            $question.'.description' => ['nullable', 'string', 'max:1000'],
            $question.'.help' => ['nullable', 'string', 'max:1000'],
            $question.'.required' => ['required', 'boolean'],
            $question.'.active' => ['required', 'boolean'],
            $question.'.allow_na' => ['required', 'boolean'],
            $question.'.reverse' => ['nullable', 'boolean'],
            $question.'.min' => ['nullable', 'numeric', 'between:-100000,100000'],
            $question.'.max' => ['nullable', 'numeric', 'between:-100000,100000'],
            $question.'.slider_step' => ['nullable', 'numeric', 'gt:0', 'max:200000'],
            $question.'.slider_min_label' => ['nullable', 'string', 'max:100'],
            $question.'.slider_max_label' => ['nullable', 'string', 'max:100'],
            $question.'.options' => ['nullable', 'array', 'max:30'],
            $question.'.options.*.code' => $nodes['code'],
            $question.'.options.*.label' => $nodes['label'],
            $question.'.options.*.score' => ['required', 'numeric', 'between:-100000,100000'],
        ], [], ['definition' => 'struktur instrumen'])->validate();

        $questionCodes = [];
        $dimensionWeights = [];
        self::uniqueCodes($definition);
        foreach ($definition as $dimension) {
            self::uniqueCodes($dimension['indicators']);
            $indicatorWeights = [];
            foreach ($dimension['indicators'] as $indicator) {
                $questionWeights = [];
                foreach ($indicator['questions'] as $item) {
                    $code = $item['code'];
                    self::check(! isset($questionCodes[$code]), "Kode pertanyaan {$code} harus unik dalam versi.");
                    $questionCodes[$code] = true;
                    $type = QuestionType::from($item['type']);

                    if ($type->hasOptions()) {
                        $options = $item['options'] ?? [];
                        $required = $type === QuestionType::Boolean ? count($options) === 2 : count($options) >= 2;
                        self::check($required, "Jumlah opsi tidak valid untuk {$code}.");
                        self::uniqueCodes($options);
                        $points = array_map('floatval', array_column($options, 'score'));
                        self::check($item['weight'] == 0 || max($points) > min($points), "Rentang skor {$code} harus lebih besar dari nol.");
                    }
                    if ($type === QuestionType::Number) {
                        self::check(isset($item['min'], $item['max']) && $item['max'] > $item['min'], "Rentang nilai {$code} tidak valid.");
                        if (isset($item['slider_step'])) {
                            self::check(is_finite((float) $item['slider_step']) && $item['slider_step'] > 0 && $item['slider_step'] <= $item['max'] - $item['min'], "Interval slider {$code} harus positif dan tidak melebihi rentang nilai.");
                        }
                    }

                    if (! $item['active'] || $type->isText()) {
                        self::check($item['weight'] == 0, "Pertanyaan teks atau tidak aktif {$code} harus berbobot nol.");
                    } else {
                        $questionWeights[] = (float) $item['weight'];
                    }
                }
                if (! $draft) {
                    self::weightTotal($questionWeights, $indicator['code']);
                }
                if (array_sum($questionWeights) > 0) {
                    $indicatorWeights[] = (float) $indicator['weight'];
                } elseif (! $draft) {
                    self::check($indicator['weight'] == 0, "Indikator tanpa skor {$indicator['code']} harus berbobot nol.");
                }
            }
            if (! $draft) {
                self::weightTotal($indicatorWeights, $dimension['code']);
            }
            if (array_sum($indicatorWeights) > 0) {
                $dimensionWeights[] = (float) $dimension['weight'];
            } elseif (! $draft) {
                self::check($dimension['weight'] == 0, "Dimensi tanpa skor {$dimension['code']} harus berbobot nol.");
            }
        }
        if (! $draft) {
            self::weightTotal($dimensionWeights, 'dimensi');
        }
        self::check(count($questionCodes) <= 200, 'Maksimal 200 pertanyaan per versi.');
    }

    public static function sliderStep(array $question): float
    {
        $span = (float) $question['max'] - (float) $question['min'];

        return (float) ($question['slider_step'] ?? ($span >= 1 ? 1 : $span / 10));
    }

    public static function questions(array $definition): array
    {
        $questions = [];
        foreach ($definition as $dimension) {
            foreach ($dimension['indicators'] as $indicator) {
                foreach ($indicator['questions'] as $question) {
                    if ($question['active']) {
                        $questions[$question['code']] = $question;
                    }
                }
            }
        }

        return $questions;
    }

    private static function uniqueCodes(array $records): void
    {
        $codes = array_column($records, 'code');
        self::check(count($codes) === count(array_unique($codes)), 'Kode dalam kelompok yang sama harus unik.');
    }

    private static function weightTotal(array $weights, string $group): void
    {
        $total = array_sum($weights);
        self::check(abs($total) < 0.00001 || abs($total - 100) < 0.00001, "Total bobot {$group} harus 100 atau seluruhnya nol.");
    }

    private static function check(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['definition' => $message]);
        }
    }
}
