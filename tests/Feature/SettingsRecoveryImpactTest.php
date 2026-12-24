<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Enums\ResultValidity;
use App\Filament\Pages\Settings;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assessment\AdministrativeMasterData;
use App\Services\Assessment\PeriodLifecycle;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class SettingsRecoveryImpactTest extends TestCase
{
    use RefreshDatabase;

    public function test_stale_catalog_draft_survives_cancel_and_only_explicit_reload_discards_it(): void
    {
        $this->freezeTime();
        $this->signInAdmin();
        ApplicationSetting::create([]);
        $first = Livewire::test(Settings::class);
        $draft = AdministrativeMasterData::rows();
        $draft['development'][0]['label'] = 'Draf pelatihan QA';
        $draft['development'][1]['label'] = 'Draf tindak lanjut QA';
        $stale = Livewire::test(Settings::class)->fillForm([
            'organization_address' => 'Alamat draf QA',
            'administrative_master_data' => $draft,
        ]);
        $first->fillForm(['organization_address' => 'Alamat terbaru QA'])->call('save')->assertHasNoFormErrors();

        $stale->call('save')->assertSet('settingsConflict', true)->assertNotified('Pengaturan telah berubah')
            ->assertSee('Draf belum tersimpan')
            ->mountAction('reloadSettings')->assertActionMounted('reloadSettings')
            ->unmountAction()->assertSet('settingsConflict', true)
            ->assertSet('data.organization_address', 'Alamat draf QA')
            ->assertSet('data.administrative_master_data.development', fn (array $rows): bool => array_values($rows) === $draft['development']);
        $this->assertSame('Alamat terbaru QA', ApplicationSetting::current()->organization_address);
        $this->assertNull(ApplicationSetting::current()->administrative_master_data);
        $this->assertSame(1, AuditEntry::where('event', 'settings.updated')->count());

        $stale->callAction('reloadSettings')->assertNotified('Pengaturan terbaru dimuat')
            ->assertSet('settingsConflict', false)->assertSet('data.organization_address', 'Alamat terbaru QA')
            ->assertSet('data.administrative_master_data.development', fn (array $rows): bool => array_values($rows) === AdministrativeMasterData::rows()['development']);
        $this->assertSame(1, AuditEntry::where('event', 'settings.updated')->count());
        $stale->fillForm(['administrative_master_data' => $draft])->call('save')->assertHasNoFormErrors();
        $this->assertSame($draft, ApplicationSetting::current()->administrative_master_data);
        $this->assertSame('Alamat terbaru QA', ApplicationSetting::current()->organization_address);
    }

    public function test_disable_impact_is_counted_from_current_released_unresolved_work_and_requires_confirmation(): void
    {
        $this->freezeTime();
        $admin = $this->signInAdmin();
        ApplicationSetting::create([]);
        $scenario = new AssessmentScenario;
        app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        app(PeriodLifecycle::class)->advance($scenario->period->id);

        // Required overdue work remains unresolved; optional expired, view-only,
        // closed administratively, held results and resolved clarifications do not count.
        $required = $this->syntheticResult($scenario, 'required', daysAgo: 9);
        $this->syntheticResult($scenario, 'optional', daysAgo: 1);
        $this->syntheticResult($scenario, 'optional', daysAgo: 9);
        $this->syntheticResult($scenario, 'none');
        $this->syntheticResult($scenario, 'required', validity: ResultValidity::Review);
        $followup = $this->syntheticResult($scenario, 'required', daysAgo: 9);
        $followup->administrativeFollowup()->create(['recorded_by' => $admin->id, 'reason' => 'Selesai QA']);
        $clarification = $this->syntheticResult($scenario, 'required');
        $clarification->acknowledgement()->create(['confirmed_at' => now(), 'clarification_requested' => true, 'response' => 'Klarifikasi QA']);
        $resolved = $this->syntheticResult($scenario, 'required');
        $resolved->acknowledgement()->create(['confirmed_at' => now(), 'clarification_requested' => true, 'resolved_at' => now(), 'resolved_by' => $admin->id, 'resolution' => 'Selesai QA']);

        $selected = array_values(array_diff(array_keys(ApplicationSetting::MODULES), ['reviewer_portal', 'results']));
        $impact = ['open_periods' => 1, 'pending_confirmations' => 2, 'pending_clarifications' => 1];
        $page = Livewire::test(Settings::class)->fillForm(['enabled_modules' => $selected, 'application_name' => 'Draf QA']);
        $page->call('save')->assertActionMounted('confirmModuleImpact')->assertSet('pendingModuleImpact', $impact);
        $this->assertNull(ApplicationSetting::current()->enabled_modules);
        $this->assertSame(0, AuditEntry::where('event', 'settings.updated')->count());
        $page->unmountAction()->assertSet('data.application_name', 'Draf QA');
        $this->assertTrue(ApplicationSetting::enabled('results'));
        $this->assertTrue(ApplicationSetting::enabled('reviewer_portal'));

        $page->call('save')->assertActionMounted('confirmModuleImpact')->callMountedAction()->assertNotified('Pengaturan disimpan');
        $this->assertSame($selected, ApplicationSetting::current()->enabled_modules);
        $this->assertSame('Draf QA', ApplicationSetting::current()->application_name);
        $this->assertSame($impact, json_decode(AuditEntry::where('event', 'settings.updated')->sole()->context['confirmed_module_impact'], true));
        $this->assertSame($required->checksum, $required->fresh()->checksum);
        $this->assertNull($clarification->acknowledgement->fresh()->resolved_at);
        $this->assertSame(PeriodStatus::Open, $scenario->period->fresh()->status);
        $this->get('/')->assertNotFound();
        $this->get('/pegawai')->assertNotFound();
        $this->get(Settings::getUrl(panel: 'admin'))->assertOk();

        $page->fillForm(['enabled_modules' => array_keys(ApplicationSetting::MODULES)])->call('save')->assertActionNotMounted();
        $this->assertTrue(ApplicationSetting::enabled('reviewer_portal'));
        $this->assertTrue(ApplicationSetting::enabled('results'));
        $this->get('/pegawai')->assertOk();
    }

    public function test_changed_impact_and_stale_version_cannot_be_confirmed_silently(): void
    {
        $this->signInAdmin();
        ApplicationSetting::create([]);
        $scenario = new AssessmentScenario;
        app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        app(PeriodLifecycle::class)->advance($scenario->period->id);
        $selected = array_values(array_diff(array_keys(ApplicationSetting::MODULES), ['reviewer_portal']));
        $page = Livewire::test(Settings::class)->fillForm(['enabled_modules' => $selected]);
        $page->call('save')->assertActionMounted('confirmModuleImpact')->assertSet('pendingModuleImpact', ['open_periods' => 1]);

        $scenario->period->forceFill(['status' => PeriodStatus::Closed])->save();
        $page->callMountedAction()->assertNotified('Dampak modul telah berubah')->assertSet('pendingModuleImpact', null);
        $this->assertTrue(ApplicationSetting::enabled('reviewer_portal'));
        $this->assertSame(0, AuditEntry::where('event', 'settings.updated')->count());

        $scenario->period->forceFill(['status' => PeriodStatus::Open])->save();
        $page->call('save')->assertActionMounted('confirmModuleImpact');
        Livewire::test(Settings::class)->fillForm(['application_name' => 'Admin lain QA'])->call('save');
        $page->callMountedAction()->assertNotified('Pengaturan telah berubah')->assertSet('settingsConflict', true);
        $this->assertTrue(ApplicationSetting::enabled('reviewer_portal'));
        $this->assertSame('Admin lain QA', ApplicationSetting::current()->application_name);
        $this->assertSame(1, AuditEntry::where('event', 'settings.updated')->count());
    }

    public function test_unaffected_toggles_save_normally_and_unmounted_confirmation_cannot_save(): void
    {
        $this->signInAdmin();
        ApplicationSetting::create([]);
        $page = Livewire::test(Settings::class)->fillForm(['enabled_modules' => []]);
        $page->call('mountAction', 'confirmModuleImpact')->call('callMountedAction');
        $this->assertNull(ApplicationSetting::current()->enabled_modules);
        $this->assertSame(0, AuditEntry::where('event', 'settings.updated')->count());
        $page->call('save')->assertActionNotMounted()->assertNotified('Pengaturan disimpan');
        $this->assertSame([], ApplicationSetting::current()->enabled_modules);
    }

    private function signInAdmin(): User
    {
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $admin;
    }

    private function syntheticResult(AssessmentScenario $scenario, string $mode, int $daysAgo = 1, ResultValidity $validity = ResultValidity::Normal): AggregateResult
    {
        $period = AssessmentPeriod::create([
            'name' => 'Dampak QA '.$mode.' '.AssessmentPeriod::count(),
            'year' => now()->year,
            'starts_at' => now()->subDays(15),
            'ends_at' => now()->subDays(10),
            'scoring_policy_id' => $scenario->period->scoring_policy_id,
            'employee_portal_policy' => ['enabled' => true, 'confirmation' => $mode, 'allow_response' => true, 'deadline_days' => 7],
        ]);
        $period->forceFill(['status' => PeriodStatus::Published, 'published_at' => now()->subDays($daysAgo), 'result_validity' => $validity])->save();
        $employee = $scenario->employee;
        $participant = $period->participants()->create([
            'employee_id' => $employee->id,
            'organizational_unit_id' => $employee->organizational_unit_id,
            'position_id' => $employee->position_id,
            'identity_snapshot' => ['name' => 'Pegawai sintetis QA'],
        ]);

        return AggregateResult::create([
            'assessment_period_id' => $period->id,
            'period_employee_id' => $participant->id,
            'comparability_key' => str_repeat('a', 64),
            'checksum' => str_repeat('b', 64),
            'report' => [],
        ]);
    }
}
