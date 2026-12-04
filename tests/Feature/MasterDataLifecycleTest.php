<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Resources\Pages\ManageOrganizationalUnits;
use App\Models\AuditEntry;
use App\Models\Employee;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\ReviewerCategory;
use App\Models\User;
use App\Services\Assessment\MasterDataDeletion;
use App\Services\Assessment\MasterSpreadsheet;
use App\Services\Assessment\Workbook;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class MasterDataLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_super_admin_can_delete_unreferenced_inactive_master_data(): void
    {
        $super = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $hr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $unit = OrganizationalUnit::factory()->create();
        $deletion = app(MasterDataDeletion::class);

        try {
            $deletion->delete($super, $unit);
            $this->fail('Active master data deleted.');
        } catch (AuthorizationException) {
            $this->assertNotNull($unit->fresh());
        }
        $unit->update(['active' => false]);
        try {
            $deletion->delete($hr, $unit);
            $this->fail('HR deleted master data.');
        } catch (AuthorizationException) {
            $this->assertNotNull($unit->fresh());
        }

        $this->actingAs($super, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ManageOrganizationalUnits::class)
            ->callAction(TestAction::make('deleteMaster')->table($unit))->assertHasNoActionErrors();
        $this->assertNull($unit->fresh());
        foreach ([Employee::factory()->create(['active' => false]), Position::factory()->create(['active' => false]), ReviewerCategory::factory()->create(['active' => false])] as $record) {
            $deletion->delete($super, $record);
            $this->assertNull($record->fresh());
        }
        $this->assertSame(4, AuditEntry::where('event', 'master.deleted')->count());
        $this->assertDatabaseHas('audit_entries', ['event' => 'master.deleted', 'actor_id' => $super->id, 'subject_type' => 'OrganizationalUnit', 'subject_id' => $unit->id]);
    }

    public function test_json_references_and_foreign_keys_block_deletion_without_clearing_relations(): void
    {
        $scenario = new AssessmentScenario;
        $super = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $deletion = app(MasterDataDeletion::class);
        $scenario->employee->update(['active' => false]);
        $unit = $scenario->employee->organizationalUnit;
        $unit->update(['active' => false]);
        $position = $scenario->employee->position;
        $position->update(['active' => false]);
        $scenario->category->update(['active' => false]);

        $this->assertSame(1, $deletion->blockers($scenario->employee)['Cakupan pegawai periode']);
        $this->assertSame(1, $deletion->blockers($unit)['Pegawai']);
        $this->assertSame(1, $deletion->blockers($position)['Aturan instrumen']);
        $this->assertSame(1, $deletion->blockers($scenario->category)['Template pembobotan']);
        foreach ([$scenario->employee, $unit, $position, $scenario->category] as $record) {
            try {
                $deletion->delete($super, $record);
                $this->fail('Referenced master data deleted.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('delete', $error->errors());
                $this->assertNotNull($record->fresh());
            }
        }
        $this->assertSame($unit->id, $scenario->employee->fresh()->organizational_unit_id);
        $this->assertSame($position->id, $scenario->employee->fresh()->position_id);
        $this->assertDatabaseHas('period_instrument_rules', ['reviewer_category_id' => $scenario->category->id]);
    }

    public function test_position_hierarchy_and_legacy_import_preserve_relationships(): void
    {
        $hr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $parent = Position::factory()->create(['code' => 'ROOT']);
        $child = Position::factory()->create(['code' => 'CHILD', 'parent_id' => $parent->id]);
        $this->assertSame(2, $child->hierarchyDepth());
        $this->assertSame(2, $child->level);
        $master = app(MasterSpreadsheet::class);
        $workbook = app(Workbook::class);
        $path = tempnam(sys_get_temp_dir(), 'assessment360-position-');
        try {
            $oldHeaders = ['kode', 'nama', 'kategori', 'tingkat', 'aktif'];
            $workbook->write($path, $oldHeaders, [['CHILD', 'Jabatan diperbarui', 'Staf', 9, 'Ya']]);
            $rows = $workbook->read($path, $master->headers('positions'), $master->optionalHeaders('positions'));
            $this->assertSame(1, $master->apply($hr, 'positions', $rows));
            $this->assertSame($parent->id, $child->fresh()->parent_id);
            $this->assertSame(2, $child->fresh()->hierarchyDepth());
        } finally {
            unlink($path);
        }
        $parent->update(['active' => false]);
        $this->assertSame($parent->id, $child->fresh()->parent_id);
        $this->assertSame(1, app(MasterDataDeletion::class)->blockers($parent)['Jabatan bawahan']);
        $this->expectException(ValidationException::class);
        Position::factory()->create(['parent_id' => $parent->id]);
    }
}
