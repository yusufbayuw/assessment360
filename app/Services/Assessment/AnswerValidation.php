<?php

namespace App\Services\Assessment;

use App\Enums\QuestionType;
use Illuminate\Validation\ValidationException;

class AnswerValidation
{
    public function normalize(array $definition, #[\SensitiveParameter] array $raw, bool $final): array
    {
        $questions = InstrumentDefinition::questions($definition);
        $mismatched = array_diff(array_keys($raw), array_keys($questions));
        if ($mismatched) {
            throw ValidationException::withMessages(['answers' => 'Ada pertanyaan di luar instrumen penugasan ini.']);
        }
        $answers = [];
        $errors = [];
        foreach ($questions as $code => $question) {
            $value = $raw[$code] ?? null;
            if ($value === '' || $value === null || $value === []) {
                if ($final && $question['required']) {
                    $errors["answers.{$code}"] = 'Jawaban wajib diisi.';
                }

                continue;
            }
            if ($value === InstrumentDefinition::NOT_APPLICABLE && $question['allow_na']) {
                $answers[$code] = $value;

                continue;
            }

            $value = $this->validateValue($question, $value);
            if ($value === null) {
                $errors["answers.{$code}"] = 'Jawaban di luar pilihan atau rentang yang diizinkan.';
            } else {
                $answers[$code] = $value;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $answers;
    }

    private function validateValue(array $question, #[\SensitiveParameter] mixed $value): mixed
    {
        $type = QuestionType::from($question['type']);
        if ($type === QuestionType::Number) {
            return is_numeric($value) && is_finite((float) $value) && $value >= $question['min'] && $value <= $question['max']
                ? (float) $value
                : null;
        }

        if ($type->isText()) {
            return is_string($value) && mb_strlen($value) <= ($type === QuestionType::ShortText ? 255 : 4000) ? $value : null;
        }

        $options = array_column($question['options'], 'code');
        if ($type === QuestionType::MultipleChoice) {
            if (! is_array($value) || count($value) > count($options)) {
                return null;
            }
            foreach ($value as $item) {
                if (! is_string($item) || ! in_array($item, $options, true)) {
                    return null;
                }
            }

            return array_values(array_intersect($options, $value));
        }

        return is_string($value) && in_array($value, $options, true) ? $value : null;
    }
}
