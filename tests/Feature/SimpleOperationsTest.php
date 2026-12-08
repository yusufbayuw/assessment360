<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Filament\Pages\MapReviewers;
use App\Filament\Pages\ReportFiles;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Filament\Resources\Pages\ManageAssessmentPeriods;
use App\Models\AssessmentPeriod;
use App\Models\Employee;
use App\Models\ReportExport;
use App\Models\ReviewerCategory;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\AssignmentReadiness;
use App\Services\Assessment\ParticipantPlans;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReportDelivery;
use App\Services\Assessment\ReviewerCredentials;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class SimpleOperationsTest extends TestCase
{
    use RefreshDatabase;

    public static function operators(): array
    {
        return ['SDM' => [AdminRole::HumanResources], 'Super Admin' => [AdminRole::SuperAdministrator]];
    }

    #[DataProvider('operators')]
    public function test_duplicate_period_copies_preparation_not_operational_records(AdminRole $role): void
    {
        $s = new AssessmentScenario;
        $s->hr->update(['role' => $role]);
        $inactive = Employee::factory()->create(['organizational_unit_id' => $s->employee->organizational_unit_id, 'position_id' => $s->employee->position_id]);
        $s->period->update(['scope_employee_ids' => [$s->employee->id, $inactive->id], 'include_subunits' => true]);
        $plans = app(ParticipantPlans::class);
        $plans->save($s->hr, $s->period->id, [$s->employee->id, $inactive->id], $plans->template($s->hr, $s->period->scoring_policy_id), $s->period->scoring_policy_id);
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        app(PeriodLifecycle::class)->advance($s->period->id);
        $entry = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, ['type' => 'external_unidentified', 'quantity' => 1], (string) Str::uuid())[0];
        $participant = $s->period->participants()->where('employee_id', $s->employee->id)->firstOrFail();
        app(AssignmentMapping::class)->confirm($s->hr, $s->period->id, [[
            'reviewer_account_id' => $entry['account']->id, 'period_employee_id' => $participant->id, 'reviewer_category_id' => $s->category->id,
        ]]);
        $inactive->update(['active' => false]);
        $source = $s->period->fresh();
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ManageAssessmentPeriods::class)
            ->callAction(TestAction::make('duplicate')->table($source), data: [
                'name' => 'Periode QA berikutnya', 'starts_at' => now()->addDay()->format('Y-m-d H:i:s'), 'ends_at' => now()->addDays(2)->format('Y-m-d H:i:s'),
            ])->assertHasNoActionErrors();
        $copy = AssessmentPeriod::where('name', 'Periode QA berikutnya')->firstOrFail();
        $this->assertSame(PeriodStatus::Draft, $copy->status);
        $this->assertSame([$s->employee->id], $copy->scope_employee_ids);
        $this->assertSame($source->scoring_policy_id, $copy->scoring_policy_id);
        $this->assertTrue($copy->include_subunits);
        $this->assertNull($copy->frozen_scoring_policy);
        $this->assertNull($copy->published_at);
        $this->assertNull($copy->publish_not_before);
        $this->assertSame(0, $copy->participants()->count());
        $this->assertSame(1, $copy->instrumentRules()->count());
        $this->assertSame($source->instrumentRules()->first()->instrument_version_id, $copy->instrumentRules()->first()->instrument_version_id);
        $this->assertSame(1, $copy->participantPlans()->count());
        $this->assertEquals($source->participantPlans()->where('employee_id', $s->employee->id)->first()->configuration, $copy->participantPlans()->first()->configuration);
        $this->assertDatabaseCount('reviewer_accounts', 1);
        $this->assertDatabaseCount('assessment_assignments', 1);
        $this->assertDatabaseHas('audit_entries', ['event' => 'period.duplicated', 'actor_id' => $s->hr->id, 'subject_id' => $copy->id]);
        $this->assertSame(2, $source->participants()->count());
        $this->get(AssessmentPeriodResource::getUrl('participants', ['period' => $copy->id], panel: 'admin'))->assertOk();
        app(PeriodLifecycle::class)->schedule($s->hr, $copy->id);
        $this->assertSame(1, $copy->participants()->count());
        $this->assertSame(PeriodStatus::Scheduled, $copy->fresh()->status);
        $this->assertSame(PeriodStatus::Open, $source->fresh()->status);
    }

    #[DataProvider('operators')]
    public function test_self_mapping_uses_own_account_and_frozen_category_with_preview(AdminRole $role): void
    {
        $s = new AssessmentScenario;
        $s->hr->update(['role' => $role]);
        $second = Employee::factory()->create(['organizational_unit_id' => $s->employee->organizational_unit_id, 'position_id' => $s->employee->position_id]);
        $self = ReviewerCategory::factory()->create(['code' => 'SELF-QA', 'name' => 'Penilaian diri QA', 'is_self' => true]);
        $s->period->scoringPolicy->update(['categories' => [
            ['reviewer_category_id' => $s->category->id, 'weight' => 90, 'minimum' => 3, 'anonymous' => true],
            ['reviewer_category_id' => $self->id, 'weight' => 10, 'minimum' => 1, 'anonymous' => false, 'instrument_version_id' => $s->version->id],
        ]]);
        $s->period->update(['scope_employee_ids' => [$s->employee->id, $second->id]]);
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        $account = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, ['type' => 'internal', 'quantity' => 1, 'employee_id' => $s->employee->id], (string) Str::uuid())[0]['account'];
        app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, ['type' => 'external_unidentified', 'quantity' => 1], (string) Str::uuid());
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $component = Livewire::test(MapReviewers::class)
            ->fillForm(['period_id' => $s->period->id, 'mode' => 'self'])
            ->call('previewMapping')->assertHasNoErrors()->assertSet('selfSummary.missing', 1)->assertSet('selfSummary.already', 0)
            ->assertSee('Pratinjau penilaian diri');
        $preview = $component->get('preview');
        $this->assertCount(1, $preview);
        $this->assertSame($account->id, $preview[0]['attributes']['reviewer_account_id']);
        $this->assertSame($s->employee->id, $s->period->participants()->findOrFail($preview[0]['attributes']['period_employee_id'])->employee_id);
        $this->assertSame($self->id, $preview[0]['attributes']['reviewer_category_id']);
        $this->assertDatabaseCount('assessment_assignments', 0);
        $component->call('confirmMapping')->assertHasNoErrors()->assertSet('preview', []);
        $this->assertDatabaseCount('assessment_assignments', 1);
        $component->call('previewMapping')->assertHasNoErrors()->assertSet('selfSummary.already', 1)->assertSet('preview', []);
        $this->assertDatabaseCount('assessment_assignments', 1);
        $this->assertSame($self->id, $account->assignments()->firstOrFail()->reviewer_category_id);
        app(ReviewerCredentials::class)->revoke($s->hr, $account);
        $component->call('previewMapping')->assertHasNoErrors()->assertSet('selfSummary.missing', 1)
            ->assertSet('selfSummary.inactive', 1)->assertSet('selfSummary.already', 0)
            ->assertSet('preview', [])->assertSee('Periksa Akses Akun');
        $this->assertDatabaseCount('assessment_assignments', 1);
        $this->travelTo($s->period->ends_at);
        app(PeriodLifecycle::class)->advance($s->period->id);
        $rows = app(AssignmentReadiness::class)->rows($s->hr, $s->period->fresh());
        $this->assertSame('closed_shortfall', $rows->first()['status']);
    }

    public function test_repeat_export_is_owner_only_and_switches_oversized_pdf_to_xlsx(): void
    {
        $s = new AssessmentScenario;
        Queue::fake();
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        $service = app(ReportDelivery::class);
        $previous = $service->request($s->hr, 'completion', 'pdf', ['period_id' => $s->period->id]);
        $service->markFailed($previous->id, 'pdf_size');
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ReportFiles::class)->callAction(TestAction::make('repeat')->table($previous->fresh()))->assertHasNoActionErrors();
        $next = ReportExport::whereKeyNot($previous->id)->firstOrFail();
        $this->assertSame('xlsx', $next->format);
        $this->assertSame($previous->parameters, $next->parameters);
        $this->assertSame('queued', $next->status);
        $this->assertSame('failed', $previous->fresh()->status);
        $this->assertDatabaseHas('audit_entries', ['event' => 'export.repeated', 'subject_id' => $next->id]);
        $other = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        try {
            $service->repeat($other, $previous);
            $this->fail('Other operator repeated private export');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('report_exports', 2);
        }
        try {
            $service->repeat($s->hr, $next);
            $this->fail('Running export repeated');
        } catch (ValidationException) {
            $this->assertDatabaseCount('report_exports', 2);
        }
        $this->travelTo($next->expires_at);
        $repeated = $service->repeat($s->hr, $next);
        $this->assertSame('xlsx', $repeated->format);
        $this->assertNotSame($next->id, $repeated->id);
        $this->assertTrue($repeated->expires_at > now());
    }
}
