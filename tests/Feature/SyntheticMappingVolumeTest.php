<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\CompletionMonitoring;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReviewerCredentials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class SyntheticMappingVolumeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_five_hundred_pair_batch_maps_and_monitors_consistently(): void
    {
        $scenario = new AssessmentScenario;
        $people = Employee::factory()->count(24)->create([
            'position_id' => $scenario->employee->position_id,
            'organizational_unit_id' => $scenario->employee->organizational_unit_id,
        ]);
        $scenario->period->update(['scope_employee_ids' => [$scenario->employee->id, ...$people->modelKeys()]]);
        $period = app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        $entries = app(ReviewerCredentials::class)->issue($scenario->hr, $period->id, [
            'type' => 'external_unidentified', 'quantity' => 20,
        ], (string) Str::uuid());

        $rows = [];
        $participants = $period->participants()->pluck('id');
        foreach ($entries as $entry) {
            foreach ($participants as $participant) {
                $rows[] = [
                    'reviewer_account_id' => $entry['account']->id,
                    'period_employee_id' => $participant,
                    'reviewer_category_id' => $scenario->category->id,
                ];
            }
        }
        $mapping = app(AssignmentMapping::class);
        $this->assertCount(500, $mapping->preview($scenario->hr, $period->id, $rows));
        $this->assertSame(500, $mapping->confirm($scenario->hr, $period->id, $rows));
        $this->assertSame(0, $mapping->confirm($scenario->hr, $period->id, $rows));

        $summary = app(CompletionMonitoring::class)->summary($scenario->hr, $period);
        $this->assertSame(25, $summary['participants']);
        $this->assertSame(500, $summary['incomplete']);
        $this->assertSame(25, $summary['below_threshold']);
    }
}
