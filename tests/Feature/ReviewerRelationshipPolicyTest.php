<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Resources\Pages\ManageReviewerCategories;
use App\Models\AssessmentAssignment;
use App\Models\AuditEntry;
use App\Models\Employee;
use App\Models\Position;
use App\Models\ReviewerAccount;
use App\Models\ReviewerCategory;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\AssignmentReadiness;
use App\Services\Assessment\AssignmentSpreadsheet;
use App\Services\Assessment\ParticipantPlans;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerRelationshipPolicy;
use App\Services\Assessment\ScoringConfiguration;
use App\Services\Assessment\Workbook;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class ReviewerRelationshipPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function reject(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('Expected validation failure.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, $e->validator->errors()->first());
        }
    }

    private function issue(AssessmentScenario $s, ?Employee $employee = null): ReviewerAccount
    {
        return app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, [
            'type' => $employee ? 'internal' : 'external_unidentified', 'quantity' => 1,
            'employee_id' => $employee?->id,
        ], (string) Str::uuid())[0]['account'];
    }

    public function test_native_master_save_and_snapshot_copy_validate_quota(): void
    {
        $s = new AssessmentScenario;
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $rule = ['type' => 'same_position', 'cross_unit' => true, 'allow_exception' => false, 'target' => 3, 'maximum' => 4];
        Livewire::test(ManageReviewerCategories::class)->callAction('create', data: [
            'code' => 'REL-QA', 'name' => 'Relasi QA', 'is_self' => false, 'active' => true,
            'default_weight' => 100, 'default_minimum' => 2, 'anonymous' => true,
            'relationship_policy' => $rule,
        ])->assertHasNoActionErrors();
        $category = ReviewerCategory::where('code', 'REL-QA')->firstOrFail();
        $this->assertSame($rule, $category->relationship_policy);
        $legacy = ['reviewer_category_id' => $category->id, 'minimum' => 3, 'weight' => 100];
        $this->assertSame(['type' => 'manual'], ScoringConfiguration::formRows([$legacy])[0]['relationship_policy']);
        $this->reject(fn () => $category->update(['relationship_policy' => [...$rule, 'maximum' => 2]]), 'Target');
        $category->refresh();
        $row = ['reviewer_category_id' => $category->id, ...$category->policyDefaults(), 'instrument_version_id' => $s->version->id];
        $policy = $s->period->scoringPolicy;
        $policy->update(['categories' => [$row]]);
        $plans = app(ParticipantPlans::class);
        $plans->save($s->hr, $s->period->id, [$s->employee->id], $plans->template($s->hr, $policy->id));
        $category->update(['relationship_policy' => null]);
        $policy->update(['categories' => [[...$row, 'relationship_policy' => null]]]);
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        $frozen = $s->period->participants()->firstOrFail()->frozen_configuration['categories'][$category->id];
        $this->assertSame($rule, $frozen['relationship_policy']);
        $this->assertSame(2, $frozen['minimum']);
        $this->assertArrayNotHasKey('relationship_policy', ScoringConfiguration::snapshot($policy->fresh())['categories'][$category->id]);
    }

    public function test_frozen_direct_supervisor_rule_and_authorized_exceptions_on_all_write_paths(): void
    {
        $s = new AssessmentScenario;
        $supervisor = Employee::factory()->create();
        $s->employee->update(['supervisor_id' => $supervisor->id]);
        $rule = ['type' => 'direct_supervisor', 'cross_unit' => true, 'allow_exception' => true, 'target' => 2, 'maximum' => 2];
        $s->period->scoringPolicy->update(['categories' => [[
            'reviewer_category_id' => $s->category->id, 'weight' => 100, 'minimum' => 1, 'anonymous' => false, 'relationship_policy' => $rule,
        ]]]);
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        $person = $s->period->participants()->firstOrFail();
        $s->employee->update(['supervisor_id' => null]); // never use mutable live organization data
        $valid = $this->issue($s, $supervisor);
        $wrong = $this->issue($s);
        $extra = $this->issue($s);
        $own = $this->issue($s, $s->employee);
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $mapping = app(AssignmentMapping::class);
        $spreadsheet = app(AssignmentSpreadsheet::class);
        $pair = fn (ReviewerAccount $reviewer, ?string $reason = null): array => [
            'reviewer_account_id' => $reviewer->id, 'period_employee_id' => $person->id,
            'reviewer_category_id' => $s->category->id, 'exception_reason' => $reason,
        ];
        $excel = fn (ReviewerAccount $reviewer, ?string $reason = null): array => [
            'row' => 2, 'nama_pengguna' => $reviewer->username, 'nomor_pegawai' => $person->identity_snapshot['number'],
            'kode_kategori' => $s->category->code, 'alasan_pengecualian' => $reason,
        ];
        $this->reject(fn () => $mapping->preview($s->hr, $s->period->id, [$pair($wrong)]), 'Hubungan');
        $this->reject(fn () => $mapping->confirm($s->hr, $s->period->id, [$pair($wrong, 'Pengecualian QA')]), 'Hubungan');
        $this->reject(fn () => $spreadsheet->apply($s->hr, $s->period->id, [$excel($wrong, 'QA')]), 'Hubungan');
        $this->reject(fn () => $mapping->confirm($admin, $s->period->id, [$pair($wrong, '   ')]), 'Hubungan');
        $this->reject(fn () => $mapping->confirm($admin, $s->period->id, [$pair($own, 'QA')]), 'Penilaian diri');
        $this->assertSame(1, $mapping->confirm($s->hr, $s->period->id, [$pair($valid), $pair($valid)]));
        $this->assertSame(0, $mapping->confirm($s->hr, $s->period->id, [$pair($valid)]));
        $readiness = app(AssignmentReadiness::class)->rows($s->hr, $s->period->fresh())->first();
        $this->assertSame(2, $readiness['target']);
        $this->assertSame(1, $readiness['target_gap']);
        $this->assertEquals('QA', $spreadsheet->preview($admin, $s->period->id, [$excel($wrong, 'QA')])[0]['exception_reason']);
        $this->assertSame(1, $spreadsheet->apply($admin, $s->period->id, [$excel($wrong, 'QA')]));
        $this->assertSame(0, $spreadsheet->apply($s->hr, $s->period->id, [$excel($wrong)])); // idempotent
        $audit = AuditEntry::where('event', 'assignment.relationship_exception')->sole();
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame('QA', $audit->context['reason']);
        $this->reject(fn () => $mapping->confirm($admin, $s->period->id, [$pair($extra, 'QA')]), 'Maksimum');
        $assignment = AssessmentAssignment::where('reviewer_account_id', $valid->id)->firstOrFail();
        $this->reject(fn () => $mapping->correct($s->hr, $assignment->id, $assignment->revision, 'replacement', $pair($extra)), 'Hubungan');
        $this->assertDatabaseHas('assessment_assignments', ['id' => $assignment->id]);
        $replacement = $mapping->correct($admin, $assignment->id, $assignment->revision, 'replacement', $pair($extra, 'Koreksi QA'));
        $this->assertNotNull($replacement);
        $this->assertSame(2, AssessmentAssignment::count());
        $this->assertSame(2, AuditEntry::where('event', 'assignment.relationship_exception')->count());
    }

    public function test_structural_relationships_use_frozen_position_unit_and_direct_reporting(): void
    {
        $s = new AssessmentScenario;
        $managerPosition = Position::factory()->create();
        $s->employee->position->update(['parent_id' => $managerPosition->id]);
        $manager = Employee::factory()->create(['position_id' => $managerPosition->id, 'organizational_unit_id' => $s->employee->organizational_unit_id]);
        $s->employee->update(['supervisor_id' => $manager->id]);
        $peer = Employee::factory()->create(['position_id' => $s->employee->position_id, 'organizational_unit_id' => $s->employee->organizational_unit_id]);
        $otherUnit = Employee::factory()->create(['position_id' => $s->employee->position_id]);
        $childPosition = Position::factory()->create(['parent_id' => $s->employee->position_id]);
        $child = Employee::factory()->create(['position_id' => $childPosition->id, 'organizational_unit_id' => $s->employee->organizational_unit_id, 'supervisor_id' => $s->employee->id]);
        $s->period->update(['scope_employee_ids' => [$s->employee->id, $manager->id, $peer->id, $otherUnit->id, $child->id]]);
        $s->period->scoringPolicy->update(['categories' => [[
            'reviewer_category_id' => $s->category->id, 'weight' => 100, 'minimum' => 3, 'instrument_version_id' => $s->version->id,
        ]]]);
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        $participants = $s->period->participants()->get()->keyBy('employee_id');
        $target = $participants->get($s->employee->id);
        $check = function (string $type, Employee $employee, bool $cross, bool $expected) use ($s, $participants, $target): void {
            $account = ReviewerAccount::whereHas('recipient', fn ($query) => $query->where('employee_id', $employee->id))->first() ?? $this->issue($s, $employee);
            $policy = ReviewerRelationshipPolicy::normalize(['type' => $type, 'cross_unit' => $cross], 1, false);
            $this->assertSame($expected, ReviewerRelationshipPolicy::matches($policy, $account, $participants->get($employee->id), $target));
        };
        $s->employee->position->update(['parent_id' => null]); // frozen position is authoritative
        $child->update(['supervisor_id' => null]);
        $check('position_supervisor', $manager, false, true);
        $check('position_subordinate', $child, false, true);
        $check('direct_subordinate', $child, false, true);
        $check('same_position', $peer, false, true);
        $check('same_position', $manager, false, false);
        $check('same_position', $otherUnit, false, false);
        $check('same_position', $otherUnit, true, true);
        $check('same_unit', $manager, false, true);
        $check('same_unit', $otherUnit, true, false);
        $check('external', $manager, false, false);
    }

    public function test_optional_excel_column_and_legacy_three_columns(): void
    {
        $s = new AssessmentScenario;
        $s->period->scoringPolicy->update(['categories' => [[
            'reviewer_category_id' => $s->category->id, 'weight' => 100, 'minimum' => 1, 'anonymous' => false,
            'relationship_policy' => ['type' => 'same_unit', 'allow_exception' => true, 'maximum' => 2],
        ]]]);
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        $account = $this->issue($s);
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $workbook = app(Workbook::class);
        $spreadsheet = app(AssignmentSpreadsheet::class);
        $headers = [...AssignmentSpreadsheet::HEADERS, ...AssignmentSpreadsheet::OPTIONAL_HEADERS];
        $values = [$account->username, $s->employee->employee_number, $s->category->code];
        $path = tempnam(sys_get_temp_dir(), 'relationship-qa-');
        try {
            $workbook->write($path, AssignmentSpreadsheet::HEADERS, [$values]);
            $rows = $workbook->read($path, $headers, AssignmentSpreadsheet::OPTIONAL_HEADERS);
            $this->reject(fn () => $spreadsheet->preview($admin, $s->period->id, $rows), 'Hubungan');
            $workbook->write($path, $headers, [[...$values, 'QA exception']]);
            $rows = $workbook->read($path, $headers, AssignmentSpreadsheet::OPTIONAL_HEADERS);
            $this->reject(fn () => $spreadsheet->apply($s->hr, $s->period->id, $rows), 'Hubungan');
            $this->assertSame(1, $spreadsheet->apply($admin, $s->period->id, $rows));
        } finally {
            unlink($path);
        }
    }

    public function test_maximum_is_atomic_for_batches_and_stale_preview(): void
    {
        $s = new AssessmentScenario;
        $s->period->scoringPolicy->update(['categories' => [[
            'reviewer_category_id' => $s->category->id, 'weight' => 100, 'minimum' => 1, 'anonymous' => false,
            'relationship_policy' => ['type' => 'external', 'maximum' => 1],
        ]]]);
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        $person = $s->period->participants()->firstOrFail();
        $pair = fn (ReviewerAccount $reviewer): array => ['reviewer_account_id' => $reviewer->id, 'period_employee_id' => $person->id, 'reviewer_category_id' => $s->category->id];
        $first = $pair($this->issue($s));
        $second = $pair($this->issue($s));
        $mapping = app(AssignmentMapping::class);
        $mapping->preview($s->hr, $s->period->id, [$second]);
        $this->reject(fn () => $mapping->confirm($s->hr, $s->period->id, [$first, $second]), 'Maksimum');
        $this->assertSame(0, AssessmentAssignment::count());
        $this->assertSame(1, $mapping->confirm($s->hr, $s->period->id, [$first]));
        $this->reject(fn () => $mapping->confirm($s->hr, $s->period->id, [$second]), 'Maksimum');
        $this->assertSame(1, AssessmentAssignment::count());
    }
}
