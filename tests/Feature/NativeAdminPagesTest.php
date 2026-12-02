<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Filament\Pages\CompletionProgress;
use App\Filament\Pages\ImportData;
use App\Filament\Pages\MapReviewers;
use App\Filament\Pages\RolePermissions;
use App\Filament\Pages\UnitAnalytics;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\ReviewerAccount;
use App\Models\User;
use App\Services\Assessment\CompletionMonitoring;
use Database\Seeders\AssessmentDemoSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class NativeAdminPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_native_admin_pages_render_with_demo_data(): void
    {
        $this->seed(AssessmentDemoSeeder::class);
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        foreach ([CompletionProgress::class, UnitAnalytics::class, RolePermissions::class, ImportData::class] as $page) {
            $this->assertSame(200, $this->get($page::getUrl(panel: 'admin'))->getStatusCode(), $page);
        }
        $this->get(MapReviewers::getUrl(panel: 'admin'))->assertForbidden();

        $hr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $this->actingAs($hr, 'web');
        $this->get(MapReviewers::getUrl(panel: 'admin'))->assertOk();
        $this->get(ImportData::getUrl(panel: 'admin'))->assertOk();
        $this->get(RolePermissions::getUrl(panel: 'admin'))->assertForbidden();

        $this->actingAs($admin, 'web');

        $period = AssessmentPeriod::where('status', PeriodStatus::Open->value)->firstOrFail();
        Livewire::test(CompletionProgress::class)
            ->set('data.period_id', $period->id)
            ->assertSee('Status Penugasan')
            ->assertSee('Monitoring Pengisian');
    }

    public function test_mapping_preview_is_invalidated_when_form_changes_and_confirmation_is_idempotent(): void
    {
        $this->seed(AssessmentDemoSeeder::class);
        $hr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $this->actingAs($hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $period = AssessmentPeriod::where('status', PeriodStatus::Open->value)->firstOrFail();
        $reviewer = ReviewerAccount::where('assessment_period_id', $period->id)->firstOrFail();
        $participant = $period->participants()->firstOrFail();
        $category = array_key_first($period->frozen_scoring_policy['categories']);
        $count = AssessmentAssignment::count();
        $page = Livewire::test(MapReviewers::class)
            ->fillForm([
                'period_id' => $period->id,
                'mode' => 'reviewer',
                'category_id' => $category,
                'reviewer_id' => $reviewer->id,
                'participant_ids' => [$participant->id],
            ])
            ->call('previewMapping')
            ->assertHasNoErrors()
            ->assertSet('previewPeriod', $period->id)
            ->assertSee('Sudah Ada');

        $page->set('data.participant_ids', [])
            ->assertSet('preview', [])
            ->assertSet('previewPeriod', null);
        $this->assertSame($count, AssessmentAssignment::count());

        $page->set('data.participant_ids', [$participant->id])
            ->call('previewMapping')
            ->assertHasNoErrors()
            ->call('confirmMapping')
            ->assertHasNoErrors()
            ->assertSet('preview', []);
        $this->assertSame($count, AssessmentAssignment::count());
    }

    public function test_monitoring_table_filters_and_counts_agree_with_demo_records(): void
    {
        $this->seed(AssessmentDemoSeeder::class);
        $monitor = User::factory()->create(['role' => AdminRole::Monitor, 'active' => true]);
        $this->actingAs($monitor, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $period = AssessmentPeriod::where('status', PeriodStatus::Open->value)->firstOrFail();
        $summary = app(CompletionMonitoring::class)->summary($monitor, $period);
        $this->assertSame(32, $summary['assignments']);
        $this->assertSame(16, $summary['complete']);
        $this->assertSame(16, array_sum(array_column($summary['units'], 'complete')));
        $this->assertSame(16, array_sum(array_column($summary['categories'], 'complete')));

        $completed = AssessmentAssignment::where('assessment_period_id', $period->id)->where('status', AssignmentStatus::Completed->value)->get();
        $pending = AssessmentAssignment::where('assessment_period_id', $period->id)->where('status', AssignmentStatus::Pending->value)->get();
        Livewire::test(CompletionProgress::class)
            ->set('data.period_id', $period->id)
            ->filterTable('progress', 'completed')
            ->assertCanSeeTableRecords($completed)
            ->assertCanNotSeeTableRecords($pending)
            ->sortTable('participant.identity_snapshot.name')
            ->assertCanSeeTableRecords($completed)
            ->filterTable('progress', 'pending')
            ->assertCanSeeTableRecords($pending)
            ->assertCanNotSeeTableRecords($completed);
    }

    public function test_monitor_cannot_access_published_results_or_role_matrix(): void
    {
        $monitor = User::factory()->create(['role' => AdminRole::Monitor, 'active' => true]);
        $this->actingAs($monitor, 'web');
        $this->get(CompletionProgress::getUrl(panel: 'admin'))->assertOk();
        $this->get(UnitAnalytics::getUrl(panel: 'admin'))->assertForbidden();
        $this->get(RolePermissions::getUrl(panel: 'admin'))->assertForbidden();
    }
}
