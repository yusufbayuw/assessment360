<?php

namespace App\Services\Assessment;

use App\Enums\QuestionType;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InstrumentBuilderState
{
    public const array MODES = ['auto' => 'Otomatis (sama rata)', 'manual' => 'Manual'];

    public const array LIKERT_PRESETS = [
        'agreement' => 'Persetujuan (1–5)',
        'frequency' => 'Frekuensi (1–5)',
        'quality' => 'Kualitas (1–5)',
        'competency' => 'Kompetensi (1–5)',
    ];

    public static function fromDefinition(array $definition = [], ?array $modes = null): array
    {
        $dimensions = array_map(function (array $dimension) use ($modes): array {
            $group = $modes['dimensions'][$dimension['code']] ?? [];
            $dimension['mode'] = $group['mode'] ?? 'manual';
            $dimension['indicators'] = array_map(function (array $indicator) use ($group): array {
                $indicator['mode'] = $group['indicators'][$indicator['code']] ?? 'manual';

                return $indicator;
            }, $dimension['indicators']);

            return $dimension;
        }, $definition);

        return ['mode' => $modes['root'] ?? ($definition === [] ? 'auto' : 'manual'), 'dimensions' => $dimensions];
    }

    public static function definition(array $state): array
    {
        $state = self::detached($state);

        return array_map(function (array $dimension): array {
            $dimension = array_diff_key($dimension, ['mode' => true]);
            $dimension['indicators'] = array_map(
                fn (array $indicator): array => array_diff_key($indicator, ['mode' => true]),
                $dimension['indicators'],
            );

            return $dimension;
        }, $state['dimensions']);
    }

    public static function modes(array $state): array
    {
        $modes = ['root' => $state['mode'], 'dimensions' => []];
        foreach ($state['dimensions'] as $dimension) {
            $modes['dimensions'][$dimension['code']] = [
                'mode' => $dimension['mode'],
                'indicators' => array_column($dimension['indicators'], 'mode', 'code'),
            ];
        }

        return $modes;
    }

    public static function options(string $type): array
    {
        $labels = match (QuestionType::tryFrom($type)) {
            QuestionType::Likert => ['Sangat tidak setuju', 'Tidak setuju', 'Netral', 'Setuju', 'Sangat setuju'],
            QuestionType::Boolean => ['Tidak', 'Ya'],
            default => [],
        };

        return array_map(fn (string $label, int $index): array => [
            'code' => 'opsi_'.($index + 1),
            'label' => $label,
            'score' => $index + 1,
        ], $labels, array_keys($labels));
    }

    public static function likertPreset(string $preset): array
    {
        $labels = match ($preset) {
            'agreement' => ['Sangat tidak setuju', 'Tidak setuju', 'Netral', 'Setuju', 'Sangat setuju'],
            'frequency' => ['Tidak pernah', 'Jarang', 'Kadang-kadang', 'Sering', 'Selalu'],
            'quality' => ['Sangat buruk', 'Buruk', 'Cukup', 'Baik', 'Sangat baik'],
            'competency' => ['Belum menguasai', 'Dasar', 'Cukup menguasai', 'Mahir', 'Sangat mahir'],
            default => [],
        };

        return array_map(fn (string $label, int $index): array => [
            'code' => 'opsi_'.($index + 1),
            'label' => $label,
            'score' => $index + 1,
        ], $labels, array_keys($labels));
    }

    public static function editorOptions(string $type): array
    {
        return match (QuestionType::tryFrom($type)) {
            QuestionType::SingleChoice, QuestionType::MultipleChoice => [
                ['label' => '', 'score' => 0],
                ['label' => '', 'score' => 1],
            ],
            QuestionType::Boolean => [
                ['code' => 'opsi_1', 'label' => 'Tidak', 'score' => 0],
                ['code' => 'opsi_2', 'label' => 'Ya', 'score' => 1],
            ],
            default => self::options($type),
        };
    }

    public static function questionDefaults(): array
    {
        return [
            'type' => QuestionType::Likert->value,
            'required' => true,
            'active' => true,
            'allow_na' => false,
            'reverse' => false,
            'weight' => 100,
            'options' => self::options(QuestionType::Likert->value),
            'min' => 1,
            'max' => 5,
        ];
    }

    public static function code(string $label, array $used = []): string
    {
        $base = Str::slug($label, '_');
        if ($base === '' || ! preg_match('/^[a-z]/', $base)) {
            $base = 'item_'.$base;
        }
        $base = substr($base, 0, 40);
        $code = $base;
        $sequence = 2;
        while (in_array($code, $used, true)) {
            $suffix = '_'.$sequence++;
            $code = substr($base, 0, 40 - strlen($suffix)).$suffix;
        }

        return $code;
    }

    public static function group(array $state, string $level, int $dimension, int $indicator): array
    {
        return self::siblings($state, $level, $dimension, $indicator);
    }

    public static function put(array $state, string $level, int $dimension, int $indicator, int $index, array $data): array
    {
        $siblings = &self::siblings($state, $level, $dimension, $indicator);
        self::require($index === -1 || isset($siblings[$index]), 'Bagian instrumen tidak ditemukan.');
        $existing = $index === -1 ? [] : $siblings[$index];
        $label = trim((string) ($data['label'] ?? ''));
        self::require($label !== '' && mb_strlen($label) <= 255, 'Nama atau pertanyaan harus diisi.');
        $used = $level === 'question' ? self::questionCodes($state) : array_column($siblings, 'code');
        if ($existing !== []) {
            $used = array_values(array_diff($used, [$existing['code']]));
        }
        $code = trim((string) ($data['code'] ?? ''));
        $code = $code !== '' ? $code : ($existing['code'] ?? self::code($label, $used));
        self::require(! in_array($code, $used, true), 'Kode sudah digunakan dalam kelompok ini.');

        $node = array_replace($existing, [
            'label' => $label,
            'code' => $code,
            'weight' => $data['weight'] ?? $existing['weight'] ?? 0,
        ]);

        if ($level === 'dimension') {
            $node['mode'] = $existing['mode'] ?? 'auto';
            $node['indicators'] = $existing['indicators'] ?? [];
        } elseif ($level === 'indicator') {
            $node['mode'] = $existing['mode'] ?? 'auto';
            $node['questions'] = $existing['questions'] ?? [];
        } else {
            $node = array_replace(self::questionDefaults(), $node, array_intersect_key($data, array_flip([
                'type', 'required', 'active', 'allow_na', 'reverse', 'description', 'help', 'min', 'max', 'options',
                'slider_step', 'slider_min_label', 'slider_max_label',
            ])));
            $type = QuestionType::tryFrom((string) $node['type']);
            self::require($type !== null, 'Jenis jawaban tidak valid.');
            if ($type->hasOptions()) {
                $options = array_values($node['options'] ?? []);
                $reserved = array_values(array_filter(array_column($options, 'code')));
                foreach ($options as &$option) {
                    if (blank($option['code'] ?? null)) {
                        $option['code'] = self::code($option['label'] ?? 'opsi', $reserved);
                        $reserved[] = $option['code'];
                    }
                }
                unset($option);
                $node['options'] = $options;
            } else {
                unset($node['options']);
            }
            if ($type !== QuestionType::Number) {
                unset($node['min'], $node['max'], $node['slider_step'], $node['slider_min_label'], $node['slider_max_label']);
            } else {
                foreach (['slider_step', 'slider_min_label', 'slider_max_label'] as $key) {
                    if (blank($node[$key] ?? null)) {
                        unset($node[$key]);
                    }
                }
            }
            if ($type->isText()) {
                $node['reverse'] = false;
            }
            if (! self::scored($node)) {
                $node['weight'] = 0;
            }
        }

        if ($index === -1) {
            $siblings[] = $node;
        } else {
            $siblings[$index] = $node;
        }

        return self::normalize($state);
    }

    public static function remove(array $state, string $level, int $dimension, int $indicator, int $index): array
    {
        $siblings = &self::siblings($state, $level, $dimension, $indicator);
        self::require(isset($siblings[$index]), 'Bagian instrumen tidak ditemukan.');
        array_splice($siblings, $index, 1);

        return self::normalize($state);
    }

    public static function move(array $state, string $level, int $dimension, int $indicator, int $index, int $direction): array
    {
        $siblings = &self::siblings($state, $level, $dimension, $indicator);
        self::require(in_array($direction, [-1, 1], true) && isset($siblings[$index], $siblings[$index + $direction]), 'Urutan tidak valid.');
        [$siblings[$index], $siblings[$index + $direction]] = [$siblings[$index + $direction], $siblings[$index]];

        return self::normalize($state);
    }

    public static function duplicate(array $state, string $level, int $dimension, int $indicator, int $index): array
    {
        $siblings = &self::siblings($state, $level, $dimension, $indicator);
        self::require(isset($siblings[$index]), 'Bagian instrumen tidak ditemukan.');
        $copy = $siblings[$index];
        $used = self::allCodes($state);
        self::renameCopy($copy, $level, $used);
        $copy['label'] = mb_substr($copy['label'], 0, 245).' (salinan)';
        array_splice($siblings, $index + 1, 0, [$copy]);

        return self::normalize($state);
    }

    private static function renameCopy(array &$node, string $level, array &$used): void
    {
        $node['code'] = self::code($node['code'].'_salinan', $used);
        $used[] = $node['code'];
        if ($level === 'dimension') {
            foreach ($node['indicators'] as &$child) {
                self::renameCopy($child, 'indicator', $used);
            }
            unset($child);
        } elseif ($level === 'indicator') {
            foreach ($node['questions'] as &$child) {
                self::renameCopy($child, 'question', $used);
            }
            unset($child);
        }
    }

    public static function setMode(array $state, string $level, int $dimension, int $indicator, string $mode): array
    {
        self::require(isset(self::MODES[$mode]), 'Mode bobot tidak valid.');
        self::siblings($state, $level, $dimension, $indicator);
        match ($level) {
            'dimension' => $state['mode'] = $mode,
            'indicator' => $state['dimensions'][$dimension]['mode'] = $mode,
            'question' => $state['dimensions'][$dimension]['indicators'][$indicator]['mode'] = $mode,
        };

        return self::normalize($state);
    }

    public static function normalize(array $state): array
    {
        $state = self::detached($state);
        $dimensions = array_map(function (array $dimension): array {
            $dimension['indicators'] = array_map(function (array $indicator): array {
                self::require(isset(self::MODES[$indicator['mode'] ?? '']), 'Mode bobot pertanyaan tidak valid.');
                if ($indicator['mode'] === 'auto') {
                    $indicator['questions'] = self::distribute($indicator['questions'], self::scored(...));
                }

                return $indicator;
            }, $dimension['indicators']);
            self::require(isset(self::MODES[$dimension['mode'] ?? '']), 'Mode bobot indikator tidak valid.');
            if ($dimension['mode'] === 'auto') {
                $dimension['indicators'] = self::distribute($dimension['indicators'], fn (array $node): bool => array_sum(array_column($node['questions'], 'weight')) > 0);
            }

            return $dimension;
        }, $state['dimensions']);
        self::require(isset(self::MODES[$state['mode'] ?? '']), 'Mode bobot dimensi tidak valid.');
        if ($state['mode'] === 'auto') {
            $dimensions = self::distribute($dimensions, fn (array $node): bool => array_sum(array_column($node['indicators'], 'weight')) > 0);
        }

        $normalized = ['mode' => $state['mode'], 'dimensions' => $dimensions];
        InstrumentDefinition::validate(self::definition($normalized), draft: true);

        return $normalized;
    }

    /**
     * A by-value recursive copy is required because siblings() returns references
     * into the working tree. A shallow copy can retain references to nested arrays.
     */
    private static function detached(array $state): array
    {
        $copy = [];
        foreach ($state as $key => $value) {
            $copy[$key] = is_array($value) ? self::detached($value) : $value;
        }

        return $copy;
    }

    private static function distribute(array $nodes, callable $eligible): array
    {
        $count = count(array_filter($nodes, $eligible));
        $base = $count > 0 ? intdiv(10000, $count) : 0;
        $remaining = $count > 0 ? 10000 % $count : 0;

        return array_map(function (array $node) use ($eligible, $base, &$remaining): array {
            $node['weight'] = $eligible($node) ? ($base + ($remaining-- > 0 ? 1 : 0)) / 100 : 0;

            return $node;
        }, $nodes);
    }

    public static function counts(array $state): array
    {
        $indicators = 0;
        $questions = 0;
        foreach ($state['dimensions'] as $dimension) {
            $indicators += count($dimension['indicators']);
            foreach ($dimension['indicators'] as $indicator) {
                $questions += count($indicator['questions']);
            }
        }

        return ['dimensions' => count($state['dimensions']), 'indicators' => $indicators, 'questions' => $questions];
    }

    public static function errors(array $state): array
    {
        try {
            InstrumentDefinition::validate(self::definition($state));

            return [];
        } catch (ValidationException $error) {
            return array_values($error->validator->errors()->all());
        }
    }

    public static function questionCodes(array $state): array
    {
        $codes = [];
        foreach ($state['dimensions'] as $dimension) {
            foreach ($dimension['indicators'] as $indicator) {
                $codes = [...$codes, ...array_column($indicator['questions'], 'code')];
            }
        }

        return $codes;
    }

    private static function allCodes(array $state): array
    {
        $codes = self::questionCodes($state);
        foreach ($state['dimensions'] as $dimension) {
            $codes = [...$codes, $dimension['code'], ...array_column($dimension['indicators'], 'code')];
        }

        return $codes;
    }

    private static function scored(array $question): bool
    {
        return $question['active'] && ! QuestionType::from($question['type'])->isText();
    }

    private static function &siblings(array &$state, string $level, int $dimension, int $indicator): array
    {
        if ($level === 'dimension') {
            return $state['dimensions'];
        }
        self::require(isset($state['dimensions'][$dimension]), 'Pilih dimensi yang tersedia.');
        if ($level === 'indicator') {
            return $state['dimensions'][$dimension]['indicators'];
        }
        self::require($level === 'question' && isset($state['dimensions'][$dimension]['indicators'][$indicator]), 'Pilih indikator yang tersedia.');

        return $state['dimensions'][$dimension]['indicators'][$indicator]['questions'];
    }

    private static function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['definition' => $message]);
        }
    }
}
