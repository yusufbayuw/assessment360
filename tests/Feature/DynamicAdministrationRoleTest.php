<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Pages\AssessmentReadiness;
use App\Filament\Pages\CompletionProgress;
use App\Filament\Pages\ProcessResults;
use App\Filament\Pages\ReportFiles;
use App\Filament\Pages\RolePermissions;
use App\Filament\Pages\UnitAnalytics;
use App\Filament\Resources\AggregateResultResource;
use App\Filament\Resources\CustomAdminRoleResource;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\Pages\ManageCustomAdminRoles;
use App\Filament\Resources\Pages\ManageUsers;
use App\Models\AggregateResult;
use App\Models\CustomAdminRole;
use App\Models\Employee;
use App\Models\OrganizationalUnit;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\AssignmentReadiness;
use App\Services\Assessment\CompletionMonitoring;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\PublishedAnalytics;
use App\Services\Assessment\ReportCatalog;
use App\Services\Assessment\ReportDelivery;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\Workbook;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class DynamicAdministrationRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_configuration_and_assignment_use_native_actions_and_protect_system_authority(): void
    {
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->get(RolePermissions::getUrl(panel: 'admin'))->assertOk()->assertSee('Kelola Peran Khusus');
        Livewire::test(ManageCustomAdminRoles::class)->callAction('create', data: [
            'name' => 'Analis Unit QA', 'permissions' => ['results', 'results.export'], 'active' => true,
        ])->assertHasNoActionErrors();
        $role = CustomAdminRole::where('name', 'Analis Unit QA')->firstOrFail();
        Livewire::test(ManageCustomAdminRoles::class)->callAction(TestAction::make('edit')->table($role), data: [
            'name' => 'Analis Unit QA', 'permissions' => ['results.export'], 'active' => true,
        ])->assertHasActionErrors(['permissions']);
        $this->assertSame(['results', 'results.export'], $role->fresh()->permissions);
        $this->get(CustomAdminRoleResource::getUrl(panel: 'admin'))->assertOk()->assertSee('Analis Unit QA');
        $unit = OrganizationalUnit::factory()->create();
        Livewire::test(ManageUsers::class)->callAction('create', data: [
            'name' => 'Akun QA', 'email' => 'qa-role@example.test', 'password' => 'qa-synthetic-12345',
            'custom_admin_role_id' => $role->id, 'scope_unit_id' => $unit->id, 'scope_include_subunits' => true, 'active' => true,
        ])->assertHasNoActionErrors();
        $user = User::where('email', 'qa-role@example.test')->firstOrFail();
        $this->assertSame(AdminRole::Monitor, $user->role);
        $this->assertTrue($user->hasPermission('results'));
        $this->assertFalse($user->hasPermission('monitoring'));
        $this->assertFalse($user->hasPermission('system'));
        $this->assertSame([$unit->id], $user->unitScopeIds());
        $this->assertDatabaseHas('audit_entries', ['event' => 'admin_role.created']);
        $this->assertDatabaseHas('audit_entries', ['event' => 'user.created']);
        Livewire::test(ManageCustomAdminRoles::class)->callAction(TestAction::make('edit')->table($role), data: [
            'name' => 'Analis Unit QA', 'permissions' => ['results', 'results.export', 'monitoring'], 'active' => true,
        ])->assertHasNoActionErrors();
        $this->assertTrue($user->hasPermission('monitoring'));
        $this->assertDatabaseHas('audit_entries', ['event' => 'admin_role.updated']);
        session()->flush();
        $this->actingAs($user, 'web')->get(CustomAdminRoleResource::getUrl(panel: 'admin'))->assertForbidden();
        $this->get('/admin/settings')->assertForbidden();
        $role->update(['active' => false]);
        $this->assertFalse($user->hasPermission('results'));
        $this->get('/admin')->assertForbidden();
        $this->actingAs($admin, 'web');
        try {
            $admin->update(['scope_unit_id' => $unit->id]);
            $this->fail('System administrator scope changed.');
        } catch (ValidationException) {
            $this->assertNull($admin->fresh()->scope_unit_id);
        }
        $this->expectException(ValidationException::class);
        $role->update(['permissions' => ['system']]);
    }

    public function test_scoped_result_monitoring_and_export_paths_use_frozen_participant_units(): void
    {
        Queue::fake();
        Storage::fake('local');
        $scenario = new AssessmentScenario;
        $root = OrganizationalUnit::factory()->create(['name' => 'Unit QA Induk']);
        $child = OrganizationalUnit::factory()->create(['name' => 'Unit QA Anak', 'parent_id' => $root->id]);
        $outside = OrganizationalUnit::factory()->create(['name' => 'Unit QA Luar']);
        $scenario->employee->update(['full_name' => 'Peserta QA Induk', 'organizational_unit_id' => $root->id]);
        $second = Employee::factory()->create(['full_name' => 'Peserta QA Anak', 'organizational_unit_id' => $child->id, 'position_id' => $scenario->employee->position_id]);
        $third = Employee::factory()->create(['full_name' => 'Peserta QA Luar', 'organizational_unit_id' => $outside->id, 'position_id' => $scenario->employee->position_id]);
        $scenario->period->update(['scope_employee_ids' => [$scenario->employee->id, $second->id, $third->id]]);
        $period = app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        app(PeriodLifecycle::class)->advance($period->id);
        $period->refresh();
        $entry = app(ReviewerCredentials::class)->issue($scenario->hr, $period->id, ['type' => 'external_unidentified', 'quantity' => 1], (string) Str::uuid())[0];
        app(AssignmentMapping::class)->confirm($scenario->hr, $period->id, $period->participants()->get()->map(fn ($person): array => [
            'reviewer_account_id' => $entry['account']->id, 'period_employee_id' => $person->id, 'reviewer_category_id' => $scenario->category->id,
        ])->all());
        $role = CustomAdminRole::factory()->create(['permissions' => ['monitoring', 'results', 'results.export', 'master.read', 'configuration', 'results.process', 'publication']]);
        $user = User::factory()->create(['custom_admin_role_id' => $role->id, 'active' => true, 'scope_unit_id' => $root->id, 'scope_include_subunits' => true]);
        $this->assertFalse($user->hasPermission('master.read'));
        $this->assertFalse($user->hasPermission('configuration'));
        $this->assertFalse($user->hasPermission('results.process'));
        $this->assertFalse($user->hasPermission('publication'));
        $monitoring = app(CompletionMonitoring::class)->summary($user, $period);
        $this->assertSame(2, $monitoring['participants']);
        $this->assertSame(2, $monitoring['assignments']);
        $this->assertSame(1, $monitoring['reviewers']);
        $this->assertNotContains($outside->name, array_column($monitoring['units'], 'name'));
        $this->assertCount(2, app(AssignmentReadiness::class)->rows($user, $period));
        $catalog = app(ReportCatalog::class);
        $this->assertCount(2, iterator_to_array($catalog->records($user, 'completion', ['period_id' => $period->id])));
        $this->actingAs($user, 'web');
        $this->get(CompletionProgress::getUrl(panel: 'admin'))->assertOk()->assertSee('Peserta QA Induk')->assertSee('Peserta QA Anak')->assertDontSee('Peserta QA Luar');
        $this->get(AssessmentReadiness::getUrl(panel: 'admin'))->assertOk()->assertDontSee('Peserta QA Luar');
        $this->get(EmployeeResource::getUrl(panel: 'admin'))->assertForbidden();
        $this->get(ProcessResults::getUrl(panel: 'admin'))->assertForbidden();
        // Movement after scheduling must not change the unit of the historical participant.
        $third->update(['organizational_unit_id' => $root->id]);
        $this->travelTo($period->ends_at->addSecond());
        app(PeriodLifecycle::class)->advance($period->id);
        $publication = app(ResultPublication::class);
        $publication->process($scenario->hr, $period->id);
        $publication->publish($scenario->hr, $period->id);
        $period->refresh();
        $this->assertCount(2, AggregateResult::published()->visibleTo($user)->get());
        $hidden = AggregateResult::whereHas('participant', fn ($q) => $q->where('employee_id', $third->id))->firstOrFail();
        $visible = AggregateResult::whereHas('participant', fn ($q) => $q->where('employee_id', $second->id))->firstOrFail();
        $this->assertFalse(Gate::forUser($user)->allows('view', $hidden));
        $this->get(AggregateResultResource::getUrl('view', ['record' => $hidden], panel: 'admin'))->assertNotFound();
        $this->get(AggregateResultResource::getUrl('view', ['record' => $visible], panel: 'admin'))->assertOk()->assertSee('Peserta QA Anak');
        $this->get(UnitAnalytics::getUrl(panel: 'admin'))->assertOk()->assertDontSee('Unit QA Luar');
        $this->assertCount(2, app(PublishedAnalytics::class)->unitSummaries($user, $period));
        $this->assertCount(2, iterator_to_array($catalog->records($user, 'aggregates', ['period_id' => $period->id])));
        $summary = $catalog->summary($user, 'period', ['period_id' => $period->id]);
        $this->assertSame('2', $summary['items'][1]['value']);
        $delivery = app(ReportDelivery::class);
        $export = $delivery->request($user, 'aggregates', 'xlsx', ['period_id' => $period->id, '_unit_ids' => [$outside->id]]);
        $this->assertSame([$root->id, $child->id], $export->parameters['_unit_ids']);
        $delivery->generate($export->id);
        $this->assertTrue($export->fresh()->ready());
        $rows = app(Workbook::class)->read(Storage::disk('local')->path($export->path()), $catalog->headers('aggregates'));
        $this->assertCount(2, $rows);
        $this->assertStringNotContainsString('Peserta QA Luar', json_encode($rows));
        $this->get(route('admin.report-download', $export))->assertOk();
        $global = User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]);
        $globalExport = $delivery->request($global, 'aggregates', 'xlsx', ['period_id' => $period->id]);
        $delivery->generate($globalExport->id);
        $this->assertTrue($globalExport->fresh()->ready());
        $this->assertArrayNotHasKey('_unit_ids', $globalExport->parameters);
        $global->update(['scope_unit_id' => $root->id]);
        $this->assertFalse(Gate::forUser($global)->allows('view', $globalExport));
        $pending = $delivery->request($user, 'aggregates', 'xlsx', ['period_id' => $period->id]);
        $child->update(['parent_id' => null]);
        $this->get(route('admin.report-download', $export))->assertForbidden();
        $delivery->generate($pending->id);
        $this->assertSame('permission', $pending->fresh()->failure_code);
        $this->assertSame([$root->id], $user->fresh()->unitScopeIds());
        $this->assertCount(1, AggregateResult::published()->visibleTo($user->fresh())->get());
    }

    public function test_result_read_export_process_and_publish_are_independent(): void
    {
        $scenario = new AssessmentScenario;
        $period = app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        $this->travelTo($period->ends_at->addSecond());
        app(PeriodLifecycle::class)->advance($period->id);
        $make = fn (array $permissions): User => User::factory()->create([
            'custom_admin_role_id' => CustomAdminRole::factory()->create(['permissions' => $permissions])->id, 'active' => true,
        ]);
        $processor = $make(['results.process']);
        $publisher = $make(['publication']);
        $reader = $make(['results']);
        $service = app(ResultPublication::class);
        $this->assertTrue(Gate::forUser($processor)->allows('process', [AggregateResult::class, $period]));
        $this->assertFalse(Gate::forUser($processor)->allows('publish', [AggregateResult::class, $period]));
        try {
            $service->process($publisher, $period->id);
            $this->fail('Publisher could process without permission.');
        } catch (AuthorizationException) {
            $this->assertFalse($publisher->hasPermission('results.process'));
        }
        $service->process($processor, $period->id);
        try {
            $service->publish($processor, $period->id);
            $this->fail('Processor could publish without permission.');
        } catch (AuthorizationException) {
            $this->assertFalse($processor->hasPermission('publication'));
        }
        $service->publish($publisher, $period->id);
        $result = AggregateResult::firstOrFail();
        $this->actingAs($reader, 'web')->get(AggregateResultResource::getUrl('view', ['record' => $result], panel: 'admin'))->assertOk()->assertDontSee('Ekspor Laporan');
        $this->get(UnitAnalytics::getUrl(panel: 'admin'))->assertOk()->assertDontSee('Ekspor Rekap Periode');
        $this->get(ReportFiles::getUrl(panel: 'admin'))->assertForbidden();
        $this->assertFalse(app(ReportCatalog::class)->available($reader, 'individual'));
        $this->assertNotNull(app(ReportCatalog::class)->summary($reader, 'individual', ['result_id' => $result->id]));
    }
}
