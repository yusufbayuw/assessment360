<?php

namespace Tests\Feature;

use App\Enums\ResultStatus;
use App\Filament\Resources\AggregateResultResource;
use App\Filament\Resources\Pages\ManageReviewerCategories;
use App\Http\Middleware\ReviewerSession;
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
use App\Services\Assessment\Workbook;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
                'default_weight' => 45, 'default_minimum' => 1, 'anonymous' => true,
            ])->assertHasNoActionErrors();
        $category = ReviewerCategory::where('code', 'MANAGER-QA')->firstOrFail();
        $expected = ['weight' => 45.0, 'minimum' => 1, 'anonymous' => true];
        $this->assertSame($expected, $category->policyDefaults());
        $this->assertDatabaseHas('audit_entries', ['event' => 'category.policy_defaults_saved', 'actor_id' => $s->hr->id, 'subject_id' => $category->id]);
        $master = app(MasterSpreadsheet::class);
        $legacyRow = ['row' => 2, 'kode' => 'MANAGER-QA', 'nama' => 'Atasan Baru QA', 'penilaian_diri' => 'Tidak', 'aktif' => 'Ya'];
        $this->assertSame(1, $master->apply($s->hr, 'categories', [$legacyRow]));
        $this->assertSame($expected, $category->fresh()->policyDefaults());
        $this->assertSame(1, $category->fresh()->anonymity_threshold);
        $legacyThreshold = [...$legacyRow, 'minimum_penilai_default' => '1', 'anonim_default' => 'Ya', 'ambang_anonimitas_default' => '4'];
        $this->assertSame(1, $master->apply($s->hr, 'categories', [$legacyThreshold]));
        $this->assertSame(4, $category->fresh()->default_minimum);
        $this->assertSame(4, $category->fresh()->anonymity_threshold);
        $this->assertSame(1, $master->apply($s->hr, 'categories', [[...$legacyRow, 'minimum_penilai_default' => '1', 'anonim_default' => 'Ya']]));
        $this->assertSame($expected, $category->fresh()->policyDefaults());
        $explicit = [...$legacyRow, 'bobot_default' => '35', 'minimum_penilai_default' => '1', 'anonim_default' => 'Tidak'];
        $this->assertSame(1, $master->apply($s->hr, 'categories', [$explicit]));
        $this->assertSame(['weight' => 35.0, 'minimum' => 1, 'anonymous' => false], $category->fresh()->policyDefaults());
        $audit = AuditEntry::where('event', 'category.policy_defaults_saved')->where('subject_id', $category->id)->latest('id')->firstOrFail();
        $this->assertSame(1, json_decode($audit->context['before'], true)['anonymity_threshold']);
        $this->assertFalse(json_decode($audit->context['after'], true)['anonymous']);
        $this->assertNotContains('ambang_anonimitas_default', $master->headers('categories'));
        $this->assertContains('ambang_anonimitas_default', $master->importHeaders('categories'));
        $this->assertContains('ambang_anonimitas_default', $master->optionalHeaders('categories'));

        try {
            $master->preview($s->hr, 'categories', [[...$explicit, 'anonim_default' => 'Ya', 'ambang_anonimitas_default' => '0']]);
            $this->fail('Invalid legacy threshold must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('file', $e->errors());
        }
        $self = ReviewerCategory::factory()->create(['is_self' => true, 'default_weight' => 10]);
        $this->assertSame(['weight' => 10.0, 'minimum' => 1, 'anonymous' => false], $self->policyDefaults());
    }

    public function test_old_and_new_category_workbooks_round_trip_with_one_minimum(): void
    {
        $s = new AssessmentScenario;
        $master = app(MasterSpreadsheet::class);
        $workbook = app(Workbook::class);
        $path = tempnam(sys_get_temp_dir(), 'assessment360-category-');
        try {
            $workbook->write($path, $master->importHeaders('categories'), [['XLSX-QA', 'Kategori QA', 'Tidak', 'Ya', 45, 1, 'Ya', 4]]);
            $rows = $workbook->read($path, $master->importHeaders('categories'), $master->optionalHeaders('categories'));
            $this->assertSame(1, $master->apply($s->hr, 'categories', $rows));
            $category = ReviewerCategory::where('code', 'XLSX-QA')->firstOrFail();
            $this->assertSame(4, $category->default_minimum);
            $workbook->write($path, $master->headers('categories'), [['XLSX-QA', 'Kategori QA', 'Tidak', 'Ya', 45, 1, 'Ya']]);
            $rows = $workbook->read($path, $master->importHeaders('categories'), $master->optionalHeaders('categories'));
            $this->assertSame(1, $master->apply($s->hr, 'categories', $rows));
            $this->assertSame(1, $category->fresh()->default_minimum);
            $workbook->write($path, $master->headers('categories'), $master->records($s->hr, 'categories'));
            $export = collect($workbook->read($path, $master->headers('categories')))->firstWhere('kode', 'XLSX-QA');
            $this->assertSame('1', $export['minimum_penilai_default']);
            $this->assertArrayNotHasKey('ambang_anonimitas_default', $export);
        } finally {
            unlink($path);
        }
    }

    public function test_weighted_self_and_nonanonymous_single_supervisor_release_under_frozen_participant_policy(): void
    {
        $s = new AssessmentScenario;
        $manager = ReviewerCategory::factory()->create(['name' => 'Atasan QA', 'anonymous' => false, 'default_minimum' => 1, 'default_weight' => 45]);
        $self = ReviewerCategory::factory()->create(['name' => 'Diri QA', 'is_self' => true, 'default_weight' => 10]);
        $peer = $s->category;
        $peer->update(['default_weight' => 45, 'default_minimum' => 2]);
        $rows = array_map(fn (ReviewerCategory $category): array => [
            'reviewer_category_id' => $category->id, ...$category->policyDefaults(), 'instrument_version_id' => $s->version->id,
        ], [$peer, $manager, $self]);
        $policy = $s->period->scoringPolicy;
        $policy->update(['categories' => $rows]);
        $plans = app(ParticipantPlans::class);
        $data = $plans->template($s->hr, $policy->id);
        $this->assertSame(1, $plans->save($s->hr, $s->period->id, [$s->employee->id], $data, $policy->id));

        // Edit master and template after copying; the saved participant override is independent.
        $peer->update(['default_minimum' => 5, 'default_weight' => 60]);
        $policy->update(['categories' => [[...$rows[0], 'weight' => 100, 'minimum' => 5]]]);
        $s->period->update(['result_interpretation_policy' => ['self_comparison' => 'others']]);
        $this->open($s);
        $participant = $s->period->participants()->firstOrFail();
        $frozen = $participant->frozen_configuration;
        $this->assertArrayNotHasKey('anonymity_threshold', $frozen['categories'][$peer->id]);
        $this->assertSame(2, $frozen['categories'][$peer->id]['minimum']);
        $this->assertEquals(10, $frozen['categories'][$self->id]['weight']);
        $this->assertFalse($frozen['categories'][$manager->id]['anonymous']);
        $peer->update(['default_minimum' => 9]);
        $manager->update(['anonymous' => true, 'default_minimum' => 7]);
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
            ->assertOk()->assertSee('Tidak anonim')->assertSee('Minimum 2 memiliki risiko identifikasi lebih tinggi')->assertSee('Selisih penilaian diri dari penilai lain')->assertSee('-87,50 poin')->assertDontSee('Rahasia sintetis');
        $export = iterator_to_array(app(ReportCatalog::class)->records($s->hr, 'individual', ['result_id' => $result->id]));
        $this->assertContains('Selisih dari Penilai Lain', array_column($export, 3));
        $this->assertEquals(-87.5, collect($export)->firstWhere(3, 'Selisih dari Penilai Lain')[5]);
        $this->assertStringContainsString('Atasan QA (tidak anonim)', json_encode($export));
        $this->assertStringContainsString('Rekan Sejawat (anonim, minimum 2; risiko identifikasi)', json_encode($export));
        $this->assertStringNotContainsString('Rahasia sintetis', json_encode($export));
    }

    public static function suppressionCases(): array
    {
        return [
            'unified minimum two rejects one' => [2, true, null, [5], ResultStatus::Suppressed],
            'legacy privacy floor is preserved' => [1, true, 2, [5], ResultStatus::Suppressed],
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

    public function test_invalid_minimum_and_anonymous_self_are_rejected_by_domain(): void
    {
        $s = new AssessmentScenario;
        $self = ReviewerCategory::factory()->create(['is_self' => true]);
        foreach ([
            ['reviewer_category_id' => $s->category->id, 'weight' => 100, 'minimum' => 0, 'anonymous' => true],
            ['reviewer_category_id' => $s->category->id, 'weight' => 100, 'minimum' => 1001, 'anonymous' => true],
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

    public function test_one_anonymous_reviewer_can_submit_and_release_a_score_with_warning_and_without_identity_lookup(): void
    {
        $s = new AssessmentScenario;
        $policy = $s->period->scoringPolicy;
        $rows = [['reviewer_category_id' => $s->category->id, 'weight' => 100, 'minimum' => 1, 'anonymous' => true]];
        $policy->update(['categories' => $rows]);
        $this->assertArrayNotHasKey('anonymity_threshold', $policy->fresh()->categories[0]);
        $plans = app(ParticipantPlans::class);
        $plans->save($s->hr, $s->period->id, [$s->employee->id], $plans->template($s->hr, $policy->id), $policy->id);
        $this->open($s);
        $participant = $s->period->participants()->firstOrFail();
        $frozen = $participant->frozen_configuration;
        $settings = $frozen['categories'][$s->category->id];
        $this->assertTrue(CategoryPrivacy::anonymous($settings));
        $this->assertSame(1, CategoryPrivacy::effectiveMinimum($settings));
        $this->assertArrayNotHasKey('anonymity_threshold', $settings);
        $this->assertSame(1, app(CompletionMonitoring::class)->summary($s->hr, $s->period->fresh())['below_threshold']);
        $entries = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, [
            'type' => 'external_named', 'recipient_name' => 'Identitas Penilai Rahasia QA', 'quantity' => 1,
        ], (string) Str::uuid());
        $reviewer = $entries[0]['account'];
        app(AssignmentMapping::class)->confirm($s->hr, $s->period->id, [[
            'reviewer_account_id' => $reviewer->id, 'period_employee_id' => $participant->id, 'reviewer_category_id' => $s->category->id,
        ]]);
        $assignment = $reviewer->assignments()->firstOrFail();
        // Verify the actual reviewer notice before final submission.
        $this->actingAs($reviewer, 'reviewer')->withSession([ReviewerSession::CREDENTIAL_VERSION => $reviewer->credential_version])
            ->get(route('reviewer.assignment', $assignment))->assertOk()
            ->assertSee('Identitas tidak ditampilkan pada hasil');
        $submissions = app(ReviewerSubmissions::class);
        $submissions->saveDraft($reviewer, $assignment->id, 0, ['helps' => 5, 'comment' => 'Rahasia sintetis'], review: true);
        $submissions->submit($reviewer, $assignment->id, 1);
        $this->assertSame(0, app(CompletionMonitoring::class)->summary($s->hr, $s->period->fresh())['below_threshold']);
        $result = $this->process($s);
        $this->assertEquals(100, $result->report['overall']['score']);
        $this->assertTrue($result->report['categories'][$s->category->id]['anonymous']);
        $this->assertSame(1, $result->report['categories'][$s->category->id]['minimum']);
        $this->assertSame($frozen, $participant->fresh()->frozen_configuration);
        $this->actingAs($s->hr, 'web')->get(AggregateResultResource::getUrl('view', ['record' => $result], panel: 'admin'))
            ->assertOk()->assertSee('Minimum 1: skor dapat berasal dari satu orang')->assertDontSee('Identitas Penilai Rahasia QA')->assertDontSee($reviewer->username)->assertDontSee('Rahasia sintetis');
        $export = json_encode(iterator_to_array(app(ReportCatalog::class)->records($s->hr, 'individual', ['result_id' => $result->id])));
        $this->assertStringContainsString('anonim, minimum 1; risiko identifikasi', $export);
        $this->assertStringNotContainsString('Identitas Penilai Rahasia QA', $export);
        $this->assertStringNotContainsString($reviewer->username, $export);
        $this->assertStringNotContainsString('Rahasia sintetis', $export);
    }

    public function test_legacy_mutable_rows_merge_to_greater_minimum_and_frozen_rows_remain_independent(): void
    {
        $s = new AssessmentScenario;
        $policy = $s->period->scoringPolicy;
        $legacy = [['reviewer_category_id' => $s->category->id, 'weight' => 100, 'minimum' => 1, 'anonymous' => true, 'anonymity_threshold' => 4]];
        // Simulate the prior version's persisted template rather than the new save hook.
        DB::table('scoring_policies')->where('id', $policy->id)->update(['categories' => json_encode($legacy)]);
        $this->assertSame(4, ScoringConfiguration::formRows($legacy)[0]['minimum']);
        $this->assertArrayNotHasKey('anonymity_threshold', ScoringConfiguration::formRows($legacy)[0]);
        $this->assertSame(4, ScoringConfiguration::snapshot($policy->fresh())['categories'][$s->category->id]['minimum']);
        $this->open($s);
        $participant = $s->period->participants()->firstOrFail();
        $frozen = $participant->frozen_configuration;
        // Simulate a period frozen under the old binary with separate threshold.
        $frozen['categories'][$s->category->id]['minimum'] = 1;
        $frozen['categories'][$s->category->id]['anonymity_threshold'] = 4;
        DB::table('period_employees')->where('id', $participant->id)->update(['frozen_configuration' => json_encode($frozen)]);
        DB::table('reviewer_categories')->where('id', $s->category->id)->update(['default_minimum' => 1, 'anonymous' => true, 'anonymity_threshold' => 4]);
        $migration = require database_path('migrations/2026_12_07_130000_unify_reviewer_category_minimum.php');
        $migration->up();
        $this->assertSame(4, $s->category->fresh()->default_minimum);
        $this->assertSame(4, $s->category->fresh()->anonymity_threshold);
        $this->assertEquals($legacy, $policy->fresh()->categories);
        $this->assertEquals($frozen, $participant->fresh()->frozen_configuration);
        $policy->update(['categories' => [['reviewer_category_id' => $s->category->id, 'weight' => 100, 'minimum' => 1, 'anonymous' => true]]]);
        $s->category->update(['default_minimum' => 1]);
        $this->responses($s, $s->category->id, [5, 5, 5]);
        $result = $this->process($s);
        $this->assertSame(ResultStatus::Suppressed->value, $result->report['overall']['status']);
        $this->assertEquals($frozen, $participant->fresh()->frozen_configuration);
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
