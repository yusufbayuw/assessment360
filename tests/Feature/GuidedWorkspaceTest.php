<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Enums\PublicationApprovalPolicy;
use App\Enums\ResultValidity;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Pages\WorkspaceDashboard;
use App\Filament\Resources\Pages\ListReviewerAccounts;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\CustomAdminRole;
use App\Models\User;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReviewerCredentials;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class GuidedWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_use_guide_is_permission_aware_without_new_setup_state(): void
    {
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->actingAs($admin, 'web')->get('/admin')->assertOk()
            ->assertSee('Panduan memulai penilaian')->assertSee('Kesiapan Konfigurasi')
            ->assertSee('Instrumen Penilaian')->assertSee('Kebijakan Skor');
        $this->assertDatabaseCount('assessment_periods', 0);
        $monitor = User::factory()->create(['role' => AdminRole::Monitor, 'active' => true]);
        $this->actingAs($monitor, 'web')->get('/admin')->assertOk()
            ->assertSee('Belum ada periode penilaian yang tersedia sesuai cakupan dan kewenangan Anda.')
            ->assertDontSee('Panduan memulai penilaian')->assertDontSee('Kesiapan Konfigurasi');
        ApplicationSetting::current()->forceFill(['enabled_modules' => ['master']])->save();
        $this->actingAs($admin, 'web')->get('/admin')->assertOk()->assertDontSee('Panduan memulai penilaian');
    }

    public function test_draft_dashboard_context_does_not_make_draft_operational_or_override_active_default(): void
    {
        $s = new AssessmentScenario;
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        app(PeriodLifecycle::class)->advance($s->period->id);
        $draft = AssessmentPeriod::create([
            'name' => 'Draf Guided QA', 'year' => now()->year,
            'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(3),
        ]);
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(WorkspaceDashboard::class)->assertSet('filters.period_id', $s->period->id)
            ->assertSee('Pelaksanaan (saat ini)')->assertSee('Tindak lanjuti pengisian');
        Livewire::withQueryParams(['period' => $draft->id])->test(WorkspaceDashboard::class)
            ->assertSet('filters.period_id', $draft->id)
            ->assertSee('Persiapan (saat ini)')->assertSee('Periode masih draf.')
            ->assertSee('Kelola periode terpilih')->assertDontSee('Pegawai kurang penilai')
            ->assertDontSee('Terbitkan akun internal massal');
        Livewire::withQueryParams(['period' => $draft->id])->test(IssueReviewerAccounts::class)
            ->assertSet('data.period_id', null);
        $monitor = User::factory()->create(['role' => AdminRole::Monitor, 'active' => true]);
        $this->actingAs($monitor, 'web');
        Livewire::withQueryParams(['period' => $draft->id])->test(WorkspaceDashboard::class)
            ->assertSet('filters.period_id', $s->period->id)->assertDontSee('Draf Guided QA');
        $configuration = CustomAdminRole::factory()->create(['permissions' => ['configuration'], 'active' => true]);
        $configurator = User::factory()->create(['custom_admin_role_id' => $configuration->id, 'active' => true]);
        $this->actingAs($configurator, 'web');
        Livewire::test(WorkspaceDashboard::class)->assertSet('filters.period_id', $draft->id)
            ->assertSee('Kelola periode terpilih')->assertDontSee('Terbitkan akun internal massal');
        Livewire::withQueryParams(['period' => $s->period->id])->test(WorkspaceDashboard::class)
            ->assertSet('filters.period_id', $s->period->id)->assertSee('Kelola periode terpilih')
            ->assertDontSee('Panduan memulai penilaian');
    }

    public function test_guidance_handles_statuses_clarification_and_held_results(): void
    {
        $s = new AssessmentScenario(PublicationApprovalPolicy::MakerChecker);
        $period = app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        $this->actingAs($s->hr, 'web');
        foreach ([
            PeriodStatus::Scheduled->value => 'Periode terjadwal.',
            PeriodStatus::Open->value => 'Penilaian sedang berlangsung.',
            PeriodStatus::Closed->value => 'Pengisian ditutup.',
            PeriodStatus::Processing->value => 'Hasil sedang diproses.',
            PeriodStatus::Finalized->value => 'Hasil difinalisasi.',
            PeriodStatus::Published->value => 'Hasil telah dipublikasikan dan berlaku.',
            PeriodStatus::Archived->value => 'Hasil telah dipublikasikan dan berlaku.',
        ] as $status => $guidance) {
            // These are presentation-state fixtures; lifecycle transitions are covered separately.
            $period->forceFill(['status' => $status])->save();
            $this->get('/admin?period='.$period->id)->assertOk()->assertSee('Pekerjaan berikutnya')->assertSee($guidance);
        }
        $period->forceFill(['status' => PeriodStatus::Finalized, 'approval_return_reason' => 'Synthetic clarification'])->save();
        $this->get('/admin?period='.$period->id)->assertOk()->assertSee('Hasil memerlukan klarifikasi')->assertDontSee('Synthetic clarification');
        foreach ([ResultValidity::Review, ResultValidity::ReplacementPending, ResultValidity::Superseded] as $validity) {
            $period->forceFill(['status' => PeriodStatus::Published, 'result_validity' => $validity])->save();
            $this->get('/admin?period='.$period->id)->assertOk()->assertSee('Hasil periode ini tidak berlaku untuk digunakan.')
                ->assertSee($validity->label())->assertDontSee('Hasil telah dipublikasikan dan berlaku.');
        }
        $analyst = User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]);
        $this->actingAs($analyst, 'web')->get('/admin?period='.$period->id)->assertOk()
            ->assertDontSee($period->name)->assertDontSee('Pengolahan dan publikasi');
    }

    public function test_account_details_are_read_only_and_recipient_requires_permission(): void
    {
        $s = new AssessmentScenario;
        $s->employee->update(['full_name' => 'Synthetic Recipient Identity']);
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        $entry = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, ['type' => 'internal', 'quantity' => 1, 'employee_id' => $s->employee->id], (string) Str::uuid())[0];
        $account = $entry['account'];
        $action = TestAction::make('details')->table($account);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($s->hr, 'web');
        $component = Livewire::test(ListReviewerAccounts::class)->assertActionVisible($action)->mountAction($action)
            ->assertActionMounted($action);
        $detail = $component->instance()->getSchema($component->instance()->getMountedActionSchemaName())->toHtml();
        $this->assertStringContainsString('Synthetic Recipient Identity', $detail);
        $this->assertStringContainsString('Kredensial', $detail);
        $this->assertStringNotContainsString($entry['password'], $detail);
        $role = CustomAdminRole::factory()->create(['permissions' => ['reviewers'], 'active' => true]);
        $reader = User::factory()->create(['custom_admin_role_id' => $role->id, 'active' => true]);
        $this->actingAs($reader, 'web');
        $component = Livewire::test(ListReviewerAccounts::class)->assertActionVisible($action)->mountAction($action)
            ->assertActionMounted($action)->assertDontSee('Synthetic Recipient Identity')->assertDontSee($entry['password']);
        $detail = $component->instance()->getSchema($component->instance()->getMountedActionSchemaName())->toHtml();
        $this->assertStringContainsString($account->username, $detail);
        $this->assertStringNotContainsString('Penerima', $detail);
        $this->assertStringNotContainsString('Synthetic Recipient Identity', $detail);
        $this->assertStringNotContainsString($entry['password'], $detail);
        $this->assertDatabaseCount('reviewer_accounts', 1);
    }
}
