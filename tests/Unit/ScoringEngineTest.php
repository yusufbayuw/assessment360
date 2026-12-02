<?php

namespace Tests\Unit;

use App\Services\Assessment\InstrumentDefinition;
use App\Services\Assessment\ScoringEngine;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssessmentScenario;

class ScoringEngineTest extends TestCase
{
    public function test_weighted_reverse_and_not_applicable_scores_are_deterministic(): void
    {
        $definition = AssessmentScenario::definition();
        $questions = &$definition[0]['indicators'][0]['questions'];
        $questions[0]['weight'] = 25;
        $questions[] = [
            'code' => 'independent', 'type' => 'likert', 'weight' => 75, 'active' => true,
            'reverse' => true, 'required' => false,
            'options' => [['code' => 'low', 'score' => 1], ['code' => 'high', 'score' => 5]],
        ];
        $engine = new ScoringEngine;

        $this->assertSame(25.0, $engine->grade($definition, ['helps' => 5, 'independent' => 'high'], 'strict')['overall']);
        $this->assertSame(75.0, $engine->grade($definition, ['helps' => 4, 'independent' => InstrumentDefinition::NOT_APPLICABLE], 'strict')['overall']);
        $this->assertNull($engine->grade($definition, ['helps' => 4], 'strict')['overall']);
        $this->assertSame(75.0, $engine->grade($definition, ['helps' => 4], 'omit_optional')['overall']);
        $this->assertFalse($engine->grade($definition, [], 'strict')['complete']);
    }
}
