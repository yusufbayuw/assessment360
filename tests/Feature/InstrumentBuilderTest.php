<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Resources\InstrumentVersionResource;
use App\Filament\Resources\Pages\BuildInstrument;
use App\Models\InstrumentBuilderDraft;
use App\Models\InstrumentVersion;
use App\Models\User;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentBuilderState;
use App\Services\Assessment\InstrumentDefinition;
use App\Services\Assessment\InstrumentSpreadsheet;
use App\Services\Assessment\InstrumentVersions;
use App\Services\Assessment\PayloadChecksum;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ScoringEngine;
use App\Services\Assessment\Workbook;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class InstrumentBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_native_builder_creates_an_instrument_with_contextual_actions_and_persists_after_reload(): void
    {
        $scenario = new AssessmentScenario;
        $this->actingAs($scenario->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $draft = app(InstrumentBuilder::class)->start($scenario->hr, $scenario->version->instrument_template_id);
        $url = InstrumentVersionResource::getUrl('builder', ['draft' => $draft->id], panel: 'admin');
        $this->get($url)->assertOk()->assertSee('Tambah Dimensi');
        $page = Livewire::test(BuildInstrument::class, ['draft' => $draft->id]);
        $page->callAction(TestAction::make('editNode')->arguments(['level' => 'dimension', 'index' => -1]), data: [
            'label' => 'Integritas',
        ])->assertHasNoActionErrors()->assertSee('Tambah Indikator pada Integritas');
        $page->callAction(TestAction::make('editNode')->arguments(['level' => 'indicator', 'dimension' => 0, 'index' => -1]), data: [
            'label' => 'Kejujuran',
        ])->assertHasNoActionErrors()->assertSee('Tambah Pertanyaan pada Kejujuran');
        $page->callAction(TestAction::make('editNode')->arguments(['level' => 'question', 'dimension' => 0, 'indicator' => 0, 'index' => -1]), data: [
            'label' => 'Menyampaikan fakta',
            'type' => 'likert',
            'required' => true,
            'options' => InstrumentBuilderState::options('likert'),
        ])->assertHasNoActionErrors();
        $saved = $draft->fresh();
        $this->assertSame('menyampaikan_fakta', $saved->state['dimensions'][0]['indicators'][0]['questions'][0]['code']);
        $this->assertEquals(100, $saved->state['dimensions'][0]['indicators'][0]['questions'][0]['weight']);
        $this->assertCount(1, InstrumentVersion::all());
        Livewire::test(BuildInstrument::class, ['draft' => $draft->id])
            ->call('selectIndicator', 0, 0)->assertSee('Menyampaikan fakta')
            ->callAction('finish')->assertHasNoActionErrors();
        $this->assertCount(2, InstrumentVersion::all());
        $this->assertNull($draft->fresh());
    }

    public function test_numeric_slider_metadata_survives_versioning_and_legacy_definitions_are_not_rewritten(): void
    {
        $scenario = new AssessmentScenario;
        $legacy = $scenario->version->definition;
        $this->assertSame(1.0, InstrumentDefinition::sliderStep($legacy[0]['indicators'][0]['questions'][0]));
        $this->assertArrayNotHasKey('slider_step', $scenario->version->fresh()->definition[0]['indicators'][0]['questions'][0]);
        $this->actingAs($scenario->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $builder = app(InstrumentBuilder::class);
        $draft = $builder->start($scenario->hr, $scenario->version->instrument_template_id);
        $state = InstrumentBuilderState::fromDefinition(AssessmentScenario::allTypesDefinition());
        $draft = $builder->save($scenario->hr, $draft->id, $draft->revision, $state);
        $page = Livewire::test(BuildInstrument::class, ['draft' => $draft->id])->call('selectIndicator', 0, 0);
        $page->callAction(TestAction::make('editNode')->arguments(['level' => 'question', 'dimension' => 0, 'indicator' => 0, 'index' => 1]), data: [
            'label' => 'Numerik QA', 'type' => 'numeric', 'min' => 0, 'max' => 100,
            'slider_step' => 2.5, 'slider_min_label' => 'Awal', 'slider_max_label' => 'Akhir',
            'required' => true, 'active' => true, 'allow_na' => true, 'weight' => 20,
        ])->assertHasNoActionErrors();
        $saved = $draft->fresh();
        $version = $builder->finish($scenario->hr, $draft->id, $saved->revision);
        $numeric = InstrumentDefinition::questions($version->definition)['q_numeric'];
        $this->assertEquals(2.5, $numeric['slider_step']);
        $this->assertSame('Awal', $numeric['slider_min_label']);
        $this->assertSame('Akhir', $numeric['slider_max_label']);
        $this->assertSame($legacy, $scenario->version->fresh()->definition);

        $invalid = $version->definition;
        $invalid[0]['indicators'][0]['questions'][1]['slider_step'] = 101;
        $this->expectException(ValidationException::class);
        InstrumentDefinition::validate($invalid);
    }

    public function test_same_named_indicators_in_different_dimensions_keep_the_correct_question_context(): void
    {
        $scenario = new AssessmentScenario;
        $builder = app(InstrumentBuilder::class);
        $draft = $builder->start($scenario->hr, $scenario->version->instrument_template_id);
        $state = InstrumentBuilderState::fromDefinition();
        foreach (['Dimensi Satu', 'Dimensi Dua'] as $index => $label) {
            $state = InstrumentBuilderState::put($state, 'dimension', 0, 0, -1, ['label' => $label]);
            $state = InstrumentBuilderState::put($state, 'indicator', $index, 0, -1, ['label' => 'Indikator Sama']);
            $state = InstrumentBuilderState::put($state, 'question', $index, 0, -1, ['label' => 'Butir '.$label]);
        }
        $draft = $builder->save($scenario->hr, $draft->id, $draft->revision, $state);
        $this->actingAs($scenario->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(BuildInstrument::class, ['draft' => $draft->id])
            ->call('selectIndicator', 0, 0)
            ->assertSet('selectedDimension', 0)->assertSet('selectedIndicator', 0)
            ->assertSee('Butir Dimensi Satu')->assertDontSee('Butir Dimensi Dua')
            ->call('selectDimension', 1)->assertSet('expanded', [0, 1])
            ->call('selectIndicator', 1, 0)
            ->assertSet('selectedDimension', 1)->assertSet('selectedIndicator', 0)
            ->assertSee('Butir Dimensi Dua')->assertDontSee('Butir Dimensi Satu')
            ->call('selectIndicator', 0, 0)
            ->assertSet('selectedDimension', 0)
            ->assertSee('Butir Dimensi Satu')->assertDontSee('Butir Dimensi Dua');
    }

    public function test_automatic_weights_round_and_exclude_text_and_inactive_questions(): void
    {
        $state = InstrumentBuilderState::fromDefinition();
        $state = InstrumentBuilderState::put($state, 'dimension', 0, 0, -1, ['label' => 'A']);
        $state = InstrumentBuilderState::put($state, 'indicator', 0, 0, -1, ['label' => 'B']);
        foreach (range(1, 3) as $number) {
            $state = InstrumentBuilderState::put($state, 'question', 0, 0, -1, ['label' => 'Pertanyaan '.$number]);
        }
        $state = InstrumentBuilderState::put($state, 'question', 0, 0, -1, ['label' => 'Catatan', 'type' => 'long_text']);
        $state = InstrumentBuilderState::put($state, 'question', 0, 0, -1, ['label' => 'Tidak aktif', 'active' => false]);
        $this->assertSame('auto', $state['dimensions'][0]['mode']);
        $this->assertSame('auto', $state['dimensions'][0]['indicators'][0]['mode']);
        $questions = $state['dimensions'][0]['indicators'][0]['questions'];
        $this->assertEquals([33.34, 33.33, 33.33, 0, 0], array_column($questions, 'weight'));
        $this->assertEquals(100, array_sum(array_column($questions, 'weight')));
        InstrumentDefinition::validate(InstrumentBuilderState::definition($state));
    }

    public function test_score_projection_cannot_mutate_referenced_working_tree(): void
    {
        $state = InstrumentBuilderState::fromDefinition(AssessmentScenario::definition());
        $indicators = &$state['dimensions'][0]['indicators'];
        $questions = &$indicators[0]['questions'];

        InstrumentBuilderState::definition($state);
        $normalized = InstrumentBuilderState::normalize($state);

        $this->assertSame('manual', $indicators[0]['mode']);
        $this->assertSame('manual', $normalized['dimensions'][0]['indicators'][0]['mode']);
        $this->assertCount(2, $questions);
        $this->assertSame(AssessmentScenario::definition(), InstrumentBuilderState::definition($normalized));
    }

    public function test_legacy_weights_and_codes_are_preserved_and_copy_order_is_persisted(): void
    {
        $definition = AssessmentScenario::definition();
        $state = InstrumentBuilderState::fromDefinition($definition);
        $this->assertSame($definition, InstrumentBuilderState::definition(InstrumentBuilderState::normalize($state)));
        $state = InstrumentBuilderState::put($state, 'question', 0, 0, 0, ['label' => 'Nama baru']);
        $this->assertSame('helps', $state['dimensions'][0]['indicators'][0]['questions'][0]['code']);
        $this->assertEquals(100, $state['dimensions'][0]['indicators'][0]['questions'][0]['weight']);
        $state = InstrumentBuilderState::duplicate($state, 'dimension', 0, 0, 0);
        $this->assertCount(4, array_unique(InstrumentBuilderState::questionCodes($state)));
        $state = InstrumentBuilderState::move($state, 'dimension', 0, 0, 1, -1);
        $this->assertStringContainsString('salinan', $state['dimensions'][0]['code']);
        $state = InstrumentBuilderState::remove($state, 'dimension', 0, 0, 0);
        $this->assertSame('teamwork', $state['dimensions'][0]['code']);
        $this->assertSame('helps', $state['dimensions'][0]['indicators'][0]['questions'][0]['code']);
        $state = InstrumentBuilderState::duplicate($state, 'indicator', 0, 0, 0);
        $this->assertCount(4, array_unique(InstrumentBuilderState::questionCodes($state)));
        $state = InstrumentBuilderState::duplicate($state, 'question', 0, 0, 0);
        $this->assertCount(5, array_unique(InstrumentBuilderState::questionCodes($state)));
    }

    public function test_stale_edits_are_rejected_and_cancel_keeps_the_original_definition(): void
    {
        $scenario = new AssessmentScenario;
        $service = app(InstrumentBuilder::class);
        $original = $scenario->version->definition;
        $draft = $service->start($scenario->hr, $scenario->version->instrument_template_id, $scenario->version->id);
        $state = InstrumentBuilderState::put($draft->state, 'dimension', 0, 0, 0, ['label' => 'Nama baru']);
        $saved = $service->save($scenario->hr, $draft->id, 0, $state);
        try {
            $service->save($scenario->hr, $draft->id, 0, $draft->state);
            $this->fail('Stale revision was accepted.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('revision', $error->errors());
        }
        $service->discard($scenario->hr, $draft->id, $saved->revision);
        $this->assertSame($original, $scenario->version->fresh()->definition);
    }

    public function test_invalid_draft_cannot_finish_or_freeze_and_locked_version_cannot_be_edited(): void
    {
        $scenario = new AssessmentScenario;
        $service = app(InstrumentBuilder::class);
        $draft = $service->start($scenario->hr, $scenario->version->instrument_template_id, $scenario->version->id);
        $state = InstrumentBuilderState::put($draft->state, 'dimension', 0, 0, 0, ['label' => 'Tidak valid', 'weight' => 45]);
        $saved = $service->save($scenario->hr, $draft->id, 0, $state);
        foreach ([
            fn () => $service->finish($scenario->hr, $draft->id, $saved->revision),
            fn () => app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id),
        ] as $operation) {
            try {
                $operation();
                $this->fail('An unfinished instrument was accepted.');
            } catch (ValidationException $error) {
                $this->assertNotEmpty($error->errors());
            }
        }
        $this->assertNotNull($draft->fresh());
        $service->discard($scenario->hr, $draft->id, $saved->revision);
        app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        $this->assertSame(PayloadChecksum::of(AssessmentScenario::definition()), $scenario->version->fresh()->checksum);
        $this->expectException(AuthorizationException::class);
        $service->start($scenario->hr, $scenario->version->instrument_template_id, $scenario->version->id);
    }

    public function test_completed_instrument_duplication_preserves_weights_and_modes(): void
    {
        $scenario = new AssessmentScenario;
        $builder = app(InstrumentBuilder::class);
        $draft = $builder->start($scenario->hr, $scenario->version->instrument_template_id, $scenario->version->id);
        $state = InstrumentBuilderState::setMode($draft->state, 'question', 0, 0, 'auto');
        $draft = $builder->save($scenario->hr, $draft->id, $draft->revision, $state);
        $source = $builder->finish($scenario->hr, $draft->id, $draft->revision);
        app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        $source->refresh();

        $copy = app(InstrumentVersions::class)->duplicate($scenario->hr, $source);
        $this->assertSame($source->definition, $copy->definition);
        $this->assertSame($source->builder_modes, $copy->builder_modes);
        $this->assertNull($copy->frozen_at);
        $this->assertSame(2, $copy->version);
        $this->assertSame(PayloadChecksum::of($source->definition), $source->checksum);
        $this->assertSame('auto', $builder->start($scenario->hr, $copy->instrument_template_id, $copy->id)->state['dimensions'][0]['indicators'][0]['mode']);
    }

    public function test_direct_builder_and_template_access_require_authorization(): void
    {
        $scenario = new AssessmentScenario;
        $draft = app(InstrumentBuilder::class)->start($scenario->hr, $scenario->version->instrument_template_id);
        $other = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $url = InstrumentVersionResource::getUrl('builder', ['draft' => $draft->id], panel: 'admin');
        $this->actingAs($other)->get($url)->assertForbidden();
        $analyst = User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]);
        $this->actingAs($analyst)->get($url)->assertForbidden();
        $this->get(route('admin.import-template', 'instruments'))->assertForbidden();
    }

    public function test_import_validates_xlsx_and_large_instrument_without_changing_existing_scoring(): void
    {
        $scenario = new AssessmentScenario;
        $rows = [];
        for ($n = 0; $n < 100; $n++) {
            $values = InstrumentSpreadsheet::EXAMPLE;
            $values[0] = 'Dimensi '.(intdiv($n, 10) + 1);
            $values[1] = 'Indikator '.(intdiv($n % 10, 4) + 1);
            $values[2] = 'Pertanyaan '.($n + 1);
            $rows[] = $values;
        }
        $path = tempnam(sys_get_temp_dir(), 'instrument-');
        try {
            app(Workbook::class)->write($path, InstrumentSpreadsheet::HEADERS, $rows);
            $parsed = app(Workbook::class)->read($path, InstrumentSpreadsheet::HEADERS);
            $state = app(InstrumentSpreadsheet::class)->parse($parsed);
        } finally {
            unlink($path);
        }
        $this->assertSame(['dimensions' => 10, 'indicators' => 30, 'questions' => 100], InstrumentBuilderState::counts($state));
        $service = app(InstrumentBuilder::class);
        $draft = $service->start($scenario->hr, $scenario->version->instrument_template_id);
        $saved = $service->save($scenario->hr, $draft->id, $draft->revision, $state);
        $version = $service->finish($scenario->hr, $draft->id, $saved->revision);
        $this->assertCount(100, InstrumentDefinition::questions($version->definition));
        $scoring = app(ScoringEngine::class);
        $this->assertSame($scoring->grade(AssessmentScenario::definition(), ['helps' => 4], 'strict'), $scoring->grade($scenario->version->fresh()->definition, ['helps' => 4], 'strict'));
    }

    public function test_import_reports_the_invalid_row_and_preview_does_not_create_a_version(): void
    {
        $scenario = new AssessmentScenario;
        $invalid = InstrumentSpreadsheet::EXAMPLE;
        $invalid[3] = 'invalid';
        try {
            app(InstrumentSpreadsheet::class)->parse([['row' => 2, ...array_combine(InstrumentSpreadsheet::HEADERS, $invalid)]]);
            $this->fail('Invalid row was accepted.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('Baris 2', $error->errors()['file'][0]);
        }
        $this->actingAs($scenario->hr);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $draft = app(InstrumentBuilder::class)->start($scenario->hr, $scenario->version->instrument_template_id, $scenario->version->id);
        Livewire::test(BuildInstrument::class, ['draft' => $draft->id])
            ->callAction('preview')->assertSee('Membantu tim menyelesaikan tugas')
            ->assertSee('Tidak Berlaku');
        $this->assertCount(1, InstrumentVersion::all());
        $this->assertCount(1, InstrumentBuilderDraft::all());
    }
}
