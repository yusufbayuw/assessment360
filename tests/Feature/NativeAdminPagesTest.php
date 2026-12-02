<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Filament\Pages\CompletionProgress;
use App\Filament\Pages\ImportData;
use App\Filament\Pages\MapReviewers;
use App\Filament\Pages\RolePermissions;
use App\Filament\Pages\UnitAnalytics;
use App\Models\AssessmentPeriod;
use App\Models\User;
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

    public function test_monitor_cannot_access_published_results_or_role_matrix(): void
    {
        $monitor = User::factory()->create(['role' => AdminRole::Monitor, 'active' => true]);
        $this->actingAs($monitor, 'web');
        $this->get(CompletionProgress::getUrl(panel: 'admin'))->assertOk();
        $this->get(UnitAnalytics::getUrl(panel: 'admin'))->assertForbidden();
        $this->get(RolePermissions::getUrl(panel: 'admin'))->assertForbidden();
    }
}
