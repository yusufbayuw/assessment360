<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PublicationApprovalPolicy;
use App\Filament\Pages\BulkIssueReviewers;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Resources\InstrumentTemplateResource;
use App\Filament\Resources\InstrumentVersionResource;
use App\Filament\Resources\Pages\ListReviewerAccounts;
use App\Filament\Resources\Pages\ManageAssessmentPeriods;
use App\Filament\Resources\Pages\ManageInstrumentTemplates;
use App\Filament\Resources\Pages\ManageInstrumentVersions;
use App\Filament\Resources\ReviewerAccountResource;
use App\Models\ApplicationSetting;
use App\Models\CustomAdminRole;
use App\Models\InstrumentTemplate;
use App\Models\User;
use App\Services\Assessment\PeriodLifecycle;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class SimplifiedNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_instrument_workspace_always_exposes_template_management_and_preserves_existing_routes(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $role = CustomAdminRole::factory()->create(['permissions' => ['configuration'], 'active' => true]);
        $actor = User::factory()->create(['custom_admin_role_id' => $role->id, 'active' => true]);
        $this->actingAs($actor, 'web');
        $this->get(InstrumentVersionResource::getUrl())->assertOk()->assertSee('Instrumen Penilaian')->assertSee('Kelola Templat');
        Livewire::test(ManageInstrumentVersions::class)->assertActionVisible('templates')->assertActionHidden('create');
        Livewire::test(ManageInstrumentTemplates::class)->assertActionVisible('versions');
        $this->get(InstrumentTemplateResource::getUrl())->assertOk()->assertSee('Kembali ke Instrumen Penilaian');

        InstrumentTemplate::create(['code' => 'SIM-QA', 'name' => 'Templat sintetis']);
        Livewire::test(ManageInstrumentVersions::class)->assertActionVisible('create')->assertActionVisible('resume');
        $this->assertDatabaseCount('instrument_versions', 0);

        ApplicationSetting::current()->forceFill(['enabled_modules' => ['master']])->save();
        $this->get(InstrumentVersionResource::getUrl())->assertForbidden();
        $this->get(InstrumentTemplateResource::getUrl())->assertForbidden();
    }

    public function test_account_workspace_links_use_current_filter_and_preserve_read_only_permissions(): void
    {
        $s = new AssessmentScenario;
        $period = app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($s->hr, 'web');
        $filter = ['assessment_period_id' => ['value' => $period->id]];
        $issueUrl = IssueReviewerAccounts::getUrl(['period' => $period->id]);
        $bulkUrl = BulkIssueReviewers::getUrl(['period' => $period->id]);
        $this->get(ReviewerAccountResource::getUrl(parameters: ['filters' => $filter]))
            ->assertOk()->assertSee($issueUrl)->assertSee($bulkUrl);
        Livewire::test(ListReviewerAccounts::class)
            ->assertActionExists('issue', fn (Action $action): bool => $action->getUrl() === IssueReviewerAccounts::getUrl())
            ->filterTable('assessment_period_id', $period->id)
            ->assertActionExists('issue', fn (Action $action): bool => $action->getUrl() === $issueUrl)
            ->assertActionExists('bulkIssue', fn (Action $action): bool => $action->getUrl() === $bulkUrl)
            ->removeTableFilter('assessment_period_id')
            ->assertActionExists('bulkIssue', fn (Action $action): bool => $action->getUrl() === BulkIssueReviewers::getUrl());
        $this->get($issueUrl)->assertOk();
        $this->get($bulkUrl)->assertOk();

        $role = CustomAdminRole::factory()->create(['permissions' => ['reviewers'], 'active' => true]);
        $readOnly = User::factory()->create(['custom_admin_role_id' => $role->id, 'active' => true]);
        $this->actingAs($readOnly, 'web')->get(ReviewerAccountResource::getUrl())->assertOk();
        Livewire::test(ListReviewerAccounts::class)->assertActionHidden('issue')->assertActionHidden('bulkIssue');
        $this->get($issueUrl)->assertForbidden();
        $this->get($bulkUrl)->assertForbidden();
        $this->assertDatabaseCount('reviewer_accounts', 0);

        $this->actingAs($s->hr, 'web');
        ApplicationSetting::current()->forceFill(['enabled_modules' => ['master']])->save();
        $this->get(ReviewerAccountResource::getUrl())->assertForbidden();
        $this->get($issueUrl)->assertForbidden();
        $this->get($bulkUrl)->assertForbidden();
    }

    public function test_period_sections_preserve_advanced_values_and_scheduling_controls(): void
    {
        $s = new AssessmentScenario(PublicationApprovalPolicy::Direct);
        $period = $s->period;
        $period->update([
            'publish_not_before' => $period->ends_at->addHour()->startOfMinute(),
            'result_interpretation_policy' => [
                'bands' => [['minimum_score' => 0, 'label' => 'Contoh']],
                'target' => 75, 'self_comparison' => 'others', 'unit_minimum' => 4,
            ],
            'employee_portal_policy' => [
                'enabled' => true, 'confirmation' => 'required', 'allow_response' => true, 'deadline_days' => 7,
            ],
        ]);
        $period->refresh();
        $rules = $period->instrumentRules()->get(['position_id', 'reviewer_category_id', 'instrument_version_id'])->toArray();
        $before = [$period->publication_policy, $period->publish_not_before->timestamp, $period->result_interpretation_policy, $period->employee_portal_policy];
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($s->hr, 'web');
        $component = Livewire::test(ManageAssessmentPeriods::class)->mountAction(TestAction::make('edit')->table($period))
            ->assertActionMounted(TestAction::make('edit')->table($period))
            ->assertSchemaStateSet(['publication_policy' => 'direct']);
        $this->assertStringContainsString('Kebijakan publikasi: Persetujuan langsung', $component->instance()->getSchema($component->instance()->getMountedActionSchemaName())->toHtml());
        $component->fillForm(['name' => 'Periode sintetis diperbarui'])
            ->callMountedAction()->assertHasNoActionErrors();
        $period->refresh();
        $this->assertSame('Periode sintetis diperbarui', $period->name);
        $this->assertSame($before, [$period->publication_policy, $period->publish_not_before->timestamp, $period->result_interpretation_policy, $period->employee_portal_policy]);
        $this->assertSame($rules, $period->instrumentRules()->get(['position_id', 'reviewer_category_id', 'instrument_version_id'])->toArray());

        // An authorized system administrator can still edit the advanced policy.
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->actingAs($admin, 'web');
        $component = Livewire::test(ManageAssessmentPeriods::class)->mountAction(TestAction::make('edit')->table($period))
            ->fillForm(['publication_policy' => 'maker_checker']);
        $this->assertStringContainsString('Kebijakan publikasi: Maker-checker (dua pengguna)', $component->instance()->getSchema($component->instance()->getMountedActionSchemaName())->toHtml());
        $component->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(PublicationApprovalPolicy::MakerChecker, $period->fresh()->publication_policy);
        $this->assertDatabaseHas('audit_entries', ['event' => 'publication.policy_changed', 'actor_id' => $admin->id]);
        $this->assertTrue(app(PeriodLifecycle::class)->configurationReadiness($admin, $period->fresh())['ready']);
        app(PeriodLifecycle::class)->schedule($admin, $period->id);
        $this->assertNotNull($s->version->fresh()->frozen_at);
    }
}
