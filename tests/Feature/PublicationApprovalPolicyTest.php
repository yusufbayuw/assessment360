<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Enums\PublicationApprovalPolicy;
use App\Filament\Pages\ProcessResults;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Models\AggregateResult;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\CustomAdminRole;
use App\Models\User;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ResultPublication;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class PublicationApprovalPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_and_policy_configuration_authority(): void
    {
        $this->assertSame(PublicationApprovalPolicy::MakerChecker, (new AssessmentPeriod)->publication_policy);
        $scenario = new AssessmentScenario(PublicationApprovalPolicy::MakerChecker);
        $period = $scenario->period;
        $data = ['publication_policy' => 'direct', 'rules' => $period->instrumentRules()->get()->toArray()];
        $this->actingAs($scenario->hr, 'web');
        try {
            AssessmentPeriodResource::persist($data, $period);
            $this->fail('Unauthorized policy downgrade.');
        } catch (ValidationException) {
            $this->assertSame(PublicationApprovalPolicy::MakerChecker, $period->fresh()->publication_policy);
        }
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->actingAs($admin, 'web');
        AssessmentPeriodResource::persist($data, $period);
        $this->assertSame(PublicationApprovalPolicy::Direct, $period->fresh()->publication_policy);
        $this->assertDatabaseHas('audit_entries', ['event' => 'publication.policy_changed', 'actor_id' => $admin->id]);
        app(PeriodLifecycle::class)->schedule($scenario->hr, $period->id);
        $this->expectException(ValidationException::class);
        $period->fresh()->update(['publication_policy' => PublicationApprovalPolicy::MakerChecker]);
    }

    public function test_maker_checker_protects_immutable_results_and_supports_clarification(): void
    {
        $scenario = new AssessmentScenario(PublicationApprovalPolicy::MakerChecker);
        $period = $this->finalize($scenario);
        $publication = app(ResultPublication::class);
        $maker = $scenario->hr;
        $checker = User::factory()->create(['custom_admin_role_id' => CustomAdminRole::factory()->create(['permissions' => ['publication'], 'active' => true])->id, 'active' => true]);
        $secondMaker = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->assertEquals($maker->id, $period->processed_by);
        $this->assertNotNull($period->processed_at);
        $snapshot = AggregateResult::where('assessment_period_id', $period->id)->firstOrFail();
        $this->assertFalse(Gate::forUser($maker)->allows('publish', [AggregateResult::class, $period]));
        $this->assertTrue(Gate::forUser($maker)->allows('reviewPublication', [AggregateResult::class, $period]));
        $this->assertFalse(Gate::forUser($checker)->allows('process', [AggregateResult::class, $period]));
        $this->assertSame(1, $publication->publicationSummary($checker, $period->id)['snapshots']);
        $this->assertFalse(AggregateResult::published()->exists());
        $this->actingAs($maker, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $component = Livewire::test(ProcessResults::class)->mountAction(TestAction::make('publish')->table($period));
        $this->assertTrue($component->instance()->getMountedAction()->getModalSubmitAction()->isDisabled());
        $this->assertStringContainsString('Menunggu pemeriksa lain', $component->instance()->getSchema($component->instance()->getMountedActionSchemaName())->toHtml());
        try {
            $publication->publish($maker, $period->id);
            $this->fail('Self-approval accepted.');
        } catch (AuthorizationException) {
            $this->assertSame(PeriodStatus::Finalized, $period->fresh()->status);
        }
        try {
            $publication->returnForClarification($checker, $period->id, '  ');
            $this->fail('Blank reason accepted.');
        } catch (ValidationException) {
            $this->assertNull($period->fresh()->approval_return_reason);
        }
        $publication->returnForClarification($checker, $period->id, 'Verifikasi kelengkapan.');
        try {
            $publication->publish($checker, $period->id);
            $this->fail('Publication during clarification accepted.');
        } catch (ValidationException) {
            $this->assertSame(PeriodStatus::Finalized, $period->fresh()->status);
        }
        $publication->resubmit($secondMaker, $period->id, 'Kelengkapan diverifikasi.');
        $this->assertFalse(Gate::forUser($secondMaker)->allows('publish', [AggregateResult::class, $period->fresh()]));
        $this->assertFalse(Gate::forUser($maker)->allows('publish', [AggregateResult::class, $period->fresh()]));
        $this->actingAs($checker, 'web');
        Livewire::test(ProcessResults::class)->callAction(TestAction::make('publish')->table($period->fresh()))->assertHasNoActionErrors();
        $this->assertSame(PeriodStatus::Published, $period->fresh()->status);
        $this->assertEquals($checker->id, $period->fresh()->published_by);
        $this->assertSame($snapshot->checksum, $snapshot->fresh()->checksum);
        $this->assertSame($snapshot->report, $snapshot->fresh()->report);
        $this->assertSame(['publication.returned', 'publication.resubmitted', 'publication.approved'], AuditEntry::where('event', 'like', 'publication.%')->where('subject_id', $period->id)->orderBy('id')->pluck('event')->all());
    }

    public function test_strict_period_without_recorded_maker_fails_closed(): void
    {
        $scenario = new AssessmentScenario(PublicationApprovalPolicy::MakerChecker);
        $period = $this->finalize($scenario);
        $period->forceFill(['processed_by' => null])->save();
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->expectException(AuthorizationException::class);
        app(ResultPublication::class)->publish($admin, $period->id);
    }

    private function finalize(AssessmentScenario $scenario): AssessmentPeriod
    {
        app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        app(PeriodLifecycle::class)->advance($scenario->period->id);
        $this->travelTo($scenario->period->ends_at);
        app(PeriodLifecycle::class)->advance($scenario->period->id);
        app(ResultPublication::class)->process($scenario->hr, $scenario->period->id);

        return $scenario->period->fresh();
    }
}
