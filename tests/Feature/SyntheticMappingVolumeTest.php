<?php

namespace Tests\Feature;

use App\Enums\PeriodStatus;
use App\Enums\ResultStatus;
use App\Models\AggregateResult;
use App\Models\Employee;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\CompletionMonitoring;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReportCatalog;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerSubmissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class SyntheticMappingVolumeTest extends TestCase
{
    use RefreshDatabase;

    public function test_five_thousand_assignments_support_mapping_monitoring_and_publication(): void
    {
        $scenario = new AssessmentScenario;
        $people = Employee::factory()->count(499)->create([
            'position_id' => $scenario->employee->position_id,
            'organizational_unit_id' => $scenario->employee->organizational_unit_id,
        ]);
        $scenario->period->update(['scope_employee_ids' => [$scenario->employee->id, ...$people->modelKeys()]]);
        $period = app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        $entries = app(ReviewerCredentials::class)->issue($scenario->hr, $period->id, [
            'type' => 'external_unidentified', 'quantity' => 10,
        ], (string) Str::uuid());

        $rows = [];
        $participants = $period->participants()->orderBy('id')->pluck('id');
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
        foreach (array_chunk($rows, 1000) as $batch) {
            $this->assertCount(1000, $mapping->preview($scenario->hr, $period->id, $batch));
            $this->assertSame(1000, $mapping->confirm($scenario->hr, $period->id, $batch));
            $this->assertSame(0, $mapping->confirm($scenario->hr, $period->id, $batch));
        }

        app(PeriodLifecycle::class)->advance($period->id);
        $submissions = app(ReviewerSubmissions::class);
        $eligible = $participants->take(100);
        $partial = $participants->slice(100, 50);
        foreach (array_slice($entries, 0, 3) as $index => $entry) {
            $reviewer = $entry['account'];
            $targets = $index === 0 ? $eligible->merge($partial) : $eligible;
            foreach ($reviewer->assignments()->whereIn('period_employee_id', $targets)->get() as $assignment) {
                $submissions->saveDraft($reviewer, $assignment->id, 0, ['helps' => 4], review: true);
                $submissions->submit($reviewer, $assignment->id, 1);
            }
        }

        $summary = app(CompletionMonitoring::class)->summary($scenario->hr, $period);
        $this->assertSame(500, $summary['participants']);
        $this->assertSame(5000, $summary['assignments']);
        $this->assertSame(350, $summary['complete']);
        $this->assertSame(4650, $summary['incomplete']);
        $this->assertSame(400, $summary['below_threshold']);
        $this->assertSame(5000, iterator_count(app(ReportCatalog::class)->records($scenario->hr, 'completion', ['period_id' => $period->id])));

        $this->travelTo($period->ends_at);
        app(PeriodLifecycle::class)->advance($period->id);
        app(ResultPublication::class)->process($scenario->hr, $period->id);
        app(ResultPublication::class)->publish($scenario->hr, $period->id);

        $results = AggregateResult::published()->where('assessment_period_id', $period->id)->get();
        $this->assertCount(500, $results);
        $this->assertCount(100, $results->where('report.overall.status', ResultStatus::Valid->value));
        $this->assertCount(50, $results->where('report.overall.status', ResultStatus::Suppressed->value));
        $this->assertCount(350, $results->where('report.overall.status', ResultStatus::Missing->value));
        $this->assertSame(500, iterator_count(app(ReportCatalog::class)->records($scenario->hr, 'aggregates', ['period_id' => $period->id])));

        app(PeriodLifecycle::class)->archive($scenario->hr, $period->id);
        $this->assertSame(PeriodStatus::Archived, $period->fresh()->status);
    }
}
