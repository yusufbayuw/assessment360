<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Filament\Resources\Pages\BuildInstrument;
use App\Filament\Resources\Pages\ManageAssessmentPeriods;
use App\Filament\Resources\Pages\ManageEmployees;
use App\Filament\Resources\Pages\ManageInstrumentTemplates;
use App\Filament\Resources\Pages\ManageInstrumentVersions;
use App\Filament\Resources\Pages\ManageScoringPolicies;
use App\Models\AssessmentPeriod;
use App\Models\Employee;
use App\Models\InstrumentBuilderDraft;
use App\Models\InstrumentTemplate;
use App\Models\InstrumentVersion;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use App\Models\User;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentBuilderState;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class FilamentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_can_create_and_freeze_configuration_from_native_actions(): void
    {
        $hr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $this->actingAs($hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $unit = OrganizationalUnit::factory()->create();
        $position = Position::factory()->create();
        $category = ReviewerCategory::factory()->create();

        Livewire::test(ManageEmployees::class)
            ->callAction('create', data: [
                'employee_number' => 'FIL-100', 'full_name' => 'Pegawai Uji Antarmuka',
                'organizational_unit_id' => $unit->id, 'position_id' => $position->id,
                'employment_status' => 'Tetap', 'active' => true,
            ])->assertHasNoActionErrors();
        $employee = Employee::where('employee_number', 'FIL-100')->firstOrFail();

        Livewire::test(ManageInstrumentTemplates::class)
            ->callAction('create', data: ['code' => 'FIL-T01', 'name' => 'Instrumen Uji'])->assertHasNoActionErrors();
        $template = InstrumentTemplate::where('code', 'FIL-T01')->firstOrFail();
        Livewire::test(ManageInstrumentVersions::class)
            ->callAction('create', data: ['instrument_template_id' => $template->id])
            ->assertHasNoActionErrors();
        $draft = InstrumentBuilderDraft::where('instrument_template_id', $template->id)->firstOrFail();
        app(InstrumentBuilder::class)->save($hr, $draft->id, $draft->revision, InstrumentBuilderState::fromDefinition(AssessmentScenario::definition()));
        Livewire::test(BuildInstrument::class, ['draft' => $draft->id])->callAction('finish')->assertHasNoActionErrors();
        $version = InstrumentVersion::where('instrument_template_id', $template->id)->firstOrFail();

        Livewire::test(ManageScoringPolicies::class)
            ->callAction('create', data: [
                'name' => 'Aturan Uji', 'missing_policy' => 'strict',
                'categories' => [['reviewer_category_id' => $category->id, 'minimum' => 3, 'weight' => 100]],
            ])->assertHasNoActionErrors();
        $policy = ScoringPolicy::where('name', 'Aturan Uji')->firstOrFail();

        $page = Livewire::test(ManageAssessmentPeriods::class)
            ->callAction('create', data: [
                'name' => 'Periode Uji Antarmuka', 'year' => now()->year,
                'starts_at' => now('Asia/Jakarta')->addHour()->format('Y-m-d H:i:s'),
                'ends_at' => now('Asia/Jakarta')->addDay()->format('Y-m-d H:i:s'),
                'scope_employee_ids' => [$employee->id], 'scoring_policy_id' => $policy->id,
                'rules' => [['position_id' => $position->id, 'reviewer_category_id' => $category->id, 'instrument_version_id' => $version->id]],
            ])->assertHasNoActionErrors();

        $period = AssessmentPeriod::where('name', 'Periode Uji Antarmuka')->firstOrFail();
        $page->callAction(TestAction::make('schedule')->table($period))->assertHasNoActionErrors();
        $this->assertSame(PeriodStatus::Scheduled, $period->fresh()->status);
        $this->assertNotNull($version->fresh()->frozen_at);
        $this->assertDatabaseHas('period_employees', ['assessment_period_id' => $period->id, 'employee_id' => $employee->id]);
    }
}
