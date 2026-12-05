<?php

namespace App\Services\Assessment;

use App\Enums\QuestionType;
use Illuminate\Validation\ValidationException;

class InstrumentSpreadsheet
{
    public const array HEADERS = [
        'dimensi', 'indikator', 'pertanyaan', 'jenis_jawaban', 'opsi_jawaban',
        'bobot_dimensi', 'bobot_indikator', 'bobot_pertanyaan', 'wajib_diisi',
        'nilai_minimum', 'nilai_maksimum', 'aktif', 'izinkan_tidak_berlaku',
        'skor_terbalik', 'deskripsi', 'petunjuk',
    ];

    public const array EXAMPLE = [
        'Integritas', 'Kejujuran', 'Menyampaikan informasi sesuai fakta.', 'likert',
        'Sangat tidak setuju=1|Tidak setuju=2|Netral=3|Setuju=4|Sangat setuju=5',
        '', '', '', 'Ya', '', '', 'Ya', 'Tidak', 'Tidak', '', '',
    ];

    public function parse(array $rows): array
    {
        $state = InstrumentBuilderState::fromDefinition();
        $usedQuestions = [];
        $questionRows = [];

        foreach ($rows as $row) {
            $number = (int) $row['row'];
            try {
                $dimensionLabel = $this->label($row['dimensi']);
                $indicatorLabel = $this->label($row['indikator']);
                $questionLabel = $this->label($row['pertanyaan']);
                $dimensionWeight = $this->weight($row['bobot_dimensi']);
                $indicatorWeight = $this->weight($row['bobot_indikator']);
                $questionWeight = $this->weight($row['bobot_pertanyaan']);

                $d = $this->findOrAdd($state['dimensions'], $dimensionLabel, $dimensionWeight, 'indicators', $number);
                $i = $this->findOrAdd($state['dimensions'][$d]['indicators'], $indicatorLabel, $indicatorWeight, 'questions', $number);
                $type = $this->type($row['jenis_jawaban']);
                $code = InstrumentBuilderState::code($questionLabel, $usedQuestions);
                $usedQuestions[] = $code;
                $questionRows[$code] = $number;
                $question = [
                    'code' => $code,
                    'label' => $questionLabel,
                    'type' => $type->value,
                    'weight' => $questionWeight ?? 0,
                    'explicit_weight' => $questionWeight,
                    'row' => $number,
                    'required' => $this->boolean($row['wajib_diisi'], true),
                    'active' => $this->boolean($row['aktif'], true),
                    'allow_na' => $this->boolean($row['izinkan_tidak_berlaku'], false),
                    'reverse' => $this->boolean($row['skor_terbalik'], false),
                    'description' => $row['deskripsi'],
                    'help' => $row['petunjuk'],
                ];
                if ($type->hasOptions()) {
                    $question['options'] = $this->options($type, $row['opsi_jawaban']);
                }
                if ($type === QuestionType::Number) {
                    $question['min'] = $this->number($row['nilai_minimum']);
                    $question['max'] = $this->number($row['nilai_maksimum']);
                    $this->require($question['max'] > $question['min'], 'Nilai maksimum harus lebih besar daripada nilai minimum.');
                }
                $this->require(mb_strlen($question['description']) <= 1000 && mb_strlen($question['help']) <= 1000, 'Deskripsi dan petunjuk maksimal 1.000 karakter.');
                $this->require((! $type->isText() && $question['active']) || ($questionWeight ?? 0) == 0, 'Pertanyaan teks atau tidak aktif harus berbobot nol.');
                $state['dimensions'][$d]['indicators'][$i]['questions'][] = $question;
                $this->require(count($state['dimensions']) <= 15, 'Maksimal 15 dimensi.');
                $this->require(count($state['dimensions'][$d]['indicators']) <= 20, 'Maksimal 20 indikator per dimensi.');
                $this->require(count($state['dimensions'][$d]['indicators'][$i]['questions']) <= 30, 'Maksimal 30 pertanyaan per indikator.');
                $this->require(count($usedQuestions) <= 200, 'Maksimal 200 pertanyaan per versi.');
            } catch (ValidationException $error) {
                throw ValidationException::withMessages(['file' => "Baris {$number}: ".implode(' ', $error->validator->errors()->all())]);
            }
        }

        $state['mode'] = $this->mode($state['dimensions'], 'dimensi');
        foreach ($state['dimensions'] as &$dimension) {
            $dimension['mode'] = $this->mode($dimension['indicators'], 'indikator '.$dimension['label']);
            foreach ($dimension['indicators'] as &$indicator) {
                $indicator['mode'] = $this->mode($indicator['questions'], 'pertanyaan '.$indicator['label']);
                foreach ($indicator['questions'] as &$question) {
                    unset($question['explicit_weight'], $question['row']);
                }
                unset($question);
                unset($indicator['explicit_weight'], $indicator['row']);
            }
            unset($indicator);
            unset($dimension['explicit_weight'], $dimension['row']);
        }
        unset($dimension);

        try {
            $state = InstrumentBuilderState::normalize($state);
            InstrumentDefinition::validate(InstrumentBuilderState::definition($state));
        } catch (ValidationException $error) {
            $messages = [];
            foreach ($error->validator->errors()->all() as $message) {
                foreach ($questionRows as $code => $number) {
                    if (preg_match('/\b'.preg_quote($code, '/').'\b/u', $message)) {
                        $message = "Baris {$number}: ".$message;
                        break;
                    }
                }
                $messages[] = $message;
            }
            throw ValidationException::withMessages(['file' => $messages]);
        }

        return $state;
    }

