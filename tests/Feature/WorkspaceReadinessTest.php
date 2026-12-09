<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Pages\AssessmentReadiness;
use App\Filament\Pages\BulkIssueReviewers;
use App\Filament\Pages\CompletionProgress;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Pages\ManageAssignments;
use App\Filament\Pages\MapReviewers;
use App\Filament\Pages\WorkspaceDashboard;
use App\Filament\Resources\Pages\ListReviewerAccounts;
use App\Filament\Resources\ReviewerAccountResource;
use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\Employee;
use App\Models\ReviewerAccount;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\AssignmentReadiness;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerLetterSecrets;
use App\Services\Assessment\ReviewerSubmissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class WorkspaceReadinessTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return ['SDM' => [AdminRole::HumanResources], 'Super Admin' => [AdminRole::SuperAdministrator]];
    }

    #[DataProvider('roles')]
    public function test_bulk_internal_preview_and_atomic_issuance(AdminRole $role): void
    {
        $s = new AssessmentScenario;
        $s->hr->update(['role' => $role]);
        $people = Employee::factory()->count(3)->create(['organizational_unit_id' => $s->employee->organizational_unit_id, 'position_id' => $s->employee->position_id]);
        $people[2]->update(['active' => false]);
        $s->period->update(['scope_employee_ids' => [$s->employee->id, $people[0]->id, $people[1]->id]]);
        $this->open($s);
        $old = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, ['type' => 'internal', 'quantity' => 1, 'employee_id' => $s->employee->id], (string) Str::uuid())[0];
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->get(BulkIssueReviewers::getUrl(['period' => $s->period->id], panel: 'admin'))->assertOk()->assertSee('Pilih penerima akun');
        $component = Livewire::test(BulkIssueReviewers::class)->fillForm(['period_id' => $s->period->id, 'mode' => 'unit', 'unit_id' => $s->employee->organizational_unit_id])
            ->call('previewRecipients')->assertHasNoErrors()->assertSet('existingCount', 1);
        $ids = array_column($component->get('preview'), 'id');
        $this->assertEqualsCanonicalizing([$people[0]->id, $people[1]->id], $ids);
        $component->call('confirmIssuance')->assertHasErrors(['confirmation.confirmed'])->assertNotDispatched('assessment-credential-post');
        $component->fillForm(['format' => 'xlsx', 'confirmed' => true], 'confirmationForm')
            ->call('confirmIssuance')->assertHasNoErrors()
            ->assertDispatched('assessment-credential-post', fn ($name, $params) => $params['target'] === 'credential-bulk-post'
                && $params['parameters']['employee_ids'] === $ids && ! array_key_exists('password', $params['parameters']));
        $this->assertDatabaseCount('reviewer_accounts', 1);
        $data = ['period_id' => $s->period->id, 'employee_ids' => $ids, 'request_id' => $component->get('requestId'), 'format' => 'xlsx', 'confirmed' => 1];
        $this->postJson(route('admin.letters.issue-internal-many'), array_replace($data, ['confirmed' => 0]))->assertUnprocessable();
        $this->postJson(route('admin.letters.issue-internal-many'), array_replace($data, ['employee_ids' => [$people[0]->id, $people[2]->id]]))->assertUnprocessable();
        $this->assertDatabaseCount('reviewer_accounts', 1);
        $response = $this->post(route('admin.letters.issue-internal-many'), $data)->assertOk()->assertDownload('kredensial-internal-massal.xlsx');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertDatabaseCount('reviewer_accounts', 3);
        foreach ($ids as $id) {
            $account = ReviewerAccount::whereHas('recipient', fn ($recipient) => $recipient->where('employee_id', $id))->firstOrFail();
            $this->assertTrue(app(ReviewerLetterSecrets::class)->available($s->hr, $account));
        }
        $this->postJson(route('admin.letters.issue-internal-many'), $data)->assertUnprocessable();
        $this->assertDatabaseCount('reviewer_accounts', 3);
        $this->assertTrue(Hash::check($old['password'], $old['account']->fresh()->password));
        $component->call('previewRecipients')->assertHasNoErrors()->assertSet('existingCount', 3)->assertSet('preview', []);
        $this->assertDatabaseCount('assessment_assignments', 0);
        $this->assertDatabaseHas('audit_entries', ['event' => 'reviewer.issued', 'actor_id' => $s->hr->id]);
    }

    public function test_readiness_distinguishes_shortfall_pending_and_submitted_without_identity_or_score_disclosure(): void
    {
        $s = new AssessmentScenario;
        $this->open($s);
        $service = app(AssignmentReadiness::class);
        $period = $s->period->fresh();
        $participant = $period->participants()->firstOrFail();
        $key = $participant->id.':'.$s->category->id;
        $this->assertSame(3, $service->rows($s->hr, $period)->get($key)['gap']);
        $entries = app(ReviewerCredentials::class)->issue($s->hr, $period->id, ['type' => 'external_unidentified', 'quantity' => 3], (string) Str::uuid());
        $accounts = array_column($entries, 'account');
        $rows = array_map(fn (ReviewerAccount $account): array => [
            'reviewer_account_id' => $account->id, 'period_employee_id' => $participant->id, 'reviewer_category_id' => $s->category->id,
        ], $accounts);
        app(AssignmentMapping::class)->confirm($s->hr, $period->id, $rows);
        $this->assertSame('waiting', $service->rows($s->hr, $period)->get($key)['status']);
        app(ReviewerCredentials::class)->revoke($s->hr, $accounts[2]);
        $row = $service->rows($s->hr, $period)->get($key);
        $this->assertSame(1, $row['gap']);
        $this->assertSame(1, $row['unavailable']);
        $this->assertSame('shortfall', $row['status']);
        $monitor = User::factory()->create(['role' => AdminRole::Monitor, 'active' => true]);
        $analyst = User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]);
        $this->actingAs($monitor, 'web')->get(AssessmentReadiness::getUrl(['period' => $period->id], panel: 'admin'))->assertOk()
            ->assertSee('Kurang penugasan aktif')->assertDontSee($accounts[0]->username)->assertDontSee($entries[0]['password']);
        $this->get('/admin')->assertOk()->assertSee('Pusat Monitoring')->assertDontSee('Terbitkan akun internal massal');
        $this->get(CompletionProgress::getUrl(['period' => $period->id], panel: 'admin'))->assertOk()->assertDontSee('Daftar Penilai Belum Selesai');
        $this->get(ReviewerAccountResource::getUrl(panel: 'admin'))->assertForbidden();
        $this->actingAs($analyst, 'web')->get(AssessmentReadiness::getUrl(panel: 'admin'))->assertForbidden();
        $this->get('/admin')->assertOk()->assertSee('Ruang Kerja Analis')->assertDontSee('Periksa kekurangan penilai');
        $this->actingAs($monitor, 'web')->postJson(route('admin.letters.issue-internal-many'), [])->assertForbidden();
        $this->actingAs($s->hr, 'web')->get('/admin?period='.$period->id)->assertOk()->assertSee('Ruang Kerja SDM')->assertSee('Periksa kekurangan penilai');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->get(CompletionProgress::getUrl(['period' => $period->id], panel: 'admin'))->assertOk()->assertSee('Daftar Penilai Belum Selesai');
        Livewire::withQueryParams([])->test(ListReviewerAccounts::class)->filterTable('completion', 'incomplete')
            ->assertCanSeeTableRecords($accounts);
        $component = Livewire::withQueryParams(['period' => $period->id, 'participant' => $participant->id, 'category' => $s->category->id])->test(MapReviewers::class);
        $component->assertSet('data.mode', 'employee')->assertSet('data.participant_id', $participant->id)->assertSet('data.category_id', $s->category->id);
        app(ReviewerCredentials::class)->changeAccess($s->hr, [$accounts[2]->id], 'restore', null, 'mistake');
        foreach ($accounts as $account) {
            $account = $account->fresh();
            $assignment = $account->assignments()->firstOrFail();
            app(ReviewerSubmissions::class)->saveDraft($account, $assignment->id, 0, ['helps' => 5, 'comment' => 'Synthetic secret answer'], review: true);
            app(ReviewerSubmissions::class)->submit($account, $assignment->id, 1);
        }
        $row = $service->rows($s->hr, $period)->get($key);
        $this->assertSame('complete', $row['status']);
        $this->assertSame(3, $row['submitted']);
        $this->assertSame(0, $row['gap']);
        $this->assertStringNotContainsString('Synthetic secret answer', json_encode($row));
        Livewire::withQueryParams([])->test(ListReviewerAccounts::class)->filterTable('completion', 'incomplete')
            ->assertCanNotSeeTableRecords($accounts);
        ApplicationSetting::updateOrCreate(['id' => 1], ['enabled_modules' => ['master']]);
        $this->get(AssessmentReadiness::getUrl(panel: 'admin'))->assertForbidden();
        $this->get(BulkIssueReviewers::getUrl(panel: 'admin'))->assertForbidden();
    }

    public function test_reviewer_filters_effective_deadline_and_next_assignment(): void
    {
        $s = new AssessmentScenario;
        $s->employee->update(['full_name' => 'Alpha Reviewer Target']);
        $second = Employee::factory()->create(['full_name' => 'Beta Reviewer Target', 'position_id' => $s->employee->position_id, 'organizational_unit_id' => $s->employee->organizational_unit_id]);
        $s->period->update(['scope_employee_ids' => [$s->employee->id, $second->id]]);
        $this->open($s);
        $entry = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, ['type' => 'external_unidentified', 'quantity' => 1, 'expires_at' => now()->addMinutes(20)->utc()->toDateTimeString()], (string) Str::uuid())[0];
        $account = $entry['account'];
        app(AssignmentMapping::class)->confirm($s->hr, $s->period->id, $s->period->participants()->get()->map(fn ($p) => [
            'reviewer_account_id' => $account->id, 'period_employee_id' => $p->id, 'reviewer_category_id' => $s->category->id,
        ])->all());
        $first = $account->assignments()->orderBy('id')->firstOrFail();
        $next = $account->assignments()->whereKeyNot($first->id)->firstOrFail();
        $this->post(route('reviewer.login'), ['username' => $account->username, 'password' => $entry['password']])->assertRedirect(route('reviewer.home'));
        $this->get(route('reviewer.home'))->assertOk()->assertSee($account->effectiveDeadline()->timezone('Asia/Jakarta')->toIso8601String())->assertSee('Mulai Penugasan Berikutnya');
        $this->get(route('reviewer.home', ['q' => 'not-a-target']))->assertOk()->assertSee('Tidak ada penugasan yang sesuai dengan filter')->assertSee('0/2</strong>', false);
        $this->get(route('reviewer.assignment', $first))->assertOk()->assertSee($account->effectiveDeadline()->timezone('Asia/Jakarta')->toIso8601String());
        app(ReviewerSubmissions::class)->saveDraft($account, $first->id, 0, ['helps' => 4], review: true);
        app(ReviewerSubmissions::class)->submit($account, $first->id, 1);
        $this->get(route('reviewer.assignment', $first))->assertOk()->assertSee('Lanjut ke Penugasan Berikutnya')->assertSee(route('reviewer.assignment', $next));
        $this->get(route('reviewer.home', ['status' => 'completed']))->assertOk()->assertSee('1 dari 2 penugasan')->assertSee('1/2</strong>', false);
        $this->assertSame(2, AssessmentAssignment::count());
    }

    public function test_active_period_defaults_and_period_switch_clear_stale_mapping_choices(): void
    {
        $s = new AssessmentScenario;
        $this->open($s);
        $future = AssessmentPeriod::create([
            'name' => 'Periode berikutnya', 'year' => now()->year,
            'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(3),
            'scope_employee_ids' => [$s->employee->id], 'scoring_policy_id' => $s->period->scoring_policy_id,
        ]);
        $future->instrumentRules()->createMany($s->period->instrumentRules()->get()->map(fn ($rule) => $rule->only(['position_id', 'reviewer_category_id', 'instrument_version_id']))->all());
        app(PeriodLifecycle::class)->schedule($s->hr, $future->id);
        $account = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, ['type' => 'external_unidentified', 'quantity' => 1], (string) Str::uuid())[0]['account'];
        $participant = $s->period->participants()->firstOrFail();

        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        foreach ([AssessmentReadiness::class, BulkIssueReviewers::class, CompletionProgress::class, ManageAssignments::class] as $page) {
            Livewire::withQueryParams([])->test($page)->assertSet('data.period_id', $s->period->id);
            Livewire::withQueryParams(['period' => $future->id])->test($page)->assertSet('data.period_id', $future->id);
        }
        Livewire::withQueryParams([])->test(IssueReviewerAccounts::class)->assertSet('data.period_id', $s->period->id);
        Livewire::withQueryParams(['period' => 999999])->test(IssueReviewerAccounts::class)->assertSet('data.period_id', null)
            ->assertSee('Pilih Periode yang Berlaku');
        Livewire::withQueryParams(['period' => $future->id])->test(WorkspaceDashboard::class)
            ->assertSet('filters.period_id', $future->id)->assertSee('Ruang Kerja SDM')
            ->set('filters.period_id', $s->period->id)->assertSee('Periksa kekurangan penilai');
        $mapping = Livewire::withQueryParams([])->test(MapReviewers::class)->assertSet('data.period_id', $s->period->id)
            ->fillForm(['category_id' => $s->category->id, 'reviewer_id' => $account->id, 'participant_ids' => [$participant->id]])
            ->call('previewMapping')->assertHasNoErrors()->assertSet('previewPeriod', $s->period->id);
        $mapping->set('data.period_id', $future->id)
            ->assertSet('data.category_id', null)->assertSet('data.reviewer_id', null)
            ->assertSet('data.participant_ids', [])->assertSet('preview', [])->assertSet('previewPeriod', null);
        $this->assertDatabaseCount('assessment_assignments', 0);
        Livewire::withQueryParams(['period' => 999999])->test(MapReviewers::class)->assertSet('data.period_id', null);
        $monitor = User::factory()->create(['role' => AdminRole::Monitor, 'active' => true]);
        $this->actingAs($monitor, 'web');
        Livewire::withQueryParams([])->test(CompletionProgress::class)->assertSet('data.period_id', $s->period->id)
            ->filterTable('unit', $participant->organizational_unit_id)
            ->set('data.period_id', $future->id)->assertSet('tableFilters.unit.value', null);
    }

    private function open(AssessmentScenario $s): void
    {
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        app(PeriodLifecycle::class)->advance($s->period->id);
        $s->period->refresh();
    }
}
