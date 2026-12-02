<?php

namespace App\Services\Assessment;

use App\Enums\QuestionType;

class ScoringEngine
{
    public const VERSION = 1;

    public function grade(array $definition, #[\SensitiveParameter] array $answers, string $missingPolicy): array
    {
        $dimensions = [];
        $indicators = [];
        $overall = [];
        $complete = true;
        $allNotApplicable = true;

        foreach ($definition as $dimension) {
            if ($dimension['weight'] <= 0) {
                continue;
            }
            $dimensionScores = [];
            foreach ($dimension['indicators'] as $indicator) {
                if ($indicator['weight'] <= 0) {
                    continue;
                }
                $questionScores = [];
                $hasUnexpectedMissing = false;
                foreach ($indicator['questions'] as $question) {
                    if (! $question['active'] || $question['weight'] <= 0) {
                        continue;
                    }
                    $value = $answers[$question['code']] ?? null;
                    if ($value === InstrumentDefinition::NOT_APPLICABLE) {
                        continue;
                    }
                    $allNotApplicable = false;
                    if ($value === null) {
                        $hasUnexpectedMissing = $hasUnexpectedMissing || $question['required'] || $missingPolicy === 'strict';

                        continue;
                    }
                    $questionScores[] = [$this->normalize($question, $value), $question['weight']];
                }
                $indicatorScore = $hasUnexpectedMissing ? null : $this->weighted($questionScores);
                $complete = $complete && $indicatorScore !== null;
                $indicators[$dimension['code'].'.'.$indicator['code']] = ['label' => $indicator['label'], 'score' => $indicatorScore];

                if ($indicatorScore !== null) {
                    $dimensionScores[] = [$indicatorScore, $indicator['weight']];
                }
            }
            $dimensionScore = $this->weighted($dimensionScores);
            $dimensions[$dimension['code']] = ['label' => $dimension['label'], 'score' => $dimensionScore];
            if ($dimensionScore !== null) {
                $overall[] = [$dimensionScore, $dimension['weight']];
            }
        }

        return [
            'overall' => $this->weighted($overall),
            'dimensions' => $dimensions,
            'indicators' => $indicators,
            'complete' => $complete && $overall !== [],
            'all_not_applicable' => $allNotApplicable,
        ];
    }

    private function normalize(array $question, #[\SensitiveParameter] mixed $value): float
    {
        if (QuestionType::from($question['type']) === QuestionType::Number) {
            $start = $question['min'];
            $end = $question['max'];
            $points = $value;
        } else {
            $scores = array_column($question['options'], 'score', 'code');
            $start = min($scores);
            $end = max($scores);
            $selected = array_map(fn (string $option): float => (float) $scores[$option], (array) $value);
            $points = array_sum($selected) / count($selected);
        }
        $normalized = 100 * ($points - $start) / ($end - $start);

        return ($question['reverse'] ?? false) ? 100 - $normalized : $normalized;
    }

    /** @param list<array{float, float|int|string}> $scores */
    private function weighted(array $scores): ?float
    {
        $weight = array_sum(array_column($scores, 1));

        return $weight > 0
            ? array_sum(array_map(fn (array $score): float => $score[0] * $score[1], $scores)) / $weight
            : null;
    }
}
