<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Enums\ResultStatus;
use App\Filament\Pages\ImportData;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Pages\MapReviewers;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Filament\Resources\Pages\ConfigureParticipants;
use App\Models\AggregateResult;
use App\Models\Employee;
use App\Models\OrganizationalUnit;
use App\Models\ReviewerAccount;
use App\Models\ReviewerCategory;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\AssignmentSpreadsheet;
use App\Services\Assessment\CompletionMonitoring;
use App\Services\Assessment\ParticipantPlans;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\PublishedAnalytics;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerSubmissions;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class ParticipantConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_templates_can_be_copied_in_bulk_and_bypassed_with_individual_scoring_and_instruments(): void
    {
        $scenario = new AssessmentScenario;
        $second = Employee::factory()->create([
            'position_id' => $scenario->employee->position_id,
            'organizational_unit_id' => $scenario->employee->organizational_unit_id,
        ]);
        $other = ReviewerCategory::factory()->create(['code' => 'SERVICE', 'name' => 'Penerima layanan']);
        $definition = AssessmentScenario::definition();
        $definition[0]['indicators'][0]['questions'][0]['reverse'] = true;
        $secondVersion = $scenario->version->instrumentTemplate->versions()->create(['version' => 2, 'definition' => $definition]);
        $template = $scenario->period->scoringPolicy;
        $template->update(['categories' => [$this->category($scenario->category->id, 100, $scenario->version->id)]]);
        $scenario->period->update(['scope_employee_ids' => [$scenario->employee->id, $second->id], 'scoring_policy_id' => null]);
        $scenario->period->instrumentRules()->delete();

        $plans = app(ParticipantPlans::class);
        $copied = $plans->template($scenario->hr, $template->id);
        $this->assertSame(2, $plans->save($scenario->hr, $scenario->period->id, [$scenario->employee->id, $second->id], $copied, $template->id));
        $this->assertSame(1, $plans->save($scenario->hr, $scenario->period->id, [$second->id], [
            'missing_policy' => 'strict',
            'categories' => [
                $this->category($scenario->category->id, 40, $scenario->version->id),
                $this->category($other->id, 60, $secondVersion->id),
            ],
        ]));
        $template->update(['categories' => [$this->category($other->id, 100, $secondVersion->id)]]);
        $this->assertNull($scenario->period->participantPlans()->where('employee_id', $second->id)->firstOrFail()->source_policy_id);
        $this->assertSame($template->id, $scenario->period->participantPlans()->where('employee_id', $scenario->employee->id)->firstOrFail()->source_policy_id);

        $period = app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        app(PeriodLifecycle::class)->advance($period->id);
        $period->refresh();
        $a = $period->participants()->where('employee_id', $scenario->employee->id)->firstOrFail();
        $b = $period->participants()->where('employee_id', $second->id)->firstOrFail();
        $this->assertSame(PeriodStatus::Open, $period->status);
        $this->assertEquals(100, $a->frozen_configuration['categories'][$scenario->category->id]['weight']);
        $this->assertArrayNotHasKey($other->id, $a->frozen_configuration['categories']);
        $this->assertEquals(60, $b->frozen_configuration['categories'][$other->id]['weight']);
        $this->assertSame($secondVersion->id, $b->frozen_configuration['categories'][$other->id]['instrument_version_id']);
        $this->assertNotNull($secondVersion->fresh()->checksum);
        $this->assertSame(3, app(CompletionMonitoring::class)->summary($scenario->hr, $period)['below_threshold']);

        $accounts = app(ReviewerCredentials::class)->issue($scenario->hr, $period->id, [
            'type' => 'external_unidentified', 'quantity' => 6,
        ], (string) Str::uuid());
        $mapping = app(AssignmentMapping::class);
        try {
            $mapping->confirm($scenario->hr, $period->id, [[
                'reviewer_account_id' => $accounts[0]['account']->id, 'period_employee_id' => $a->id, 'reviewer_category_id' => $other->id,
            ]]);
            $this->fail('Kategori peserta lain tidak boleh digunakan.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('assessment_assignments', 0);
        }
        $this->assertCount(1, app(AssignmentSpreadsheet::class)->preview($scenario->hr, $period->id, [[
            'row' => 2, 'nama_pengguna' => $accounts[3]['account']->username,
            'nomor_pegawai' => $second->employee_number, 'kode_kategori' => $other->code,
        ]]));

        foreach ($accounts as $index => $entry) {
            $reviewer = $entry['account'];
            $targets = $index < 3 ? [[$a, $scenario->category->id, 5], [$b, $scenario->category->id, 1]] : [[$b, $other->id, 1]];
            foreach ($targets as [$participant, $category, $answer]) {
                $mapping->confirm($scenario->hr, $period->id, [[
                    'reviewer_account_id' => $reviewer->id, 'period_employee_id' => $participant->id, 'reviewer_category_id' => $category,
                ]]);
                $assignment = $reviewer->assignments()->where('period_employee_id', $participant->id)->firstOrFail();
                $this->assertSame($category === $other->id ? $secondVersion->id : $scenario->version->id, $assignment->instrument_version_id);
                $this->assertNotEmpty($assignment->categoryLabel());
                $submissions = app(ReviewerSubmissions::class);
                $submissions->saveDraft($reviewer, $assignment->id, 0, ['helps' => $answer], review: true);
                $submissions->submit($reviewer, $assignment->id, 1);
            }
        }
        $this->assertSame(0, app(CompletionMonitoring::class)->summary($scenario->hr, $period)['below_threshold']);
        $this->travelTo($period->ends_at);
        app(PeriodLifecycle::class)->advance($period->id);
        app(ResultPublication::class)->process($scenario->hr, $period->id);
        app(ResultPublication::class)->publish($scenario->hr, $period->id);
        $results = AggregateResult::where('assessment_period_id', $period->id)->get()->keyBy('period_employee_id');
        $this->assertEquals(100, $results[$a->id]->report['overall']['score']);
        $this->assertEquals(60, $results[$b->id]->report['overall']['score']);
        $this->assertNotSame($results[$a->id]->comparability_key, $results[$b->id]->comparability_key);
        $this->assertSame(ResultStatus::Suppressed->value, app(PublishedAnalytics::class)->unitSummaries($scenario->hr, $period->fresh())->first()['status']);

        $this->expectException(AuthorizationException::class);
        $plans->reset($scenario->hr, $period->id, [$second->id]);
    }

    public function test_no_template_requires_every_participant_to_have_a_valid_configuration(): void
    {
        $scenario = new AssessmentScenario;
        $scenario->period->update(['scoring_policy_id' => null]);
        $plans = app(ParticipantPlans::class);
        foreach ([
            fn () => app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id),
            fn () => $plans->save($scenario->hr, $scenario->period->id, [$scenario->employee->id], [
                'missing_policy' => 'strict', 'categories' => [$this->category($scenario->category->id, 90, $scenario->version->id)],
            ]),
            fn () => $plans->save($scenario->hr, $scenario->period->id, [$scenario->employee->id], [
                'missing_policy' => 'strict', 'categories' => [['reviewer_category_id' => $scenario->category->id, 'weight' => 100, 'minimum' => 1]],
            ]),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Invalid configuration accepted.');
            } catch (ValidationException $error) {
                $this->assertNotEmpty($error->errors());
            }
        }

        $this->actingAs($scenario->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $url = AssessmentPeriodResource::getUrl('participants', ['period' => $scenario->period->id], panel: 'admin');
        $this->get($url)->assertOk()->assertSee('Belum diatur');
        Livewire::test(ConfigureParticipants::class, ['period' => $scenario->period->id])
            ->callAction(TestAction::make('configure')->table($scenario->employee), data: [
                'template_id' => null, 'missing_policy' => 'strict',
                'categories' => [$this->category($scenario->category->id, 100, $scenario->version->id)],
            ])->assertHasNoActionErrors();
        $this->assertDatabaseCount('participant_plans', 1);
        $this->assertSame(PeriodStatus::Scheduled, app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id)->status);
        $this->get($url)->assertOk()->assertSee('Lihat konfigurasi beku');
        $analyst = User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]);
        $this->actingAs($analyst)->get($url)->assertForbidden();
    }

    public function test_subunit_selection_is_optional_and_inactive_units_and_positions_are_not_new_participants(): void
    {
        $scenario = new AssessmentScenario;
        $root = $scenario->employee->organizationalUnit;
        $child = OrganizationalUnit::factory()->create(['parent_id' => $root->id]);
        $second = Employee::factory()->create(['organizational_unit_id' => $child->id, 'position_id' => $scenario->employee->position_id]);
        $period = $scenario->period;
        $period->update(['scope_employee_ids' => [], 'scope_unit_ids' => [$root->id]]);
        $plans = app(ParticipantPlans::class);
        $this->assertSame([$scenario->employee->id], $plans->eligible($period)->pluck('id')->all());
        $period->update(['include_subunits' => true]);
        $this->assertEqualsCanonicalizing([$scenario->employee->id, $second->id], $plans->eligible($period)->pluck('id')->all());
        $child->update(['active' => false]);
        $this->assertSame([$scenario->employee->id], $plans->eligible($period)->pluck('id')->all());
        $this->assertSame($child->id, $second->fresh()->organizational_unit_id);
    }

    public function test_direct_issuance_accepts_participant_categories_without_default_template_and_rejects_incompatible_targets(): void
    {
        $scenario = new AssessmentScenario;
        $second = Employee::factory()->create([
            'position_id' => $scenario->employee->position_id,
            'organizational_unit_id' => $scenario->employee->organizational_unit_id,
        ]);
        $other = ReviewerCategory::factory()->create(['code' => 'EXTERNAL', 'name' => 'Layanan Khusus QA']);
        $period = $scenario->period;
        $period->update(['scoring_policy_id' => null, 'scope_employee_ids' => [$scenario->employee->id, $second->id]]);
        $plans = app(ParticipantPlans::class);
        $plans->save($scenario->hr, $period->id, [$scenario->employee->id], [
            'missing_policy' => 'strict',
            'categories' => [$this->category($scenario->category->id, 100, $scenario->version->id)],
        ]);
        $plans->save($scenario->hr, $period->id, [$second->id], [
            'missing_policy' => 'strict',
            'categories' => [$this->category($other->id, 100, $scenario->version->id)],
        ]);
        app(PeriodLifecycle::class)->schedule($scenario->hr, $period->id);
        app(PeriodLifecycle::class)->advance($period->id);
        $period->refresh();
        $a = $period->participants()->where('employee_id', $scenario->employee->id)->firstOrFail();
        $b = $period->participants()->where('employee_id', $second->id)->firstOrFail();
        $this->assertSame([], $period->frozen_scoring_policy['categories']);

        $this->actingAs($scenario->hr, 'web');
        $url = IssueReviewerAccounts::getUrl(['period' => $period->id], panel: 'admin');
        $this->get($url)->assertOk()->assertSee('Kategori Penilai');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $component = Livewire::withQueryParams(['period' => $period->id])->test(IssueReviewerAccounts::class);
        $category = $component->instance()->getSchema('form')->getComponentByStatePath('category_id');
        $this->assertSame('Layanan Khusus QA', $category->getOptions()[$other->id]);
        $component->set('data.category_id', $other->id);
        $targets = $component->instance()->getSchema('form')->getComponentByStatePath('participant_ids');
        $this->assertSame([$b->id], array_keys($targets->getSearchResults('')));
        $payload = [
            'period_id' => $period->id, 'type' => 'external_unidentified', 'quantity' => 1,
            'category_id' => $other->id, 'request_id' => (string) Str::uuid(),
        ];
        $this->from($url)->post(route('admin.letters.issue'), $payload + ['participant_ids' => [$a->id]])
            ->assertRedirect($url)->assertSessionHasErrors('rows');
        $this->assertDatabaseCount('reviewer_accounts', 0);
        $this->assertDatabaseCount('assessment_assignments', 0);

        $payload['request_id'] = (string) Str::uuid();
        $this->post(route('admin.letters.issue'), $payload + ['participant_ids' => [$b->id]])
            ->assertOk()->assertDownload('surat-penugasan-rahasia.pdf');
        $this->assertDatabaseHas('assessment_assignments', ['period_employee_id' => $b->id, 'reviewer_category_id' => $other->id]);
        $reviewer = ReviewerAccount::firstOrFail();
        $this->get(MapReviewers::getUrl(['period' => $period->id, 'reviewer' => $reviewer->id], panel: 'admin'))->assertOk();
        $this->get(ImportData::getUrl(['kind' => 'assignments', 'period' => $period->id], panel: 'admin'))->assertOk();
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->actingAs($admin)->get($url)->assertOk();
        $this->get(MapReviewers::getUrl(panel: 'admin'))->assertOk();
    }

    private function category(int $id, int $weight, int $version): array
    {
        return ['reviewer_category_id' => $id, 'weight' => $weight, 'minimum' => 3, 'instrument_version_id' => $version];
    }
}
