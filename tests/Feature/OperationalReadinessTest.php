<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Pages\ManageAssignments;
use App\Filament\Resources\Pages\ListReviewerAccounts;
use App\Filament\Resources\Pages\ManageAssessmentPeriods;
use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\ReviewerAccount;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerLetterSecrets;
use App\Services\Assessment\ReviewerSubmissions;
use App\Services\Assessment\Workbook;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class OperationalReadinessTest extends TestCase
{
    use RefreshDatabase;

    public static function operators(): array
    {
        return ['SDM' => [AdminRole::HumanResources], 'Super Admin' => [AdminRole::SuperAdministrator]];
    }

    #[DataProvider('operators')]
    public function test_credential_view_and_excel_reprint_are_confirmed_audited_and_nonrotating(AdminRole $role): void
    {
        $s = $this->scenario($role);
        $entries = $this->issue($s, 2);
        $account = $entries[0]['account'];
        $legacy = ReviewerAccount::create(['assessment_period_id' => $s->period->id, 'username' => 'RV-LEGACYAA', 'password' => Str::random(32)]);
        $this->actingAs($s->hr, 'web');
        $url = IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => [$account->id]], panel: 'admin');
        $this->get(route('admin.letters.print', $account))->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Lihat / Salin Kredensial')->assertDontSee($entries[0]['password']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListReviewerAccounts::class)->filterTable('credential_status', 'missing')
            ->assertCanSeeTableRecords([$legacy])->assertCanNotSeeTableRecords([$account]);
        Livewire::test(ListReviewerAccounts::class)->filterTable('credential_status', 'ready')
            ->assertCanSeeTableRecords([$account])->assertCanNotSeeTableRecords([$legacy]);
        $base = ['operation' => 'print', 'account_ids' => [$account->id], 'format' => 'view', 'request_id' => (string) Str::uuid()];
        $this->postJson(route('admin.letters.batch'), $base)->assertUnprocessable();
        $page = $this->post(route('admin.letters.batch'), $base + ['confirmed' => 1])->assertOk();
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->assertSame('DENY', $page->headers->get('X-Frame-Options'));
        $this->assertStringContainsString('nonce-', $page->headers->get('Content-Security-Policy'));
        $this->assertTrue(str_contains($page->getContent(), e($entries[0]['password'])));
        $this->assertStringContainsString('type="password"', $page->getContent());
        $this->assertDatabaseHas('audit_entries', ['event' => 'letter.credentials_viewed', 'actor_id' => $s->hr->id, 'subject_id' => $account->id]);
        $this->postJson(route('admin.letters.batch'), array_replace($base, ['account_ids' => [$account->id, $legacy->id], 'confirmed' => 1]))->assertUnprocessable();
        $this->postJson(route('admin.letters.batch'), array_replace($base, ['operation' => 'reset', 'confirmed' => 1]))->assertUnprocessable();
        $legacyView = $this->post(route('admin.letters.batch'), array_replace($base, ['account_ids' => [$legacy->id], 'confirmed' => 1]))->assertOk();
        $legacyView->assertSee('Kata sandi lama tidak tersedia')->assertSee('Reset dan Unduh');
        $xlsx = $this->post(route('admin.letters.batch'), array_replace($base, [
            'format' => 'xlsx', 'account_ids' => [$account->id, $legacy->id], 'confirmed' => 1,
        ]))->assertOk()->assertDownload('kredensial-penilai-cetak-ulang.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'assessment360-credential-qa-');
        try {
            file_put_contents($path, $xlsx->streamedContent());
            $rows = collect(app(Workbook::class)->read($path, ['Nama Pengguna', 'Kata Sandi Aktif', 'Penerima', 'Periode', 'Batas Akses', 'URL Portal', 'Status Kredensial']))->keyBy('nama pengguna');
            $this->assertTrue($rows[$account->username]['kata sandi aktif'] === $entries[0]['password']);
            $this->assertSame('Tersedia', $rows[$account->username]['status kredensial']);
            $this->assertSame('', $rows[$legacy->username]['kata sandi aktif']);
            $this->assertStringContainsString('Kata sandi lama tidak tersedia', $rows[$legacy->username]['status kredensial']);
        } finally {
            unlink($path);
        }
        $this->assertSame(1, $account->fresh()->credential_version);
        $this->assertTrue(Hash::check($entries[0]['password'], $account->fresh()->password));
        $this->assertFalse(str_contains(json_encode(DB::table('audit_entries')->get()), $entries[0]['password']));
        foreach ([AdminRole::Analyst, AdminRole::Monitor] as $restricted) {
            $this->actingAs(User::factory()->create(['role' => $restricted, 'active' => true]), 'web')
                ->postJson(route('admin.letters.batch'), $base + ['confirmed' => 1])->assertForbidden();
        }
    }

    #[DataProvider('operators')]
    public function test_extend_and_restore_preserve_assignments_and_rotate_only_revoked_credentials(AdminRole $role): void
    {
        $s = $this->scenario($role);
        $entries = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, [
            'type' => 'external_unidentified', 'quantity' => 2, 'expires_at' => now()->addMinutes(10)->utc()->toDateTimeString(),
        ], (string) Str::uuid());
        [$a, $b] = array_column($entries, 'account');
        $assignment = $this->map($s, $a);
        $service = app(ReviewerCredentials::class);
        $this->travel(11)->minutes();
        $this->assertFalse($a->fresh()->usable());
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListReviewerAccounts::class)->selectTableRecords([$a->id, $b->id])
            ->callAction(TestAction::make('extendAccessSelected')->table()->bulk(), data: ['reason' => 'operational', 'deadline' => null])
            ->assertHasNoActionErrors();
        $this->assertTrue($a->fresh()->usable());
        $this->assertSame(1, $a->fresh()->credential_version);
        $this->assertTrue(Hash::check($entries[0]['password'], $a->fresh()->password));
        $this->assertTrue(app(ReviewerLetterSecrets::class)->available($s->hr, $a->fresh()));
        $service->revoke($s->hr, $a);
        try {
            $service->changeAccess($s->hr, [$a->id, $b->id], 'restore', null, 'mistake');
            $this->fail('Mixed restore must be atomic');
        } catch (ValidationException) {
            $this->assertNotNull($a->fresh()->revoked_at);
            $this->assertSame(1, $b->fresh()->credential_version);
        }
        Livewire::test(ListReviewerAccounts::class)
            ->callAction(TestAction::make('restoreAccess')->table($a->fresh()), data: ['reason' => 'mistake', 'deadline' => null])
            ->assertHasNoActionErrors()->assertRedirect(IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => [$a->id]]));
        $fresh = $a->fresh();
        $this->assertNull($fresh->revoked_at);
        $this->assertSame(3, $fresh->credential_version);
        $this->assertFalse(Hash::check($entries[0]['password'], $fresh->password));
        $this->assertTrue(app(ReviewerLetterSecrets::class)->available($s->hr, $fresh));
        $this->assertSame($assignment->id, $fresh->assignments()->firstOrFail()->id);
        $this->assertDatabaseHas('audit_entries', ['event' => 'reviewer.access_restored', 'subject_id' => $a->id, 'actor_id' => $s->hr->id]);
        $service->revoke($s->hr, $fresh);
        $service->revoke($s->hr, $b);
        Livewire::test(ListReviewerAccounts::class)->selectTableRecords([$a->id, $b->id])
            ->callAction(TestAction::make('restoreAccessSelected')->table()->bulk(), data: ['reason' => 'mistake', 'deadline' => null])
            ->assertHasNoActionErrors();
        $this->assertNull($a->fresh()->revoked_at);
        $this->assertNull($b->fresh()->revoked_at);
        $this->assertSame(5, $a->fresh()->credential_version);
        $this->assertSame(3, $b->fresh()->credential_version);
        $this->assertTrue(app(ReviewerLetterSecrets::class)->available($s->hr, $b->fresh()));
        $this->expectException(ValidationException::class);
        $service->changeAccess($s->hr, [$a->id], 'extend', $s->period->ends_at->addMinute(), 'operational');
    }

    #[DataProvider('operators')]
    public function test_mapping_correction_is_atomic_revision_checked_and_does_not_expose_submitted_answers(AdminRole $role): void
    {
        $s = $this->scenario($role);
        [$a, $b, $c] = array_column($this->issue($s, 3), 'account');
        $old = $this->map($s, $a);
        $other = $this->map($s, $c);
        $service = app(AssignmentMapping::class);
        $submissions = app(ReviewerSubmissions::class);
        $submissions->saveDraft($a, $old->id, 0, ['helps' => 4, 'comment' => 'Synthetic private draft']);
        $old->refresh();
        $replace = [...$old->only(['period_employee_id', 'reviewer_category_id']), 'reviewer_account_id' => $b->id];
        foreach ([
            fn () => $service->correct($s->hr, $old->id, 0, 'mistake', $replace),
            fn () => $service->correct($s->hr, $old->id, $old->revision, 'mistake', [...$replace, 'reviewer_account_id' => $c->id]),
        ] as $invalid) {
            try {
                $invalid();
                $this->fail('Stale or duplicate correction accepted.');
            } catch (ValidationException) {
                $this->assertNotNull($old->fresh());
                $this->assertTrue($old->draft()->exists());
            }
        }
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->get(ManageAssignments::getUrl(['period' => $s->period->id], panel: 'admin'))->assertOk()->assertDontSee('Synthetic private draft');
        Livewire::test(ManageAssignments::class)->set('data.period_id', $s->period->id)
            ->callAction(TestAction::make('replace')->table($old), data: [...$replace, 'revision' => $old->revision, 'reason' => 'replacement', 'confirmed' => true])
            ->assertHasNoActionErrors();
        $new = $b->assignments()->firstOrFail();
        $this->assertNotEquals($old->id, $new->id);
        $this->assertNull($old->fresh());
        $this->assertDatabaseMissing('assessment_drafts', ['assessment_assignment_id' => $old->id]);
        $this->assertSame(AssignmentStatus::Pending, $new->status);
        $this->assertSame(0, $new->revision);
        $this->assertDatabaseHas('audit_entries', ['event' => 'assignment.replaced', 'subject_id' => $old->id, 'actor_id' => $s->hr->id]);
        $this->assertStringNotContainsString('Synthetic private draft', json_encode(DB::table('audit_entries')->get()));
        $submissions->saveDraft($c, $other->id, 0, ['helps' => 5], review: true);
        $submissions->submit($c, $other->id, 1);
        $this->assertDatabaseCount('assessment_responses', 1);
        try {
            $service->correct($s->hr, $other->id, $other->fresh()->revision, 'mistake');
            $this->fail('Completed assignment was removed.');
        } catch (ValidationException) {
            $this->assertSame(AssignmentStatus::Completed, $other->fresh()->status);
            $this->assertDatabaseCount('assessment_responses', 1);
        }
        Livewire::test(ManageAssignments::class)->set('data.period_id', $s->period->id)
            ->callAction(TestAction::make('cancel')->table($new), data: ['revision' => 0, 'reason' => 'mistake', 'confirmed' => true])
            ->assertHasNoActionErrors();
        $this->assertNull($new->fresh());
        $this->assertNotNull($b->fresh());
        $this->assertDatabaseCount('assessment_responses', 1);
    }

    #[DataProvider('operators')]
    public function test_period_can_return_to_draft_before_responses_without_losing_accounts(AdminRole $role): void
    {
        $s = $this->scenario($role);
        $entry = $this->issue($s)[0];
        $account = $entry['account'];
        $old = $this->map($s, $account);
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ManageAssessmentPeriods::class)
            ->callAction(TestAction::make('returnToDraft')->table($s->period->fresh()), data: ['reason' => 'operational', 'confirmed' => true])
            ->assertHasNoActionErrors();
        $this->assertSame(PeriodStatus::Draft, $s->period->fresh()->status);
        $this->assertNull($old->fresh());
        $this->assertSame(0, $s->period->participants()->count());
        $this->assertNotNull($s->version->fresh()->frozen_at);
        $this->assertNotNull($account->fresh());
        $this->assertTrue(Hash::check($entry['password'], $account->fresh()->password));
        $this->assertFalse(app(ReviewerLetterSecrets::class)->available($s->hr, $account->fresh()));
        $this->assertDatabaseHas('audit_entries', ['event' => 'period.returned_to_draft', 'subject_id' => $s->period->id, 'actor_id' => $s->hr->id]);
        $lifecycle = app(PeriodLifecycle::class);
        $lifecycle->schedule($s->hr, $s->period->id);
        $lifecycle->advance($s->period->id);
        $this->assertTrue(app(ReviewerLetterSecrets::class)->available($s->hr, $account->fresh()));
        $new = $this->map($s, $account);
        $this->assertNotEquals($old->id, $new->id);
        app(ReviewerSubmissions::class)->saveDraft($account, $new->id, 0, ['helps' => 3]);
        try {
            $lifecycle->returnToDraft($s->hr, $s->period->id, 'operational');
            $this->fail('A started period was returned to draft.');
        } catch (ValidationException) {
            $this->assertTrue($new->fresh()->draft()->exists());
            $this->assertSame(PeriodStatus::Open, $s->period->fresh()->status);
        }
    }

    public function test_assignment_operations_are_independent_of_monitoring_but_require_assignment_permission(): void
    {
        $s = $this->scenario(AdminRole::HumanResources);
        $account = $this->issue($s)[0]['account'];
        $assignment = $this->map($s, $account);
        foreach ([AdminRole::Monitor, AdminRole::Analyst] as $role) {
            $user = User::factory()->create(['role' => $role, 'active' => true]);
            $this->actingAs($user, 'web')->get(ManageAssignments::getUrl(panel: 'admin'))->assertForbidden();
            try {
                app(AssignmentMapping::class)->correct($user, $assignment->id, 0, 'mistake');
                $this->fail('Restricted operator corrected assignment');
            } catch (AuthorizationException) {
                $this->assertNotNull($assignment->fresh());
            }
        }
        ApplicationSetting::updateOrCreate(['id' => 1], ['enabled_modules' => ['assignments']]);
        $this->actingAs($s->hr, 'web')->get(ManageAssignments::getUrl(panel: 'admin'))->assertOk();
        ApplicationSetting::updateOrCreate(['id' => 1], ['enabled_modules' => ['master']]);
        $this->get(ManageAssignments::getUrl(panel: 'admin'))->assertForbidden();
    }

    private function scenario(AdminRole $role): AssessmentScenario
    {
        $s = new AssessmentScenario;
        $s->hr->update(['role' => $role]);
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        app(PeriodLifecycle::class)->advance($s->period->id);

        return $s;
    }

    private function issue(AssessmentScenario $s, int $quantity = 1): array
    {
        return app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, ['type' => 'external_unidentified', 'quantity' => $quantity], (string) Str::uuid());
    }

    private function map(AssessmentScenario $s, ReviewerAccount $account): AssessmentAssignment
    {
        app(AssignmentMapping::class)->confirm($s->hr, $s->period->id, [[
            'reviewer_account_id' => $account->id,
            'period_employee_id' => $s->period->participants()->firstOrFail()->id,
            'reviewer_category_id' => $s->category->id,
        ]]);

        return $account->assignments()->firstOrFail();
    }
}
