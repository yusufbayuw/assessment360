<?php

namespace Tests\Feature;

use App\Enums\PeriodStatus;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Filament\Resources\InstrumentVersionResource;
use App\Models\AuditEntry;
use App\Services\Assessment\InstrumentVersions;
use App\Services\Assessment\PeriodLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class AssessmentConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduling_freezes_the_instrument_and_participating_employee_labels(): void
    {
        $scenario = new AssessmentScenario;
        $lifecycle = app(PeriodLifecycle::class);
        $scheduled = $lifecycle->schedule($scenario->hr, $scenario->period->id);
        $originalName = $scenario->employee->full_name;
        $scenario->employee->update(['full_name' => 'Nama Berubah']);

        $this->assertSame(PeriodStatus::Scheduled, $scheduled->status);
        $this->assertSame($originalName, $scheduled->participants()->first()->identity_snapshot['name']);
        $this->assertNotNull($scenario->version->fresh()->checksum);
        $this->assertSame(2, app(InstrumentVersions::class)->duplicate($scenario->hr, $scenario->version->fresh())->version);
        $this->assertDatabaseHas('audit_entries', ['event' => 'period.transitioned']);
        $this->expectException(\DomainException::class);
        $scenario->version->fresh()->update(['definition' => []]);
    }

    public function test_deadlines_are_enforced_even_when_the_scheduler_has_not_run_and_reopening_is_audited(): void
    {
        $scenario = new AssessmentScenario;
        $lifecycle = app(PeriodLifecycle::class);
        $lifecycle->schedule($scenario->hr, $scenario->period->id);
        $this->assertFalse($scenario->period->fresh()->acceptsResponses());

        $lifecycle->advanceDuePeriods();
        $this->assertTrue($scenario->period->fresh()->acceptsResponses());
        $this->travelTo($scenario->period->ends_at);
        $this->assertFalse($scenario->period->fresh()->acceptsResponses());
        $lifecycle->advanceDuePeriods();
        $this->assertSame(PeriodStatus::Closed, $scenario->period->fresh()->status);

        $lifecycle->changeDeadline($scenario->hr, $scenario->period->id, now()->addHour(), 'technical');
        $this->assertTrue($scenario->period->fresh()->acceptsResponses());
        $this->assertSame('technical', AuditEntry::where('event', 'period.deadline_extended')->first()->context['reason_code']);
    }

    public function test_an_invalid_weight_total_cannot_create_a_new_version(): void
    {
        $scenario = new AssessmentScenario;
        $definition = AssessmentScenario::definition();
        $definition[0]['weight'] = 45;
        $this->expectException(ValidationException::class);
        app(InstrumentVersions::class)->create($scenario->hr, $scenario->version->instrument_template_id, $definition);
    }

    public function test_hr_can_open_configuration_resources(): void
    {
        $scenario = new AssessmentScenario;
        $this->actingAs($scenario->hr)->get(InstrumentVersionResource::getUrl(panel: 'admin'))->assertOk()->assertSee('Kompetensi');
        $this->get(AssessmentPeriodResource::getUrl(panel: 'admin'))->assertOk()->assertSee('Penilaian Contoh');
    }
}
