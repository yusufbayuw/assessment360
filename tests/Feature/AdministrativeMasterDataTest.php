<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Filament\Pages\Settings;
use App\Filament\Resources\DevelopmentPlanResource;
use App\Filament\Resources\Pages\ManageDevelopmentPlans;
use App\Models\ApplicationSetting;
use App\Models\AuditEntry;
use App\Models\DevelopmentPlan;
use App\Models\Employee;
use App\Models\User;
use App\Services\Assessment\AdministrativeMasterData as Master;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\MasterDataDeletion;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class AdministrativeMasterDataTest extends TestCase
{
    use RefreshDatabase;

    private function configured(): array
    {
        $data = Master::rows();
        foreach (['development' => 'Mentoring QA', 'period' => 'Jadwal QA', 'assignment' => 'Mapping QA', 'access' => 'Akses QA'] as $group => $label) {
            $data[$group][] = ['code' => 'custom_'.$group, 'label' => $label];
        }

        return $data;
    }

    public function test_default_options_and_native_settings_save_are_compatible_audited_and_restricted(): void
    {
        $this->assertNull(Master::normalize(Master::rows()));
        foreach (Master::DEFAULTS as $group => $options) {
            $this->assertSame($options, Master::options($group));
        }
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $config = $this->configured();
        Livewire::test(Settings::class)->fillForm(['administrative_master_data' => $config])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame($config, ApplicationSetting::current()->administrative_master_data);
        $audit = AuditEntry::where('event', 'settings.administrative_master_data_changed')->sole();
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame('1', (string) $audit->subject_id);
        $this->assertSame(Master::rows(), json_decode($audit->context['before'], true));
        $this->assertSame($config, json_decode($audit->context['after'], true));
        $this->assertSame('Mentoring QA', Master::options('development')['custom_development']);
        $this->assertSame($config, Livewire::test(Settings::class)->instance()->form->getState()['administrative_master_data']);
        $this->actingAs(User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]), 'web')
            ->get(Settings::getUrl(panel: 'admin'))->assertForbidden();
    }

    public function test_invalid_master_catalogs_are_rejected_without_mutating_settings(): void
    {
        $config = $this->configured();
        $setting = ApplicationSetting::create(['administrative_master_data' => $config]);
        $this->assertSame(1, $setting->id);
        $invalid = [
            array_replace($config, ['period' => []]),
            array_replace($config, ['period' => [['code' => 'BAD CODE', 'label' => 'QA']]]),
            array_replace($config, ['period' => [['code' => 'a', 'label' => 'QA'], ['code' => 'a', 'label' => 'Another']]]),
            array_replace($config, ['period' => [['code' => 'a', 'label' => 'QA'], ['code' => 'b', 'label' => ' qa ']]]),
            array_replace($config, ['unknown' => []]),
        ];
        foreach ($invalid as $data) {
            $this->reject(fn () => $setting->fresh()->update(['administrative_master_data' => $data]));
            $this->assertSame($config, $setting->fresh()->administrative_master_data);
        }
    }

    public function test_operational_actions_accept_only_current_group_and_capture_historic_reason_labels(): void
    {
        $s = new AssessmentScenario;
        $setting = ApplicationSetting::create(['administrative_master_data' => $this->configured()]);
        $lifecycle = app(PeriodLifecycle::class);
        $lifecycle->schedule($s->hr, $s->period->id);
        $lifecycle->advance($s->period->id);
        $oldDeadline = $s->period->fresh()->ends_at;
        $this->reject(fn () => $lifecycle->changeDeadline($s->hr, $s->period->id, $oldDeadline->addDay(), 'custom_assignment'));
        $this->assertEquals($oldDeadline, $s->period->fresh()->ends_at);
        $lifecycle->changeDeadline($s->hr, $s->period->id, $oldDeadline->addDay(), 'custom_period');
        $credentials = app(ReviewerCredentials::class);
        $account = $credentials->issue($s->hr, $s->period->id, ['type' => 'external_unidentified', 'quantity' => 1], (string) Str::uuid())[0]['account'];
        $mapping = app(AssignmentMapping::class);
        $mapping->confirm($s->hr, $s->period->id, [[
            'reviewer_account_id' => $account->id, 'period_employee_id' => $s->period->participants()->value('id'),
            'reviewer_category_id' => $s->category->id,
        ]]);
        $assignment = $account->assignments()->sole();
        $this->reject(fn () => $mapping->correct($s->hr, $assignment->id, 0, 'custom_access'));
        $this->assertNotNull($assignment->fresh());
        $this->reject(fn () => $credentials->changeAccess($s->hr, [$account->id], 'extend', null, 'custom_period'));
        $this->assertSame(1, $account->fresh()->credential_version);
        $credentials->changeAccess($s->hr, [$account->id], 'extend', null, 'custom_access');
        $mapping->correct($s->hr, $assignment->id, 0, 'custom_assignment');
        $this->assertNull($assignment->fresh());
        $lifecycle->returnToDraft($s->hr, $s->period->id, 'custom_period');
        $this->assertSame(PeriodStatus::Draft, $s->period->fresh()->status);

        $setting->update(['administrative_master_data' => null]);
        foreach ([
            'period.deadline_extended' => ['custom_period', 'Jadwal QA'],
            'period.returned_to_draft' => ['custom_period', 'Jadwal QA'],
            'assignment.cancelled' => ['custom_assignment', 'Mapping QA'],
            'reviewer.access_extended' => ['custom_access', 'Akses QA'],
        ] as $event => [$code, $label]) {
            $audit = AuditEntry::where('event', $event)->sole();
            $this->assertSame($code, $audit->context['reason_code']);
            $this->assertSame($label, $audit->context['reason_label']);
        }
        $this->reject(fn () => Master::reasonLabel('period', 'custom_period'));
    }

    public function test_development_owner_and_type_snapshot_survive_catalog_rename_removal_and_employee_deactivation(): void
    {
        $s = new AssessmentScenario;
        $period = app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        $this->travelTo($period->ends_at);
        app(PeriodLifecycle::class)->advance($period->id);
        app(ResultPublication::class)->process($s->hr, $period->id);
        app(ResultPublication::class)->publish($s->hr, $period->id);
        $owner = Employee::factory()->create(['full_name' => 'Koordinator QA']);
        $setting = ApplicationSetting::create(['administrative_master_data' => $this->configured()]);
        $activity = ['type' => 'custom_development', 'activity' => 'Latihan QA', 'target' => now()->addWeek()->toDateString(), 'status' => 'planned'];
        $data = [
            'period_employee_id' => $period->participants()->value('id'), 'title' => 'Rencana QA',
            'objective' => 'Tujuan QA', 'target_date' => now()->addWeek()->toDateString(), 'status' => 'planned',
            'responsible_employee_id' => $owner->id, 'activities' => [$activity],
        ];
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ManageDevelopmentPlans::class)->callAction('create', data: $data)->assertHasNoActionErrors();
        $plan = DevelopmentPlan::sole();
        $this->assertSame('Mentoring QA', $plan->activities[0]['type_label']);
        $this->assertSame('Koordinator QA', $plan->responsible_name);
        $this->assertDatabaseHas('audit_entries', ['event' => 'development.created', 'actor_id' => $s->hr->id]);
        $this->get(DevelopmentPlanResource::getUrl(panel: 'admin'))->assertOk()->assertSee('Koordinator QA');
        $this->assertSame(1, app(MasterDataDeletion::class)->blockers($owner)['Penanggung jawab pengembangan']);
        $owner->update(['full_name' => 'Nama QA Berubah', 'active' => false]);
        $setting->update(['administrative_master_data' => null]);
        $this->assertArrayHasKey('custom_development', $plan->fresh()->activityTypeOptions());
        $copy = $plan->fresh();
        $copy->activities = [$plan->activities[0], $plan->activities[0]];
        $this->assertSame('Mentoring QA (tidak tersedia untuk aktivitas baru)', $copy->activityTypeOptions()['custom_development']);
        Livewire::test(ManageDevelopmentPlans::class)->callAction(TestAction::make('edit')->table($plan), data: [
            'status' => 'in_progress', 'activities' => [array_replace($activity, ['status' => 'in_progress'])],
        ])->assertHasNoActionErrors();
        $this->assertSame('Mentoring QA', $plan->fresh()->activities[0]['type_label']);
        $this->assertSame('Koordinator QA', $plan->fresh()->responsible_name);
        $this->reject(fn () => $plan->fresh()->update(['activities' => [$activity, $activity]]));
        $this->reject(fn () => $plan->fresh()->update(['responsible_employee_id' => 999999]));
        $this->assertCount(1, $plan->fresh()->activities);
        $plan->fresh()->update(['responsible_employee_id' => null]);
        $this->assertNull($plan->fresh()->responsible_name);
        $this->reject(fn () => $plan->fresh()->update(['responsible_employee_id' => $owner->id]));
        // Simulate a record written before the additive migration: no type label snapshot.
        $legacy = array_replace($activity, ['type' => 'training']);
        DB::table('development_plans')->where('id', $plan->id)->update(['activities' => json_encode([$legacy], JSON_THROW_ON_ERROR)]);
        $retired = Master::rows();
        array_shift($retired['development']);
        $setting->update(['administrative_master_data' => $retired]);
        $this->assertSame('Rekomendasi Pelatihan (tidak tersedia untuk aktivitas baru)', $plan->fresh()->activityTypeOptions()['training']);
        $plan->fresh()->update(['activities' => [array_replace($legacy, ['status' => 'completed'])]]);
        $this->assertSame('Rekomendasi Pelatihan', $plan->fresh()->activities[0]['type_label']);
        $this->reject(fn () => $plan->fresh()->update(['activities' => [$legacy, $legacy]]));
        $this->actingAs(User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]), 'web')
            ->get(DevelopmentPlanResource::getUrl(panel: 'admin'))->assertForbidden();
    }

    private function reject(callable $action): void
    {
        try {
            $action();
            $this->fail('Invalid master data operation accepted.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }
}
