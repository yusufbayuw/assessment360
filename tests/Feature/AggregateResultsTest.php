<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Enums\ResultStatus;
use App\Filament\Pages\CompletionProgress;
use App\Filament\Pages\ProcessResults;
use App\Filament\Pages\UnitAnalytics;
use App\Filament\Resources\AggregateResultResource;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\ReviewerCategory;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\CompletionMonitoring;
use App\Services\Assessment\InstrumentDefinition;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\PublishedAnalytics;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerSubmissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class AggregateResultsTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_scores_require_explicit_publication_and_are_immutable(): void
    {
        $scenario = new AssessmentScenario;
        $this->open($scenario);
        $this->responses($scenario, $scenario->category->id, [3, 4, 5]);
        $metrics = app(CompletionMonitoring::class)->summary($scenario->hr, $scenario->period->fresh());
        $this->assertSame(3, $metrics['complete']);
        $this->assertSame(3, $metrics['categories'][0]['complete']);
        $result = $this->process($scenario);
        $this->assertSame(PeriodStatus::Finalized, $scenario->period->fresh()->status);
        $this->assertSame(75.0, (float) $result->report['overall']['score']);
        $this->assertFalse(Gate::forUser($scenario->hr)->allows('view', $result));
        $this->actingAs($scenario->hr)->get(AggregateResultResource::getUrl('view', ['record' => $result], panel: 'admin'))->assertNotFound();
        $this->get(ProcessResults::getUrl(panel: 'admin'))->assertOk()->assertSee('Setujui Publikasi');

        app(ResultPublication::class)->publish($scenario->hr, $scenario->period->id);
        $this->assertTrue(Gate::forUser($scenario->hr)->allows('view', $result->fresh()));
        $this->get(AggregateResultResource::getUrl('view', ['record' => $result], panel: 'admin'))->assertOk()->assertSee('75,00')->assertDontSee('Teks privat');
        $this->get(UnitAnalytics::getUrl(panel: 'admin'))->assertOk()->assertSee('Disembunyikan');
        $this->get(CompletionProgress::getUrl(panel: 'admin'))->assertOk()->assertDontSee('Teks privat');
        try {
            app(ResultPublication::class)->publish($scenario->hr, $scenario->period->id);
            $this->fail('Publikasi yang sama tidak boleh berulang.');
        } catch (ValidationException) {
            $this->assertSame(1, AggregateResult::count());
        }
        $this->expectException(\DomainException::class);
        $result->update(['report' => []]);
    }

    public function test_unreleased_categories_cannot_be_inferred_from_totals_or_unit_analytics(): void
    {
        $scenario = new AssessmentScenario;
        $other = ReviewerCategory::factory()->create(['name' => 'Atasan']);
        $scenario->period->scoringPolicy->update(['categories' => [
            ['reviewer_category_id' => $scenario->category->id, 'weight' => 60, 'minimum' => 3],
            ['reviewer_category_id' => $other->id, 'weight' => 40, 'minimum' => 3],
        ]]);
        $scenario->period->instrumentRules()->create([
            'position_id' => $scenario->employee->position_id,
            'reviewer_category_id' => $other->id,
            'instrument_version_id' => $scenario->version->id,
        ]);
        $this->open($scenario);
        $this->responses($scenario, $scenario->category->id, [3, 4, 5]);
        $this->responses($scenario, $other->id, [2]);

        $result = $this->process($scenario);
        app(ResultPublication::class)->publish($scenario->hr, $scenario->period->id);
        $this->assertSame(75.0, (float) $result->report['categories'][$scenario->category->id]['score']);
        $this->assertSame(ResultStatus::Suppressed->value, $result->report['categories'][$other->id]['status']);
        $this->assertNull($result->report['categories'][$other->id]['score']);
        $this->assertNull($result->report['overall']['score']);
        $this->assertNull($result->report['self_gap']);
        $this->assertSame([], $result->report['overall']['dimensions']);
        $this->assertNull(app(PublishedAnalytics::class)->unitSummaries($scenario->hr, $scenario->period->fresh())->first()['score']);
    }

    public function test_not_applicable_is_not_zero_and_missing_permissions_are_enforced(): void
    {
        $scenario = new AssessmentScenario;
        $this->open($scenario);
        $this->responses($scenario, $scenario->category->id, array_fill(0, 3, InstrumentDefinition::NOT_APPLICABLE));
        $result = $this->process($scenario);
        $this->assertSame(ResultStatus::NotApplicable->value, $result->report['overall']['status']);
        $this->assertNull($result->report['overall']['score']);

        app(ResultPublication::class)->publish($scenario->hr, $scenario->period->id);
        $url = AggregateResultResource::getUrl('view', ['record' => $result], panel: 'admin');
        $monitor = User::factory()->create(['role' => AdminRole::Monitor, 'active' => true]);
        $this->actingAs($monitor)->get($url)->assertForbidden();
        ApplicationSetting::create(['enabled_modules' => ['monitoring']]);
        $this->actingAs($scenario->hr)->get($url)->assertForbidden();
    }

    private function open(AssessmentScenario $scenario): void
    {
        app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        app(PeriodLifecycle::class)->advance($scenario->period->id);
    }

    private function responses(AssessmentScenario $scenario, int $categoryId, array $values): void
    {
        $entries = app(ReviewerCredentials::class)->issue($scenario->hr, $scenario->period->id, [
            'type' => 'external_unidentified', 'quantity' => count($values),
        ], (string) Str::uuid());

        foreach ($entries as $index => $entry) {
            $reviewer = $entry['account'];
            app(AssignmentMapping::class)->confirm($scenario->hr, $scenario->period->id, [[
                'reviewer_account_id' => $reviewer->id,
                'period_employee_id' => $scenario->period->participants()->value('id'),
                'reviewer_category_id' => $categoryId,
            ]]);
            $assignment = $reviewer->assignments()->first();
            $submissions = app(ReviewerSubmissions::class);
            $submissions->saveDraft($reviewer, $assignment->id, 0, ['helps' => $values[$index], 'comment' => 'Teks privat'], review: true);
            $submissions->submit($reviewer, $assignment->id, 1);
        }
    }

    private function process(AssessmentScenario $scenario): AggregateResult
    {
        $this->travelTo($scenario->period->ends_at);
        app(PeriodLifecycle::class)->advance($scenario->period->id);
        app(ResultPublication::class)->process($scenario->hr, $scenario->period->id);

        return AggregateResult::where('assessment_period_id', $scenario->period->id)->firstOrFail();
    }
}
