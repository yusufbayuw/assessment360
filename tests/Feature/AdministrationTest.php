<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Resources\EmployeeResource;
use App\Models\ApplicationSetting;
use App\Models\AuditEntry;
use App\Models\Employee;
use App\Models\OrganizationalUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AdministrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_administrative_role_is_required_for_the_panel(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();

        $hr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $this->actingAs($hr)->get(EmployeeResource::getUrl(panel: 'admin'))->assertOk();
        $this->get('/admin/settings')->assertForbidden();
    }

    public function test_admin_pages_and_reviewer_pages_are_not_cacheable_or_frameable(): void
    {
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $response = $this->actingAs($admin)->get('/admin/settings')->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $response = $this->get('/')->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_master_policy_and_module_setting_apply_server_side(): void
    {
        $hr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $analyst = User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]);

        $this->assertTrue(Gate::forUser($hr)->allows('create', Employee::class));
        $this->assertTrue(Gate::forUser($analyst)->allows('viewAny', Employee::class));
        $this->assertFalse(Gate::forUser($analyst)->allows('create', Employee::class));

        ApplicationSetting::create(['enabled_modules' => []]);
        $this->assertFalse(Gate::forUser($hr)->allows('create', Employee::class));
        $this->actingAs($hr)->get(EmployeeResource::getUrl(panel: 'admin'))->assertForbidden();
    }

    public function test_master_changes_are_audited_and_hierarchy_cycles_are_rejected(): void
    {
        $parent = OrganizationalUnit::factory()->create();
        $child = OrganizationalUnit::factory()->create(['parent_id' => $parent->id]);

        $this->assertSame(2, AuditEntry::where('event', 'master.created')->count());
        $this->expectException(ValidationException::class);
        $parent->update(['parent_id' => $child->id]);
    }

    public function test_the_system_administrator_can_open_settings(): void
    {
        $user = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->get('/admin/login')->assertOk()->assertSee('Gunakan email pengguna administrasi.')
            ->assertSee('Gunakan hanya pada perangkat pribadi tepercaya.');
        $this->actingAs($user)->get('/admin/settings')->assertOk()->assertSee('Yayasan Taruna Bakti')
            ->assertSee('Jumlah hari sebelum draf lama dibersihkan.')
            ->assertSee('1–365 hari')->assertSee('Masa berlaku unduhan ekspor dalam jam.');
    }
}
