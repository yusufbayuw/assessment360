<?php

namespace Tests\Feature;

use App\Enums\ResultStatus;
use App\Filament\Resources\AggregateResultResource;
use App\Filament\Resources\Pages\ManageReviewerCategories;
use App\Models\AggregateResult;
use App\Models\AuditEntry;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\CategoryPrivacy;
use App\Services\Assessment\CompletionMonitoring;
use App\Services\Assessment\InstrumentDefinition;
use App\Services\Assessment\MasterSpreadsheet;
use App\Services\Assessment\ParticipantPlans;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReportCatalog;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerSubmissions;
use App\Services\Assessment\ScoringConfiguration;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class ConfigurableCategoryPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_master_defaults_are_editable_audited_and_legacy_import_preserves_them(): void
    {
        $s = new AssessmentScenario;
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ManageReviewerCategories::class)
            ->callAction('create', data: [
                'code' => 'MANAGER-QA', 'name' => 'Atasan QA', 'is_self' => false, 'active' => true,
                'default_weight' => 45, 'default_minimum' => 1, 'anonymous' => true, 'anonymity_threshold' => 2,
            ])->assertHasNoActionErrors();
        $category = ReviewerCategory::where('code', 'MANAGER-QA')->firstOrFail();
        $expected = ['weight' => 45.0, 'minimum' => 1, 'anonymous' => true, 'anonymity_threshold' => 2];
        $this->assertSame($expected, $category->policyDefaults());
        $this->assertDatabaseHas('audit_entries', ['event' => 'category.policy_defaults_saved', 'actor_id' => $s->hr->id, 'subject_id' => $category->id]);
        $master = app(MasterSpreadsheet::class);
        $legacyRow = ['row' => 2, 'kode' => 'MANAGER-QA', 'nama' => 'Atasan Baru QA', 'penilaian_diri' => 'Tidak', 'aktif' => 'Ya'];
        $this->assertSame(1, $master->apply($s->hr, 'categories', [$legacyRow]));
        $this->assertSame($expected, $category->fresh()->policyDefaults());
        $explicit = [...$legacyRow, 'bobot_default' => '35', 'minimum_penilai_default' => '1', 'anonim_default' => 'Tidak'];
        $this->assertSame(1, $master->apply($s->hr, 'categories', [$explicit]));
        $this->assertSame(['weight' => 35.0, 'minimum' => 1, 'anonymous' => false, 'anonymity_threshold' => null], $category->fresh()->policyDefaults());
        $audit = AuditEntry::where('event', 'category.policy_defaults_saved')->where('subject_id', $category->id)->latest('id')->firstOrFail();
        $this->assertSame(2, json_decode($audit->context['before'], true)['anonymity_threshold']);
        $this->assertFalse(json_decode($audit->context['after'], true)['anonymous']);
        $this->assertContains('ambang_anonimitas_default', $master->headers('categories'));
        $this->assertContains('ambang_anonimitas_default', $master->optionalHeaders('categories'));

        try {
            $master->preview($s->hr, 'categories', [[...$explicit, 'anonim_default' => 'Ya', 'ambang_anonimitas_default' => '1']]);
            $this->fail('Anonymous threshold one must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('file', $e->errors());
        }
        $self = ReviewerCategory::factory()->create(['is_self' => true, 'default_weight' => 10]);
        $this->assertSame(['weight' => 10.0, 'minimum' => 1, 'anonymous' => false, 'anonymity_threshold' => null], $self->policyDefaults());
    }

    public function test_weighted_self_and_nonanonymous_single_supervisor_release_under_frozen_participant_policy(): void
    {
        $s = new AssessmentScenario;
        $manager = ReviewerCategory::factory()->create(['name' => 'Atasan QA', 'anonymous' => false, 'default_minimum' => 1, 'default_weight' => 45]);
        $self = ReviewerCategory::factory()->create(['name' => 'Diri QA', 'is_self' => true, 'default_weight' => 10]);
        $peer = $s->category;
        $peer->update(['default_weight' => 45, 'default_minimum' => 1, 'anonymity_threshold' => 2]);
        $rows = array_map(fn (ReviewerCategory $category): array => [
            'reviewer_category_id' => $category->id, ...$category->policyDefaults(), 'instrument_version_id' => $s->version->id,
        ], [$peer, $manager, $self]);
        $policy = $s->period->scoringPolicy;
        $policy->update(['categories' => $rows]);
        $plans = app(ParticipantPlans::class);
        $data = $plans->template($s->hr, $policy->id);
        $this->assertSame(1, $plans->save($s->hr, $s->period->id, [$s->employee->id], $data, $policy->id));

        // Edit master and template after copying; the saved participant override is independent.
        $peer->update(['anonymity_threshold' => 5, 'default_weight' => 60]);
        $policy->update(['categories' => [[...$rows[0], 'weight' => 100, 'anonymity_threshold' => 5]]]);
        $this->open($s);
        $participant = $s->period->participants()->firstOrFail();
        $frozen = $participant->frozen_configuration;
        $this->assertSame(2, $frozen['categories'][$peer->id]['anonymity_threshold']);
        $this->assertSame(1, $frozen['categories'][$peer->id]['minimum']);
        $this->assertEquals(10, $frozen['categories'][$self->id]['weight']);
        $this->assertFalse($frozen['categories'][$manager->id]['anonymous']);
        $peer->update(['anonymity_threshold' => 9]);
        $manager->update(['anonymous' => true, 'anonymity_threshold' => 7]);
        $this->assertSame($frozen, $participant->fresh()->frozen_configuration);
        $this->assertSame(3, app(CompletionMonitoring::class)->summary($s->hr, $s->period->fresh())['below_threshold']);
        $this->responses($s, $peer->id, [3]);
        $this->assertSame(3, app(CompletionMonitoring::class)->summary($s->hr, $s->period->fresh())['below_threshold']);
        $this->responses($s, $peer->id, [5]);
        $this->assertSame(2, app(CompletionMonitoring::class)->summary($s->hr, $s->period->fresh())['below_threshold']);
        $this->responses($s, $manager->id, [5]);
        $this->responses($s, $self->id, [1], self: true);
        $this->assertSame(0, app(CompletionMonitoring::class)->summary($s->hr, $s->period->fresh())['below_threshold']);
        $result = $this->process($s);
        $this->assertEquals(78.75, $result->report['overall']['score']);
        $this->assertEquals(75, $result->report['categories'][$peer->id]['score']);
        $this->assertEquals(100, $result->report['categories'][$manager->id]['score']);
        $this->assertEquals(0, $result->report['categories'][$self->id]['score']);
        $this->assertEquals(-78.75, $result->report['self_gap']);
        $this->assertFalse($result->report['categories'][$manager->id]['anonymous']);
        $this->assertSame(2, $result->report['categories'][$peer->id]['anonymity_threshold']);
        $this->assertTrue($result->report['categories'][$self->id]['attributable_self']);
        $this->assertStringNotContainsString('Rahasia sintetis', json_encode($result->report));

        $this->actingAs($s->hr)->get(AggregateResultResource::getUrl('view', ['record' => $result], panel: 'admin'))
            ->assertOk()->assertSee('Tidak anonim')->assertSee('Ambang 2 memiliki risiko identifikasi lebih tinggi')->assertDontSee('Rahasia sintetis');
        $export = iterator_to_array(app(ReportCatalog::class)->records($s->hr, 'individual', ['result_id' => $result->id]));
        $this->assertStringContainsString('Atasan QA (tidak anonim)', json_encode($export));
        $this->assertStringContainsString('Rekan Sejawat (anonim, ambang 2)', json_encode($export));
        $this->assertStringNotContainsString('Rahasia sintetis', json_encode($export));
    }

    public static function suppressionCases(): array
    {
        return [
            'anonymous two rejects one' => [1, true, 2, [5], ResultStatus::Suppressed],
            'response minimum dominates' => [4, true, 2, [5, 5, 5], ResultStatus::Suppressed],
            'privacy threshold dominates' => [1, true, 4, [5, 5, 5], ResultStatus::Suppressed],
            'submitted but incomplete scores' => [1, true, 2, [5, InstrumentDefinition::NOT_APPLICABLE], ResultStatus::Insufficient],
            'nonanonymous minimum still applies' => [2, false, null, [5], ResultStatus::Suppressed],
        ];
    }

    #[DataProvider('suppressionCases')]
    public function test_both_minimum_and_privacy_threshold_protect_weighted_aggregate(int $minimum, bool $anonymous, ?int $threshold, array $values, ResultStatus $status): void
    {
        $s = new AssessmentScenario;
        $s->period->scoringPolicy->update(['categories' => [[
            'reviewer_category_id' => $s->category->id, 'weight' => 100, 'minimum' => $minimum,
            'anonymous' => $anonymous, 'anonymity_threshold' => $threshold,
        ]]]);
        $this->open($s);
        $this->responses($s, $s->category->id, $values);
        $result = $this->process($s);
        $this->assertSame($status->value, $result->report['categories'][$s->category->id]['status']);
        $this->assertNull($result->report['categories'][$s->category->id]['score']);
        $this->assertNull($result->report['overall']['score']);
        $this->assertNull($result->report['self_gap']);
        $this->assertSame([], $result->report['overall']['dimensions']);
    }

    public function test_legacy_policy_keeps_old_floor_even_after_master_changes(): void
    {
        $s = new AssessmentScenario;
        $s->category->update(['anonymous' => false, 'default_minimum' => 1]);
        $snapshot = ScoringConfiguration::snapshot($s->period->scoringPolicy);
        $settings = $snapshot['categories'][$s->category->id];
        $this->assertArrayNotHasKey('anonymous', $settings);
        $this->assertSame(3, CategoryPrivacy::effectiveMinimum($settings));
        $this->open($s);
        $this->responses($s, $s->category->id, [4, 5]);
        $result = $this->process($s);
        $this->assertNull($result->report['overall']['score']);
        $this->assertSame(ResultStatus::Suppressed->value, $result->report['overall']['status']);
        $this->assertArrayNotHasKey('anonymous', $result->report['categories'][$s->category->id]);
    }

    public function test_explicit_anonymous_threshold_one_and_anonymous_self_are_rejected_by_domain(): void
    {
        $s = new AssessmentScenario;
        $self = ReviewerCategory::factory()->create(['is_self' => true]);
        foreach ([
            ['reviewer_category_id' => $s->category->id, 'weight' => 100, 'minimum' => 1, 'anonymous' => true, 'anonymity_threshold' => 1],
            ['reviewer_category_id' => $s->category->id, 'weight' => 100, 'minimum' => 1, 'anonymous' => true],
            ['reviewer_category_id' => $self->id, 'weight' => 100, 'minimum' => 1, 'anonymous' => true, 'anonymity_threshold' => 2],
        ] as $row) {
            try {
                ScoringPolicy::create(['name' => 'Invalid QA', 'missing_policy' => 'strict', 'categories' => [$row]]);
                $this->fail('Invalid privacy policy accepted.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
        $this->assertDatabaseCount('scoring_policies', 1);
    }

    private function open(AssessmentScenario $s): void
    {
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        app(PeriodLifecycle::class)->advance($s->period->id);
    }

    private function responses(AssessmentScenario $s, int $categoryId, array $values, bool $self = false): void
    {
        $entries = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, [
            'type' => $self ? 'internal' : 'external_unidentified',
            'quantity' => count($values),
            ...($self ? ['employee_id' => $s->employee->id] : []),
        ], (string) Str::uuid());
        foreach ($entries as $index => $entry) {
            $reviewer = $entry['account'];
            app(AssignmentMapping::class)->confirm($s->hr, $s->period->id, [[
                'reviewer_account_id' => $reviewer->id, 'period_employee_id' => $s->period->participants()->value('id'),
                'reviewer_category_id' => $categoryId,
            ]]);
            $assignment = $reviewer->assignments()->firstOrFail();
            $service = app(ReviewerSubmissions::class);
            $service->saveDraft($reviewer, $assignment->id, 0, ['helps' => $values[$index], 'comment' => 'Rahasia sintetis'], review: true);
            $service->submit($reviewer, $assignment->id, 1);
        }
    }

    private function process(AssessmentScenario $s): AggregateResult
    {
        $this->travelTo($s->period->ends_at);
        app(PeriodLifecycle::class)->advance($s->period->id);
        app(ResultPublication::class)->process($s->hr, $s->period->id);
        app(ResultPublication::class)->publish($s->hr, $s->period->id);

        return AggregateResult::where('assessment_period_id', $s->period->id)->firstOrFail();
    }
}