    private function findOrAdd(array &$items, string $label, ?float $weight, string $children, int $row): int
    {
        $index = array_search($label, array_column($items, 'label'), true);
        if ($index !== false) {
            $previous = $items[$index]['explicit_weight'];
            $this->require($weight === null || $previous === null || $previous === $weight, 'Bobot untuk '.$label.' tidak konsisten antarbaris.');
            if ($previous === null && $weight !== null) {
                $items[$index]['explicit_weight'] = $weight;
                $items[$index]['weight'] = $weight;
                $items[$index]['row'] = $row;
            }

            return $index;
        }

        $items[] = [
            'code' => InstrumentBuilderState::code($label, array_column($items, 'code')),
            'label' => $label,
            'weight' => $weight ?? 0,
            'explicit_weight' => $weight,
            'row' => $row,
            'mode' => 'auto',
            $children => [],
        ];

        return count($items) - 1;
    }

    private function mode(array $items, string $group): string
    {
        $specified = count(array_filter($items, fn (array $item): bool => $item['explicit_weight'] !== null));
        if ($specified === 0) {
            return 'auto';
        }
        foreach ($items as $item) {
            $this->require($item['explicit_weight'] !== null, 'Baris '.$item['row'].': lengkapi seluruh bobot '.$group.' atau kosongkan semuanya untuk mode otomatis.');
        }

        return 'manual';
    }

    private function type(string $value): QuestionType
    {
        if ($value === '') {
            return QuestionType::Likert;
        }
        if (mb_strtolower($value) === 'pilihan ganda') {
            return QuestionType::MultipleChoice;
        }
        foreach (QuestionType::cases() as $type) {
            if (in_array(mb_strtolower($value), [$type->value, mb_strtolower($type->label())], true)) {
                return $type;
            }
        }
        throw ValidationException::withMessages(['file' => 'Jenis jawaban tidak dikenal. Gunakan likert, numeric, single_choice, multiple_choice, short_text, long_text, atau yes_no.']);
    }

    private function options(QuestionType $type, string $value): array
    {
        if ($value === '') {
            $defaults = InstrumentBuilderState::options($type->value);
            $this->require($defaults !== [], 'Isi opsi jawaban dalam format Label=skor, dipisahkan tanda |.');

            return $defaults;
        }

        $options = [];
        foreach (explode('|', $value) as $item) {
            $pair = explode('=', $item);
            $this->require(count($pair) === 2, 'Format opsi jawaban harus Label=skor.');
            $label = $this->label(trim($pair[0]));
            $options[] = [
                'code' => InstrumentBuilderState::code($label, array_column($options, 'code')),
                'label' => $label,
                'score' => $this->number(trim($pair[1])),
            ];
        }
        $this->require(count($options) >= 2 && count($options) <= 30, 'Opsi jawaban harus berjumlah 2 sampai 30.');
        $this->require($type !== QuestionType::Boolean || count($options) === 2, 'Ya/Tidak membutuhkan tepat dua opsi.');

        return $options;
    }

    private function label(string $value): string
    {
        $this->require($value !== '' && mb_strlen($value) <= 255, 'Dimensi, indikator, pertanyaan, dan label opsi wajib diisi (maksimal 255 karakter).');

        return $value;
    }

    private function weight(string $value): ?float
    {
        if ($value === '') {
            return null;
        }
        $weight = $this->number($value);
        $this->require($weight >= 0 && $weight <= 100, 'Bobot harus antara 0 dan 100.');

        return $weight;
    }

    private function number(string $value): float
    {
        $this->require(is_numeric($value) && is_finite((float) $value) && abs((float) $value) <= 100000, 'Nilai angka tidak valid.');

        return (float) $value;
    }

    private function boolean(string $value, bool $default): bool
    {
        if ($value === '') {
            return $default;
        }
        $normalized = mb_strtolower($value);
        $this->require(in_array($normalized, ['ya', 'tidak', '1', '0', 'true', 'false'], true), 'Gunakan Ya atau Tidak untuk kolom pilihan biner.');

        return in_array($normalized, ['ya', '1', 'true'], true);
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['file' => $message]);
        }
    }
}
