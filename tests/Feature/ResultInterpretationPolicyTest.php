<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Enums\ResultStatus;
use App\Filament\Resources\AggregateResultResource;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Filament\Resources\Pages\ManageAssessmentPeriods;
use App\Models\AggregateResult;
use App\Models\Employee;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\PublishedAnalytics;
use App\Services\Assessment\ReportCatalog;
use App\Services\Assessment\ResultInterpretationPolicy;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerSubmissions;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class ResultInterpretationPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const array POLICY = [
        'bands' => [
            ['label' => 'Melampaui QA', 'minimum_score' => 80],
            ['label' => 'Memadai QA', 'minimum_score' => 60],
            ['label' => 'Perlu pengembangan QA', 'minimum_score' => 0],
        ],
        'target' => 75,
        'self_comparison' => 'others',
        'unit_minimum' => 4,
    ];

    public function test_policy_ranges_are_complete_unique_and_optional(): void
    {
        $this->assertNull(ResultInterpretationPolicy::normalize(ResultInterpretationPolicy::DEFAULTS));
        $policy = ResultInterpretationPolicy::normalize(self::POLICY);
        $this->assertSame([0.0, 60.0, 80.0], array_column($policy['bands'], 'minimum_score'));
        foreach ([[0, 'Perlu pengembangan QA'], [59.99, 'Perlu pengembangan QA'], [60, 'Memadai QA'], [79.99, 'Memadai QA'], [80, 'Melampaui QA'], [100, 'Melampaui QA']] as [$score, $expected]) {
            $result = ResultInterpretationPolicy::interpret(['overall' => ['status' => 'valid', 'score' => $score], 'categories' => []], $policy);
            $this->assertSame($expected, $result['band']);
            $this->assertSame($score >= 75, $result['target_met']);
        }
        foreach ([
            ['bands' => [['label' => 'QA', 'minimum_score' => 1]]],
            ['bands' => [['label' => 'QA', 'minimum_score' => 0], ['label' => 'qa ', 'minimum_score' => 30]]],
            ['bands' => [['label' => 'QA', 'minimum_score' => 0], ['label' => 'Other', 'minimum_score' => 0]]],
            ['target' => 100.01],
            ['target' => 50.123],
            ['unit_minimum' => 2],
            ['self_comparison' => 'unknown'],
        ] as $invalid) {
            try {
                ResultInterpretationPolicy::normalize($invalid);
                $this->fail('Invalid interpretation policy accepted.');
            } catch (ValidationException $error) {
                $this->assertNotEmpty($error->errors());
            }
        }
    }

    public function test_native_draft_edit_audit_and_freeze(): void
    {
        $scenario = new AssessmentScenario;
        $period = $scenario->period;
        $this->assertNull($period->result_interpretation_policy);
        $this->actingAs($scenario->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ManageAssessmentPeriods::class)->mountAction(TestAction::make('edit')->table($period))
            ->fillForm(['result_interpretation_policy' => self::POLICY])
            ->callMountedAction()->assertHasNoActionErrors();
        $period->refresh();
        $this->assertEquals(ResultInterpretationPolicy::normalize(self::POLICY), $period->result_interpretation_policy);
        $this->assertDatabaseHas('audit_entries', ['event' => 'period.interpretation_policy_changed', 'subject_id' => $period->id, 'actor_id' => $scenario->hr->id]);
        $copy = app(PeriodLifecycle::class)->duplicate($scenario->hr, $period->id, [
            'name' => 'Salinan QA', 'starts_at' => now()->addHour(), 'ends_at' => now()->addDay(),
        ])['period'];
        $this->assertSame($period->result_interpretation_policy, $copy->result_interpretation_policy);
        $analyst = User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]);
        $this->actingAs($analyst, 'web');
        try {
            AssessmentPeriodResource::persist(['result_interpretation_policy' => null], $period);
            $this->fail('Analyst changed policy.');
        } catch (AuthorizationException) {
            $this->assertSame($period->result_interpretation_policy, $period->fresh()->result_interpretation_policy);
        }
        app(PeriodLifecycle::class)->schedule($scenario->hr, $period->id);
        $this->assertSame(PeriodStatus::Scheduled, $period->fresh()->status);
        $this->actingAs($scenario->hr, 'web');
        $component = Livewire::test(ManageAssessmentPeriods::class)->mountAction(TestAction::make('viewInterpretation')->table($period->fresh()));
        $this->assertStringContainsString('Memadai QA', $component->instance()->getSchema($component->instance()->getMountedActionSchemaName())->toHtml());
        $this->expectException(ValidationException::class);
        $period->fresh()->update(['result_interpretation_policy' => null]);
    }

    public function test_published_report_uses_frozen_interpretation_without_changing_scores_or_weakening_unit_privacy(): void
    {
        $scenario = new AssessmentScenario;
        $others = Employee::factory()->count(2)->create([
            'organizational_unit_id' => $scenario->employee->organizational_unit_id,
            'position_id' => $scenario->employee->position_id,
        ]);
        $period = $scenario->period;
        $period->update([
            'scope_employee_ids' => [$scenario->employee->id, ...$others->modelKeys()],
            'result_interpretation_policy' => self::POLICY,
        ]);
        $lifecycle = app(PeriodLifecycle::class);
        $lifecycle->schedule($scenario->hr, $period->id);
        $lifecycle->advance($period->id);
        $participants = $period->participants()->pluck('id');
        $accounts = app(ReviewerCredentials::class)->issue($scenario->hr, $period->id, ['type' => 'external_unidentified', 'quantity' => 3], (string) Str::uuid());
        foreach ($accounts as $entry) {
            $account = $entry['account'];
            app(AssignmentMapping::class)->confirm($scenario->hr, $period->id, $participants->map(fn (int $id): array => [
                'reviewer_account_id' => $account->id, 'period_employee_id' => $id, 'reviewer_category_id' => $scenario->category->id,
            ])->all());
            foreach ($account->assignments()->get() as $assignment) {
                app(ReviewerSubmissions::class)->saveDraft($account, $assignment->id, 0, ['helps' => 4], review: true);
                app(ReviewerSubmissions::class)->submit($account, $assignment->id, 1);
            }
        }
        $this->travelTo($period->ends_at);
        $lifecycle->advance($period->id);
        $publication = app(ResultPublication::class);
        $publication->process($scenario->hr, $period->id);
        $result = AggregateResult::where('assessment_period_id', $period->id)->firstOrFail();
        $checksum = $result->checksum;
        $snapshot = $result->report;
        $this->assertFalse(AggregateResult::published()->exists());
        $publication->publish($scenario->hr, $period->id);
        $this->assertEquals(75, $snapshot['overall']['score']);
        $this->actingAs($scenario->hr);
        $this->get(AggregateResultResource::getUrl('view', ['record' => $result], panel: 'admin'))
            ->assertOk()->assertSee('Memadai QA')->assertSee('Mencapai target');
        $catalog = app(ReportCatalog::class);
        $items = collect($catalog->summary($scenario->hr, 'individual', ['result_id' => $result->id])['items'])->keyBy('label');
        $this->assertSame('Memadai QA', $items['Predikat berdasarkan kebijakan periode']['value']);
        $this->assertSame('75,00 / 100 · Mencapai target', $items['Target skor']['value']);
        $rows = iterator_to_array($catalog->records($scenario->hr, 'individual', ['result_id' => $result->id]));
        $this->assertContains('Predikat: Memadai QA', array_column($rows, 3));
        $this->assertContains('Mencapai target', array_column($rows, 4));
        $unit = app(PublishedAnalytics::class)->unitSummaries($scenario->hr, $period->fresh())->first();
        $this->assertSame(ResultStatus::Suppressed->value, $unit['status']);
        $this->assertNull($unit['score']);
        $stale = $period->fresh();
        $stale->result_interpretation_policy = ['unit_minimum' => 3];
        $this->assertSame(ResultStatus::Suppressed->value, app(PublishedAnalytics::class)->unitSummaries($scenario->hr, $stale)->first()['status']);
        $unitRows = iterator_to_array($catalog->records($scenario->hr, 'unit', ['period_id' => $period->id]));
        $this->assertSame(ResultStatus::Suppressed->label(), $unitRows[0][1]);
        $this->assertNull($unitRows[0][2]);
        $this->assertSame($checksum, $result->fresh()->checksum);
        $this->assertSame($snapshot, $result->fresh()->report);
    }

    public function test_self_comparison_uses_only_valid_released_scores_and_never_interprets_missing_results(): void
    {
        $report = [
            'overall' => ['status' => 'valid', 'score' => 80],
            'self_gap' => -30,
            'categories' => [
                ['attributable_self' => true, 'weight' => 20, 'status' => 'valid', 'score' => 50],
                ['attributable_self' => false, 'weight' => 60, 'status' => 'valid', 'score' => 100],
                ['attributable_self' => false, 'weight' => 20, 'status' => 'valid', 'score' => 50],
            ],
        ];
        $policy = ResultInterpretationPolicy::normalize(self::POLICY);
        $this->assertSame(-37.5, ResultInterpretationPolicy::interpret($report, $policy)['self_gap']);
        $this->assertSame(-30, ResultInterpretationPolicy::interpret($report, null)['self_gap']);
        $this->assertNull(ResultInterpretationPolicy::interpret($report, ['self_comparison' => 'none'])['self_gap']);
        $report['categories'][1]['status'] = 'suppressed';
        $this->assertNull(ResultInterpretationPolicy::interpret($report, $policy)['self_gap']);
        $report['overall']['status'] = 'suppressed';
        $report['overall']['score'] = null;
        $interpretation = ResultInterpretationPolicy::interpret($report, $policy);
        $this->assertNull($interpretation['band']);
        $this->assertNull($interpretation['target_met']);
        $this->assertNull($interpretation['self_gap']);
    }
}
