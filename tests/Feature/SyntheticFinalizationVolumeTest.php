<?php

namespace Tests\Feature;

use App\Enums\PeriodStatus;
use App\Enums\PublicationApprovalPolicy;
use App\Enums\ResultStatus;
use App\Models\AggregateResult;
use App\Models\AssessmentResponse;
use App\Models\AuditEntry;
use App\Models\Employee;
use App\Models\EmployeePortalAccount;
use App\Models\ReviewerCategory;
use App\Models\User;
use App\Services\Assessment\EmployeePortal;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReportDelivery;
use App\Services\Assessment\ResultPublication;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class SyntheticFinalizationVolumeTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_volume_finalization_and_aggregate_export(): void
    {
        Storage::fake('local');
        Queue::fake();
        $scenario = new AssessmentScenario(PublicationApprovalPolicy::MakerChecker);
        $scenario->period->update(['employee_portal_policy' => ['enabled' => true, 'confirmation' => 'none']]);
        $definition = [];
        $codes = [];
        for ($dimension = 1; $dimension <= 10; $dimension++) {
            $questions = [];
            for ($question = 1; $question <= 10; $question++) {
                $code = "q_{$dimension}_{$question}";
                $codes[] = $code;
                $questions[] = [
                    'code' => $code, 'label' => "Pertanyaan {$code}", 'weight' => 10,
                    'type' => 'numeric', 'min' => 1, 'max' => 5, 'required' => true,
                    'allow_na' => false, 'active' => true, 'reverse' => false,
                ];
            }
            $definition[] = [
                'code' => "dim_{$dimension}", 'label' => "Dimensi {$dimension}", 'weight' => 10,
                'indicators' => [['code' => 'indicator', 'label' => 'Indikator', 'weight' => 100, 'questions' => $questions]],
            ];
        }
        $scenario->version->update(['definition' => $definition]);
        $other = ReviewerCategory::factory()->create();
        $scenario->period->scoringPolicy->update(['categories' => [
            ['reviewer_category_id' => $scenario->category->id, 'weight' => 60, 'minimum' => 3],
            ['reviewer_category_id' => $other->id, 'weight' => 40, 'minimum' => 3],
        ]]);
        $scenario->period->instrumentRules()->create([
            'position_id' => $scenario->employee->position_id,
            'reviewer_category_id' => $other->id,
            'instrument_version_id' => $scenario->version->id,
        ]);
        $people = Employee::factory()->count(499)->create([
            'position_id' => $scenario->employee->position_id,
            'organizational_unit_id' => $scenario->employee->organizational_unit_id,
        ]);
        $scenario->period->update(['scope_employee_ids' => [$scenario->employee->id, ...$people->modelKeys()]]);
        $period = app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        app(PeriodLifecycle::class)->advance($period->id);

        // Use real encrypted, de-linked response records. Mapping and submission workflow
        // regression is covered separately by SyntheticMappingVolumeTest.
        foreach ($period->participants()->pluck('id') as $participantId) {
            foreach ([$scenario->category->id, $other->id] as $categoryId) {
                foreach ([2, 3, 4] as $answer) {
                    AssessmentResponse::create([
                        'assessment_period_id' => $period->id,
                        'period_employee_id' => $participantId,
                        'reviewer_category_id' => $categoryId,
                        'instrument_version_id' => $scenario->version->id,
                        'answers' => array_fill_keys($codes, $answer),
                    ]);
                }
            }
        }
        $this->assertDatabaseCount('assessment_responses', 3000);
        $this->travelTo($period->ends_at);
        app(PeriodLifecycle::class)->advance($period->id);

        $publication = app(ResultPublication::class);
        $started = hrtime(true);
        $publication->process($scenario->hr, $period->id);
        $finalizationSeconds = (hrtime(true) - $started) / 1e9;

        $this->assertSame(PeriodStatus::Finalized, $period->fresh()->status);
        $this->assertSame(500, $publication->publicationSummary($scenario->hr, $period->id)['counts']['valid']);
        $this->assertSame(0, AggregateResult::published()->count());
        foreach (AggregateResult::where('assessment_period_id', $period->id)->lazyById(100) as $result) {
            $this->assertSame(ResultStatus::Valid->value, $result->report['overall']['status']);
            $this->assertSame(50.0, (float) $result->report['overall']['score']);
            $this->assertCount(10, $result->report['overall']['dimensions']);
        }

        $checker = User::factory()->create(['role' => $scenario->hr->role, 'active' => true]);
        $publication->publish($checker, $period->id);
        $delivery = app(ReportDelivery::class);
        $export = $delivery->request($checker, 'aggregates', 'xlsx', ['period_id' => $period->id]);
        $started = hrtime(true);
        $delivery->generate($export->id);
        $exportSeconds = (hrtime(true) - $started) / 1e9;
        $this->assertTrue($export->fresh()->ready());
        Storage::disk('local')->assertExists($export->path());
        $bytes = Storage::disk('local')->size($export->path());

        // Match the existing 36-reviewer shared-IP feature regression for the
        // employee portal. These are sequential authenticated HTTP tests, not a load test.
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);
        foreach (AggregateResult::published()->with('participant')->orderBy('id')->limit(36)->get() as $result) {
            $employee = Employee::findOrFail($result->participant->employee_id);
            app(EmployeePortal::class)->reset($checker, $result->id, 'Synthetic-employee-2026');
            $account = EmployeePortalAccount::where('employee_id', $employee->id)->sole();
            $this->post(route('employee-portal.login'), [
                'username' => $employee->employee_number, 'password' => 'Synthetic-employee-2026',
            ])->assertRedirect(route('employee-portal.home'));
            $this->assertAuthenticatedAs($account, 'employee_portal');
            $this->post(route('employee-portal.logout'))->assertRedirect(route('employee-portal.home'));
            $this->assertGuest('employee_portal');
        }
        $this->assertDatabaseCount('employee_portal_accounts', 36);

        // Observations, not machine-dependent CI timing assertions or a production SLA.
        fwrite(STDOUT, sprintf(
            "\nREV-01 capacity: driver=%s participants=500 responses=3000 items=300000 finalization=%.3fs xlsx=%.3fs bytes=%d process_peak=%.1fMiB\n",
            config('database.default'), $finalizationSeconds, $exportSeconds, $bytes, memory_get_peak_usage(true) / 1048576,
        ));
    }

    public function test_failed_finalization_rolls_back_prior_snapshots_and_transition(): void
    {
        $scenario = new AssessmentScenario;
        $other = Employee::factory()->create([
            'position_id' => $scenario->employee->position_id,
            'organizational_unit_id' => $scenario->employee->organizational_unit_id,
        ]);
        $scenario->period->update(['scope_employee_ids' => [$scenario->employee->id, $other->id]]);
        $wrong = $scenario->version->instrumentTemplate->versions()->create([
            'version' => 2, 'definition' => AssessmentScenario::definition(),
        ]);
        $period = app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        $participants = $period->participants()->orderBy('id')->pluck('id');
        foreach ($participants as $index => $participantId) {
            for ($i = 0; $i < 3; $i++) {
                AssessmentResponse::create([
                    'assessment_period_id' => $period->id,
                    'period_employee_id' => $participantId,
                    'reviewer_category_id' => $scenario->category->id,
                    'instrument_version_id' => $index === 0 ? $scenario->version->id : $wrong->id,
                    'answers' => ['helps' => 3],
                ]);
            }
        }
        $this->travelTo($period->ends_at);
        app(PeriodLifecycle::class)->advance($period->id);
        $auditCount = AuditEntry::count();

        try {
            app(ResultPublication::class)->process($scenario->hr, $period->id);
            $this->fail('A response with the wrong frozen instrument must prevent finalization.');
        } catch (DomainException $exception) {
            $this->assertSame('Versi tanggapan berbeda dari versi instrumen beku.', $exception->getMessage());
        }

        $this->assertSame(PeriodStatus::Closed, $period->fresh()->status);
        $this->assertNull($period->fresh()->processed_by);
        $this->assertDatabaseCount('aggregate_results', 0);
        $this->assertDatabaseCount('assessment_responses', 6);
        $this->assertSame($auditCount, AuditEntry::count());
    }
}
