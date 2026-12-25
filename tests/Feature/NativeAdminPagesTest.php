<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Filament\Pages\CompletionProgress;
use App\Filament\Pages\ImportData;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Pages\ManageAssignments;
use App\Filament\Pages\MapReviewers;
use App\Filament\Pages\ProcessResults;
use App\Filament\Pages\ReportFiles;
use App\Filament\Pages\RolePermissions;
use App\Filament\Pages\Settings;
use App\Filament\Pages\UnitAnalytics;
use App\Filament\Resources\AggregateResultResource;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Filament\Resources\AuditEntryResource;
use App\Filament\Resources\DevelopmentPlanResource;
use App\Filament\Resources\DocumentTemplateResource;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\InstrumentTemplateResource;
use App\Filament\Resources\InstrumentVersionResource;
use App\Filament\Resources\OrganizationalUnitResource;
use App\Filament\Resources\PositionResource;
use App\Filament\Resources\ReviewerAccountResource;
use App\Filament\Resources\ReviewerCategoryResource;
use App\Filament\Resources\ScoringPolicyResource;
use App\Filament\Resources\UserResource;
use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\User;
use App\Services\Assessment\CompletionMonitoring;
use App\Services\Assessment\ReviewerCredentials;
use Database\Seeders\AssessmentDemoSeeder;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->get(MapReviewers::getUrl(panel: 'admin'))->assertOk()
            ->assertSee('Pilih periode dengan peserta dan aturan yang sudah dibekukan.')
            ->assertSee('Penugasan dibuat hanya setelah pratinjau dan konfirmasi.');
        $this->get(ImportData::getUrl(panel: 'admin'))->assertOk()
            ->assertSee('Unggah template XLSX yang sesuai, maksimal 5 MB.')
            ->assertSee('Pratinjau dan konfirmasi diperlukan sebelum perubahan disimpan.');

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
        $assignment = AssessmentAssignment::where('assessment_period_id', $period->id)
            ->where('status', AssignmentStatus::Pending->value)
            ->whereHas('reviewerAccount', fn ($query) => $query->whereNull('revoked_at')->whereNull('expires_at'))
            ->whereHas('participant')->firstOrFail();
        $reviewer = $assignment->reviewerAccount;
        $participant = $assignment->participant;
        $category = $assignment->reviewer_category_id;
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
        $assignments = AssessmentAssignment::where('assessment_period_id', $period->id)->get();
        $completed = $assignments->where('status', AssignmentStatus::Completed)->values();
        $pending = $assignments->where('status', AssignmentStatus::Pending)->values();
        $this->assertGreaterThan(0, $completed->count());
        $this->assertGreaterThan(0, $pending->count());
        $this->assertSame($assignments->count(), $summary['assignments']);
        $this->assertSame($completed->count(), $summary['complete']);
        $this->assertSame($completed->count(), array_sum(array_column($summary['units'], 'complete')));
        $this->assertSame($completed->count(), array_sum(array_column($summary['categories'], 'complete')));
        Livewire::test(CompletionProgress::class)
            ->set('data.period_id', $period->id)
            ->set('tableRecordsPerPage', 100)
            ->filterTable('progress', 'completed')
            ->assertCanSeeTableRecords($completed)
            ->assertCanNotSeeTableRecords($pending)
            ->sortTable('participant.identity_snapshot.name')
            ->assertCanSeeTableRecords($completed)
            ->filterTable('progress', 'pending')
            ->assertCanSeeTableRecords($pending)
            ->assertCanNotSeeTableRecords($completed);
    }

    public function test_admin_resource_routes_enforce_role_matrix_with_populated_data(): void
    {
        $this->seed(AssessmentDemoSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = AdminRole::SuperAdministrator;
        $hr = AdminRole::HumanResources;
        $analyst = AdminRole::Analyst;
        $monitor = AdminRole::Monitor;
        $all = [$admin, $hr, $analyst, $monitor];
        $operators = [$admin, $hr];
        $results = [$admin, $hr, $analyst];
        $matrix = [
            CompletionProgress::class => [$admin, $hr, $monitor],
            ImportData::class => $operators,
            IssueReviewerAccounts::class => $operators,
            MapReviewers::class => $operators,
            ManageAssignments::class => $operators,
            ProcessResults::class => $operators,
            ReportFiles::class => $all,
            RolePermissions::class => [$admin],
            Settings::class => [$admin],
            UnitAnalytics::class => $results,
            AggregateResultResource::class => $results,
            AssessmentPeriodResource::class => $operators,
            AuditEntryResource::class => [$admin],
            DevelopmentPlanResource::class => $operators,
            DocumentTemplateResource::class => [$admin],
            EmployeeResource::class => $all,
            InstrumentTemplateResource::class => $operators,
            InstrumentVersionResource::class => $operators,
            OrganizationalUnitResource::class => $all,
            PositionResource::class => $all,
            ReviewerAccountResource::class => $operators,
            ReviewerCategoryResource::class => $all,
            ScoringPolicyResource::class => $operators,
            UserResource::class => [$admin],
        ];

        foreach ($all as $role) {
            $user = User::factory()->create(['role' => $role, 'active' => true]);
            $this->actingAs($user, 'web')->get('/admin')->assertOk();
            foreach ($matrix as $page => $allowed) {
                $response = $this->get($page::getUrl(panel: 'admin'));
                $this->assertSame(in_array($role, $allowed, true) ? 200 : 403, $response->getStatusCode(), $role->value.': '.$page);
            }
        }
    }

    public static function sidebarRoles(): array
    {
        return [
            'super admin' => [AdminRole::SuperAdministrator],
            'SDM' => [AdminRole::HumanResources],
            'analyst' => [AdminRole::Analyst],
            'monitor' => [AdminRole::Monitor],
            'SDM with only master enabled' => [AdminRole::HumanResources, true],
        ];
    }

    #[DataProvider('sidebarRoles')]
    public function test_sidebar_follows_workflow_and_respects_role_and_module_permissions(AdminRole $role, bool $masterOnly = false): void
    {
        $this->seed(AssessmentDemoSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = AdminRole::SuperAdministrator;
        $hr = AdminRole::HumanResources;
        $analyst = AdminRole::Analyst;
        $monitor = AdminRole::Monitor;
        $all = [$admin, $hr, $analyst, $monitor];
        $operators = [$admin, $hr];
        $results = [$admin, $hr, $analyst];
        $ordered = [
            OrganizationalUnitResource::class => $all,
            PositionResource::class => $all,
            EmployeeResource::class => $all,
            ReviewerCategoryResource::class => $all,
            InstrumentVersionResource::class => $operators,
            ScoringPolicyResource::class => $operators,
            AssessmentPeriodResource::class => $operators,
            ReviewerAccountResource::class => $operators,
            MapReviewers::class => $operators,
            ManageAssignments::class => $operators,
            CompletionProgress::class => [$admin, $hr, $monitor],
            ProcessResults::class => $operators,
            AggregateResultResource::class => $results,
            UnitAnalytics::class => $results,
            DevelopmentPlanResource::class => $operators,
            ReportFiles::class => $all,
            ImportData::class => $operators,
            Settings::class => [$admin],
            RolePermissions::class => [$admin],
            UserResource::class => [$admin],
            DocumentTemplateResource::class => [$admin],
            AuditEntryResource::class => [$admin],
        ];

        $paths = [];
        foreach ($ordered as $page => $roles) {
            $paths[$page] = parse_url($page::getUrl(panel: 'admin'), PHP_URL_PATH);
        }

        foreach ([InstrumentTemplateResource::class, IssueReviewerAccounts::class] as $page) {
            $paths[$page] = parse_url($page::getUrl(panel: 'admin'), PHP_URL_PATH);
        }

        // Filament's NavigationManager is request-scoped. Each dataset receives a
        // fresh Laravel application, rather than reusing mounted navigation after
        // switching users inside one feature-test application instance.
        if ($masterOnly) {
            ApplicationSetting::updateOrCreate(['id' => 1], ['enabled_modules' => ['master']]);
        }
        $user = User::factory()->create(['role' => $role, 'active' => true]);
        $response = $this->actingAs($user, 'web')->get('/admin')->assertOk();
        $visible = $this->sidebarPaths($response->getContent(), $paths);
        $this->assertNotContains($paths[InstrumentTemplateResource::class], $visible);
        $this->assertNotContains($paths[IssueReviewerAccounts::class], $visible);
        if ($masterOnly) {
            foreach ([InstrumentVersionResource::class, AssessmentPeriodResource::class, IssueReviewerAccounts::class, ReviewerAccountResource::class, MapReviewers::class, ManageAssignments::class, CompletionProgress::class, ProcessResults::class, AggregateResultResource::class, Settings::class, UserResource::class] as $page) {
                $this->assertNotContains($paths[$page], $visible);
            }
            $this->assertContains($paths[OrganizationalUnitResource::class], $visible);
            $this->assertContains($paths[ImportData::class], $visible);

            return;
        }

        $expected = [];
        foreach ($ordered as $page => $roles) {
            if (in_array($role, $roles, true)) {
                $expected[] = $paths[$page];
            }
        }
        $this->assertSame($expected, $visible, $role->value);
    }

    private function sidebarPaths(string $html, array $knownPaths): array
    {
        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $navigation = $xpath->query('(//*[contains(concat(" ", normalize-space(@class), " "), " fi-sidebar-nav ")])[1]//a[@href]');
        $this->assertGreaterThan(0, $navigation->length, 'Sidebar navigation is missing.');
        $paths = [];
        foreach ($navigation as $link) {
            $path = parse_url($link->getAttribute('href'), PHP_URL_PATH);
            if (in_array($path, $knownPaths, true)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    public function test_only_recipient_administrators_can_see_named_reviewer_recipient(): void
    {
        $this->seed(AssessmentDemoSeeder::class);
        $hr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $period = AssessmentPeriod::where('status', PeriodStatus::Open->value)->firstOrFail();
        $entry = app(ReviewerCredentials::class)->issue($hr, $period->id, [
            'type' => 'external_named', 'recipient_name' => 'Penerima Sintetis Rahasia', 'quantity' => 1,
        ], (string) Str::uuid())[0];
        $url = ReviewerAccountResource::getUrl(panel: 'admin');

        $this->actingAs($hr, 'web')->get($url)->assertOk()
            ->assertSee('Penerima Sintetis Rahasia')->assertDontSee($entry['password']);
        $this->actingAs($admin, 'web')->get($url)->assertOk()
            ->assertSee($entry['account']->username)->assertSee('Penerima Sintetis Rahasia')->assertDontSee($entry['password']);
        $this->get(route('admin.letters.print', $entry['account']))->assertRedirect(IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => [$entry['account']->id]]));

        foreach ([AdminRole::Analyst, AdminRole::Monitor] as $role) {
            $restricted = User::factory()->create(['role' => $role, 'active' => true]);
            $this->actingAs($restricted, 'web')->get($url)->assertForbidden();
            $this->get(route('admin.letters.print', $entry['account']))->assertForbidden();
        }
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
