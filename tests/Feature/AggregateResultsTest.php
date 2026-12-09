<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Enums\ResultStatus;
use App\Filament\Pages\CompletionProgress;
use App\Filament\Pages\ProcessResults;
use App\Filament\Pages\ReportFiles;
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
use App\Services\Assessment\ReportCatalog;
use App\Services\Assessment\ReportDelivery;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerSubmissions;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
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
        $service = app(ResultPublication::class);
        $summary = $service->publicationSummary($scenario->hr, $scenario->period->id);
        $this->assertSame(1, $summary['participants']);
        $this->assertSame(1, $summary['snapshots']);
        $this->assertSame(1, $summary['counts']['valid']);
        $this->assertSame(0, $summary['unknown']);
        foreach ([AdminRole::HumanResources, AdminRole::SuperAdministrator] as $role) {
            $operator = User::factory()->create(['role' => $role, 'active' => true]);
            $this->actingAs($operator, 'web');
            Filament::setCurrentPanel(Filament::getPanel('admin'));
            $component = Livewire::test(ProcessResults::class)->mountAction(TestAction::make('publish')->table($scenario->period->fresh()));
            $content = $component->instance()->getSchema($component->instance()->getMountedActionSchemaName())->toHtml();
            $this->assertStringContainsString('hasil pegawai telah difinalisasi', $content);
            $this->assertStringContainsString('Valid', $content);
            $this->assertStringNotContainsString('75,00', $content);
            $this->assertStringNotContainsString('Teks privat', $content);
        }
        foreach ([AdminRole::Monitor, AdminRole::Analyst] as $role) {
            $restricted = User::factory()->create(['role' => $role, 'active' => true]);
            try {
                $service->publicationSummary($restricted, $scenario->period->id);
                $this->fail('Restricted role received unpublished result summary.');
            } catch (AuthorizationException) {
                $this->assertFalse(Gate::forUser($restricted)->allows('view', $result));
            }
        }
        $this->actingAs($scenario->hr, 'web');

        app(ResultPublication::class)->publish($scenario->hr, $scenario->period->id);
        $this->assertTrue(Gate::forUser($scenario->hr)->allows('view', $result->fresh()));
        $this->get(AggregateResultResource::getUrl('view', ['record' => $result], panel: 'admin'))->assertOk()
            ->assertSee('Ringkasan Hasil Individu')->assertSee('75,00 / 100')->assertSee('Valid bukan berarti memenuhi target kinerja')
            ->assertSee('Ekspor Laporan')->assertDontSee('Teks privat');
        $this->get(UnitAnalytics::getUrl(panel: 'admin'))->assertOk()->assertSee('Disembunyikan')
            ->assertSee('Ringkasan Periode')->assertSee('1 dari 1 (100,0%)')->assertSee('Ekspor Rekap Periode');
        $analyst = User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]);
        $this->actingAs($analyst, 'web');
        $this->get(AggregateResultResource::getUrl('view', ['record' => $result], panel: 'admin'))->assertOk()->assertSee('Ringkasan Hasil Individu');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::withQueryParams(['type' => 'individual', 'result' => $result->id, 'format' => 'pdf'])->test(ReportFiles::class)
            ->assertSet('data.type', 'individual')->assertSet('data.result_id', $result->id)->assertSet('data.format', 'pdf');
        Livewire::withQueryParams(['type' => 'period', 'period' => $scenario->period->id, 'format' => 'pdf'])->test(ReportFiles::class)
            ->assertSet('data.period_id', $scenario->period->id)->assertSet('data.format', 'pdf');
        Livewire::withQueryParams([]); // Do not leak query parameters into subsequent Livewire tests.
        Queue::fake();
        Storage::fake('local');
        $catalog = app(ReportCatalog::class);
        $delivery = app(ReportDelivery::class);
        foreach (['individual' => ['result_id' => $result->id], 'period' => ['period_id' => $scenario->period->id]] as $type => $parameters) {
            $summary = $catalog->summary($analyst, $type, $parameters);
            $pdfRows = iterator_to_array($catalog->records($analyst, $type, $parameters, forPdf: true));
            if ($type === 'individual') {
                $this->assertContains('Indikator: Kerja Sama — Dukungan Tim', array_column($pdfRows, 3));
                $this->assertContains('Indikator: Dukungan Tim', array_column(iterator_to_array($catalog->records($analyst, $type, $parameters)), 3));
            }
            $rendered = view('documents.assessment-report', [
                'settings' => ApplicationSetting::current(), 'title' => ReportCatalog::LABELS[$type], 'headers' => $catalog->headers($type),
                'rows' => $pdfRows, 'summary' => $summary,
            ])->render();
            $this->assertStringContainsString($summary['title'], $rendered);
            $this->assertStringContainsString('Rincian Hasil', $rendered);
            if ($type === 'individual') {
                $this->assertStringContainsString('class="score">75,00</td>', $rendered);
            }
            $this->assertStringNotContainsString('Teks privat', $rendered);
            $export = $delivery->request($analyst, $type, 'pdf', $parameters);
            $delivery->generate($export->id);
            $this->assertTrue($export->fresh()->ready());
            $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($export->path()));
        }
        $this->actingAs($scenario->hr, 'web');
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
        $summary = app(ReportCatalog::class)->summary($scenario->hr, 'individual', ['result_id' => $result->id]);
        $this->assertSame('Tidak tersedia', collect($summary['items'])->firstWhere('label', 'Skor agregat (0–100)')['value']);
        $this->assertNull(collect($summary['items'])->firstWhere('label', 'Dimensi terendah'));
        $this->assertStringContainsString('bukan berarti nilai nol', implode(' ', $summary['notes']));
        $this->actingAs($scenario->hr, 'web')->get(AggregateResultResource::getUrl('view', ['record' => $result], panel: 'admin'))->assertOk()
            ->assertSee('Skor agregat tidak tersedia bukan berarti nilai nol');
        $monitor = User::factory()->create(['role' => AdminRole::Monitor, 'active' => true]);
        $this->actingAs($monitor, 'web')->get(AggregateResultResource::getUrl('view', ['record' => $result], panel: 'admin'))->assertForbidden();
    }

    public function test_not_applicable_is_not_zero_and_missing_permissions_are_enforced(): void
    {
        $scenario = new AssessmentScenario;
        $this->open($scenario);
        $this->responses($scenario, $scenario->category->id, array_fill(0, 3, InstrumentDefinition::NOT_APPLICABLE));
        $result = $this->process($scenario);
        $this->assertSame(ResultStatus::NotApplicable->value, $result->report['overall']['status']);
        $this->assertNull($result->report['overall']['score']);
        $summary = app(ResultPublication::class)->publicationSummary($scenario->hr, $scenario->period->id);
        $this->assertSame(0, $summary['counts']['valid']);
        $this->assertSame(1, $summary['counts']['not_applicable']);

        app(ResultPublication::class)->publish($scenario->hr, $scenario->period->id);
        $url = AggregateResultResource::getUrl('view', ['record' => $result], panel: 'admin');
        $monitor = User::factory()->create(['role' => AdminRole::Monitor, 'active' => true]);
        $this->actingAs($monitor)->get($url)->assertForbidden();
        ApplicationSetting::create(['enabled_modules' => ['monitoring']]);
        $this->actingAs($scenario->hr)->get($url)->assertForbidden();
    }

    public function test_publication_review_respects_future_publication_time(): void
    {
        $scenario = new AssessmentScenario;
        $scenario->period->update(['publish_not_before' => $scenario->period->ends_at->addDay()]);
        $this->open($scenario);
        $this->process($scenario);
        $period = $scenario->period->fresh();
        $this->actingAs($scenario->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $component = Livewire::test(ProcessResults::class)->mountAction(TestAction::make('publish')->table($period));
        $action = $component->instance()->getMountedAction();
        $this->assertStringContainsString('Waktu publikasi belum tiba', $component->instance()->getSchema($component->instance()->getMountedActionSchemaName())->toHtml());
        $this->assertTrue($action->getModalSubmitAction()->isDisabled());
        try {
            app(ResultPublication::class)->publish($scenario->hr, $period->id);
            $this->fail('Early publication accepted.');
        } catch (ValidationException) {
            $this->assertSame(PeriodStatus::Finalized, $period->fresh()->status);
        }
        $this->travelTo($period->publish_not_before);
        Livewire::test(ProcessResults::class)->callAction(TestAction::make('publish')->table($period->fresh()))->assertHasNoActionErrors();
        $this->assertSame(PeriodStatus::Published, $period->fresh()->status);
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
