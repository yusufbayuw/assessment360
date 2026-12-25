<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Filament\Pages\CompletionProgress;
use App\Filament\Pages\ProcessResults;
use App\Filament\Resources\AggregateResultResource;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Filament\Resources\DevelopmentPlanResource;
use App\Filament\Resources\Pages\ManageAssessmentPeriods;
use App\Filament\Resources\Pages\ManageDevelopmentPlans;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\DevelopmentPlan;
use App\Models\User;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ResultPublication;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class TaskContinuityTest extends TestCase
{
    use RefreshDatabase;

    public function test_period_context_is_carried_to_filtered_lists_without_changing_workflow(): void
    {
        $s = new AssessmentScenario;
        $period = app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        $this->travelTo($period->ends_at);
        app(PeriodLifecycle::class)->advance($period->id);
        $period->refresh();
        $other = AssessmentPeriod::create([
            'name' => 'Periode lain tertutup', 'year' => now()->year,
            'starts_at' => now()->subDays(2), 'ends_at' => now()->subDay(),
        ]);
        $other->forceFill(['status' => PeriodStatus::Closed])->save();
        $draft = AssessmentPeriod::create([
            'name' => 'Draf lain', 'year' => now()->year,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2),
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($s->hr, 'web');
        $filter = ['id' => ['value' => $period->id]];
        $processUrl = ProcessResults::urlForPeriod($period);
        $periodUrl = AssessmentPeriodResource::getUrl(parameters: ['filters' => $filter]);

        $this->get('/admin?period='.$period->id)->assertOk()->assertSee($processUrl)->assertSee($periodUrl);
        $this->get(CompletionProgress::getUrl(['period' => $period->id]))->assertOk()->assertSee($processUrl);
        $this->get($processUrl)->assertOk()->assertSee($period->name);
        Livewire::withQueryParams(['filters' => $filter])->test(ProcessResults::class)
            ->assertCanSeeTableRecords([$period])->assertCanNotSeeTableRecords([$other, $draft])
            ->removeTableFilter('id')->assertCanSeeTableRecords([$period, $other]);
        Livewire::withQueryParams(['filters' => $filter])->test(ManageAssessmentPeriods::class)
            ->assertCanSeeTableRecords([$period])->assertCanNotSeeTableRecords([$other, $draft])
            ->removeTableFilter('id')->assertCanSeeTableRecords([$period, $other, $draft]);
        $this->assertSame(ProcessResults::getUrl(), ProcessResults::urlForPeriod($draft));
        Livewire::withQueryParams(['filters' => ['id' => ['value' => 999999]]])->test(ProcessResults::class)
            ->assertCanNotSeeTableRecords([$period, $other]);
        $this->assertSame(PeriodStatus::Closed, $period->fresh()->status);

        $monitor = User::factory()->create(['role' => AdminRole::Monitor, 'active' => true]);
        $this->actingAs($monitor, 'web')->get($processUrl)->assertForbidden();
        $this->get($periodUrl)->assertForbidden();
    }

    public function test_released_report_opens_prefilled_followup_and_existing_plan_instead_of_duplicate(): void
    {
        $s = new AssessmentScenario;
        $period = app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        $this->travelTo($period->ends_at);
        app(PeriodLifecycle::class)->advance($period->id);
        app(ResultPublication::class)->process($s->hr, $period->id);
        app(ResultPublication::class)->publish($s->hr, $period->id);
        $result = AggregateResult::published()->where('assessment_period_id', $period->id)->firstOrFail();
        $participant = $result->period_employee_id;
        $report = $result->report;
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($s->hr, 'web');

        $url = AggregateResultResource::getUrl('view', ['record' => $result]);
        $createUrl = DevelopmentPlanResource::getUrl(parameters: ['action' => 'create', 'actionArguments' => ['participant' => $participant]]);
        $this->get($url)->assertOk()->assertSee('Buat Tindak Lanjut')->assertSee($createUrl);
        $this->get($createUrl)->assertOk();
        Livewire::test(ManageDevelopmentPlans::class)->mountAction('create', ['participant' => $participant])
            ->assertActionMounted('create')->assertSchemaStateSet(['period_employee_id' => $participant, 'status' => 'planned'])
            ->fillForm(['title' => 'Latihan kolaborasi sintetis', 'objective' => 'Pengembangan teamwork',
                'target_date' => now()->addWeek()->toDateString(), 'status' => 'planned',
                'activities' => [['type' => 'training', 'activity' => 'Latihan tim', 'target' => now()->addWeek()->toDateString(), 'status' => 'planned']]])
            ->callMountedAction()->assertHasNoFormErrors();
        $plan = DevelopmentPlan::where('period_employee_id', $participant)->sole();
        $this->assertSame($s->hr->id, $plan->created_by);
        $this->assertSame($report, $result->fresh()->report);

        $editUrl = DevelopmentPlanResource::getUrl(parameters: ['tableAction' => 'edit', 'tableActionRecord' => $plan->id]);
        $this->get($url)->assertOk()->assertSee('Kelola Tindak Lanjut')->assertSee($editUrl)->assertDontSee('Buat Tindak Lanjut');
        $this->get($editUrl)->assertOk();
        Livewire::test(ManageDevelopmentPlans::class)->mountAction('create', ['participant' => $participant])
            ->assertSchemaStateSet(['period_employee_id' => null, 'status' => 'planned']);
        Livewire::test(ManageDevelopmentPlans::class)->mountAction('create', ['participant' => 999999])
            ->assertSchemaStateSet(['period_employee_id' => null, 'status' => 'planned']);
        $this->assertDatabaseCount('development_plans', 1);

        $analyst = User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]);
        $this->actingAs($analyst, 'web')->get($url)->assertOk()->assertDontSee('Kelola Tindak Lanjut');
        $this->get($createUrl)->assertForbidden();
        $this->actingAs($s->hr, 'web');
        ApplicationSetting::current()->forceFill(['enabled_modules' => ['results']])->save();
        $this->get($url)->assertOk()->assertDontSee('Kelola Tindak Lanjut');
        $this->get($createUrl)->assertForbidden();
    }
}
