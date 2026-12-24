<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Enums\ResultStatus;
use App\Enums\ResultValidity;
use App\Filament\Pages\EmployeeAcknowledgements;
use App\Filament\Pages\ProcessResults;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Pages\ManageAssessmentPeriods;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\Employee;
use App\Models\EmployeePortalAccount;
use App\Models\EmployeeResultAcknowledgement;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\EmployeePortal;
use App\Services\Assessment\EmployeePortalPolicy;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReportDelivery;
use App\Services\Assessment\ResultCorrection;
use App\Services\Assessment\ResultPublication;
use App\Services\Assessment\RetentionReview;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerSubmissions;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class EmployeePortalTest extends TestCase
{
    use RefreshDatabase;

    private const array POLICY = ['enabled' => true, 'confirmation' => 'required', 'allow_response' => true, 'deadline_days' => 7];

    private const string TEMPORARY = 'Synthetic-temporary-2026';

    private const string PERSONAL = 'Synthetic-personal-2026';

    public function test_default_off_native_policy_and_freeze(): void
    {
        $scenario = new AssessmentScenario;
        $this->assertNull($scenario->period->employee_portal_policy);
        $this->get('/pegawai')->assertNotFound();
        $this->actingAs($scenario->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ManageAssessmentPeriods::class)->mountAction(TestAction::make('edit')->table($scenario->period))
            ->fillForm(['employee_portal_policy' => self::POLICY])->callMountedAction()->assertHasNoActionErrors();
        $scenario->period->refresh();
        $this->assertSame(self::POLICY, $scenario->period->employee_portal_policy);
        $this->assertDatabaseHas('audit_entries', ['event' => 'period.employee_portal_policy_changed', 'subject_id' => $scenario->period->id]);
        $copy = app(PeriodLifecycle::class)->duplicate($scenario->hr, $scenario->period->id, [
            'name' => 'Salinan Portal QA', 'starts_at' => now()->addHour(), 'ends_at' => now()->addDay(),
        ])['period'];
        $this->assertSame(self::POLICY, $copy->employee_portal_policy);
        app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        $this->assertSame(PeriodStatus::Scheduled, $scenario->period->fresh()->status);
        $this->get('/pegawai')->assertNotFound();
        $this->expectException(ValidationException::class);
        $scenario->period->fresh()->update(['employee_portal_policy' => null]);
    }

    public function test_own_published_result_acknowledgement_and_clarification_workflow(): void
    {
        [$scenario, $result, $other] = $this->published(self::POLICY);
        $checksum = $result->checksum;
        $report = $result->report;
        $portal = app(EmployeePortal::class);
        $this->get('/pegawai')->assertOk()->assertSee('Nomor pegawai');
        $this->get(route('employee-portal.result', $result))->assertForbidden();
        $portal->reset($scenario->hr, $result->id, self::TEMPORARY);
        $account = EmployeePortalAccount::sole();
        $this->assertTrue(Hash::check(self::TEMPORARY, $account->password));
        $this->from('/pegawai')->post('/pegawai/masuk', ['username' => $scenario->employee->employee_number, 'password' => 'invalid-password'])->assertSessionHasErrors('username');
        $this->post('/pegawai/masuk', ['username' => $scenario->employee->employee_number, 'password' => self::TEMPORARY])->assertRedirect('/pegawai');
        $this->get('/pegawai')->assertOk()->assertSee('Buat kata sandi pribadi');
        $this->get(route('employee-portal.result', $result))->assertForbidden();
        $this->from('/pegawai')->post('/pegawai/kata-sandi', ['password' => self::PERSONAL, 'password_confirmation' => self::TEMPORARY])->assertSessionHasErrors('password');
        $this->assertTrue($account->fresh()->must_change_password);
        $this->post('/pegawai/kata-sandi', ['password' => self::PERSONAL, 'password_confirmation' => self::PERSONAL])->assertRedirect('/pegawai');
        $this->get('/pegawai')->assertOk()->assertSee('Hasil Saya');
        $this->get(route('employee-portal.result', $other))->assertNotFound();
        $this->post(route('employee-portal.acknowledge', $other), ['confirmed' => 1])->assertNotFound();
        $url = route('employee-portal.result', $result);
        $this->get($url)->assertOk()->assertSee('75,00 / 100')->assertSee('Konfirmasi wajib')->assertDontSee('Rekan Sejawat')->assertHeader('X-Frame-Options', 'DENY');
        $this->from($url)->post(route('employee-portal.acknowledge', $result), ['confirmed' => '1', 'clarification_requested' => '1'])->assertSessionHasErrors('response')
            ->assertSessionHasInput('employee_result_id', (string) $result->id)
            ->assertSessionHasInput('confirmed', true)
            ->assertSessionHasInput('clarification_requested', true);
        $this->assertDatabaseCount('employee_result_acknowledgements', 0);
        $this->post(route('employee-portal.acknowledge', $result), ['confirmed' => '1', 'clarification_requested' => '1', 'response' => str_repeat('x', 2001)])
            ->assertSessionHasErrors('response')
            ->assertSessionMissing('_old_input.response')
            ->assertSessionMissing('_old_input.password');
        $this->assertDatabaseCount('employee_result_acknowledgements', 0);
        $this->post(route('employee-portal.acknowledge', $result), ['confirmed' => 1, 'clarification_requested' => 1, 'response' => 'Klarifikasi sintetis'])->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Menunggu klarifikasi')->assertSee('Klarifikasi sintetis');
        $this->post(route('employee-portal.acknowledge', $result), ['confirmed' => 1, 'response' => 'Duplikasi'])->assertRedirect($url);
        $this->assertDatabaseCount('employee_result_acknowledgements', 1);
        $ack = EmployeeResultAcknowledgement::sole();
        $this->assertSame('Klarifikasi sintetis', $ack->response);
        $this->assertStringNotContainsString('Klarifikasi sintetis', DB::table('employee_result_acknowledgements')->value('response'));
        $this->assertDatabaseHas('audit_entries', ['event' => 'employee_portal.acknowledged', 'subject_id' => $ack->id, 'actor_id' => null]);
        $analyst = User::factory()->create(['role' => AdminRole::Analyst]);
        $this->actingAs($analyst, 'web')->get(EmployeeAcknowledgements::getUrl(panel: 'admin'))->assertForbidden();
        $this->actingAs($scenario->hr, 'web')->get(EmployeeAcknowledgements::getUrl(panel: 'admin'))->assertOk()->assertSee('Menunggu klarifikasi');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(EmployeeAcknowledgements::class)->mountAction(TestAction::make('resolve')->table($result))
            ->fillForm(['resolution' => 'Jawaban SDM sintetis'])->callMountedAction()->assertHasNoActionErrors();
        $this->get($url)->assertOk()->assertSee('Klarifikasi selesai')->assertSee('Jawaban SDM sintetis');
        $this->assertDatabaseHas('audit_entries', ['event' => 'employee_portal.clarification_resolved', 'subject_id' => $ack->id, 'actor_id' => $scenario->hr->id]);
        $this->assertSame($checksum, $result->fresh()->checksum);
        $this->assertSame($report, $result->fresh()->report);
        $portal->revoke($scenario->hr, $result->id);
        $this->get($url)->assertForbidden();
        $this->assertDatabaseCount('employee_result_acknowledgements', 1);
    }

    public function test_deadline_optional_view_only_and_privacy_floor(): void
    {
        [$scenario, $result] = $this->published(['enabled' => true, 'confirmation' => 'optional', 'deadline_days' => 1]);
        $portal = app(EmployeePortal::class);
        $portal->reset($scenario->hr, $result->id, self::TEMPORARY);
        $this->post('/pegawai/masuk', ['username' => $scenario->employee->employee_number, 'password' => self::TEMPORARY])->assertRedirect('/pegawai');
        $this->post('/pegawai/kata-sandi', ['password' => self::PERSONAL, 'password_confirmation' => self::PERSONAL])->assertRedirect('/pegawai');
        $url = route('employee-portal.result', $result);
        $this->post(route('employee-portal.acknowledge', $result), ['confirmed' => 1, 'response' => 'Tidak diizinkan'])->assertForbidden();
        $this->travelTo($result->period->published_at->addDay());
        $this->get($url)->assertOk()->assertSee('Tenggat terlewati')->assertDontSee('Kirim konfirmasi');
        $this->post(route('employee-portal.acknowledge', $result), ['confirmed' => 1])->assertForbidden();
        $this->assertDatabaseCount('employee_result_acknowledgements', 0);
        $this->assertSame(['enabled' => true, 'confirmation' => 'none', 'allow_response' => false, 'deadline_days' => null], EmployeePortalPolicy::normalize(['enabled' => true, 'confirmation' => 'none', 'allow_response' => true, 'deadline_days' => 7]));
        // Simulate a frozen non-anonymous group without mutating the stored snapshot.
        $participant = $result->participant;
        $configuration = $participant->scoringConfiguration($result->period);
        $configuration['categories'][$scenario->category->id]['anonymous'] = false;
        $participant->frozen_configuration = $configuration;
        $result->setRelation('participant', $participant);
        $this->assertSame(ResultStatus::Suppressed, EmployeePortalPolicy::employeeReport($result)['status']);
        $this->assertNull(EmployeePortalPolicy::employeeReport($result)['score']);
        ApplicationSetting::create(['enabled_modules' => []]);
        $this->get($url)->assertNotFound();
    }

    public function test_view_only_reset_and_inactive_account(): void
    {
        [$scenario, $result] = $this->published(['enabled' => true, 'confirmation' => 'none']);
        $portal = app(EmployeePortal::class);
        $portal->reset($scenario->hr, $result->id, self::TEMPORARY);
        $this->post('/pegawai/masuk', ['username' => $scenario->employee->employee_number, 'password' => self::TEMPORARY])->assertRedirect('/pegawai');
        $this->post('/pegawai/kata-sandi', ['password' => self::PERSONAL, 'password_confirmation' => self::PERSONAL])->assertRedirect('/pegawai');
        $url = route('employee-portal.result', $result);
        $this->get($url)->assertOk()->assertDontSee('Kirim konfirmasi');
        $this->post(route('employee-portal.acknowledge', $result), ['confirmed' => 1])->assertForbidden();
        $portal->reset($scenario->hr, $result->id, self::TEMPORARY);
        $this->get($url)->assertForbidden();
        $this->post('/pegawai/masuk', ['username' => $scenario->employee->employee_number, 'password' => self::TEMPORARY])->assertRedirect('/pegawai');
        $this->post('/pegawai/kata-sandi', ['password' => self::PERSONAL, 'password_confirmation' => self::PERSONAL])->assertRedirect('/pegawai');
        $scenario->employee->update(['active' => false]);
        $this->get($url)->assertForbidden();
        $this->assertDatabaseCount('employee_result_acknowledgements', 0);
    }

    public function test_correction_hold_restoration_and_replacement_preserve_snapshot_and_receipt(): void
    {
        [$scenario, $result, $other] = $this->published(self::POLICY);
        $period = $result->period;
        $checker = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $correction = app(ResultCorrection::class);
        $portal = app(EmployeePortal::class);
        $portal->reset($scenario->hr, $result->id, self::TEMPORARY);
        $this->post('/pegawai/masuk', ['username' => $scenario->employee->employee_number, 'password' => self::TEMPORARY])->assertRedirect('/pegawai');
        $this->post('/pegawai/kata-sandi', ['password' => self::PERSONAL, 'password_confirmation' => self::PERSONAL])->assertRedirect('/pegawai');
        $url = route('employee-portal.result', $result);
        $this->post(route('employee-portal.acknowledge', $result), ['confirmed' => 1])->assertRedirect($url);
        $checksum = $result->checksum;
        $receipt = EmployeeResultAcknowledgement::sole()->getRawOriginal();
        Queue::fake();
        $delivery = app(ReportDelivery::class);
        $export = $delivery->request($scenario->hr, 'individual', 'xlsx', ['result_id' => $result->id]);
        $periodExport = $delivery->request($scenario->hr, 'aggregates', 'xlsx', ['period_id' => $period->id]);
        $this->actingAs($scenario->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ProcessResults::class)
            ->mountAction(TestAction::make('requestCorrection')->table($period))->fillForm(['reason' => 'Verifikasi sintetis'])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(ResultValidity::Review, $period->fresh()->result_validity);
        $this->assertFalse(AggregateResult::published()->whereKey($result->id)->exists());
        $this->assertFalse(Gate::forUser($scenario->hr)->allows('view', $result->fresh()));
        $this->assertTrue($export->fresh()->expires_at <= now());
        $this->assertTrue($periodExport->fresh()->expires_at <= now());
        $this->get($url)->assertOk()->assertDontSee('75,00 / 100')->assertDontSee('Kirim konfirmasi');
        $this->post(route('employee-portal.acknowledge', $result), ['confirmed' => 1])->assertForbidden();
        try {
            $correction->restore($scenario->hr, $period->id, 'Tidak boleh sendiri');
            $this->fail('Self approval must fail');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $correction->restore($checker, $period->id, 'Hasil sah');
        $this->get($url)->assertOk()->assertSee('75,00 / 100');
        $this->assertTrue($export->fresh()->expires_at <= now());
        $correction->request($scenario->hr, $period->id, 'Butuh penilaian ulang');
        $replacement = app(PeriodLifecycle::class)->duplicate($scenario->hr, $period->id, [
            'name' => 'Penilaian Pengganti Sintetis', 'starts_at' => now()->addHour(), 'ends_at' => now()->addDay(),
        ])['period'];
        $correction->approve($checker, $period->id, $replacement->id, 'Setujui penilaian ulang');
        $lifecycle = app(PeriodLifecycle::class);
        $lifecycle->schedule($scenario->hr, $replacement->id);
        $this->travelTo($replacement->starts_at);
        $lifecycle->advance($replacement->id);
        $this->travelTo($replacement->ends_at);
        $lifecycle->advance($replacement->id);
        $publication = app(ResultPublication::class);
        $publication->process($scenario->hr, $replacement->id);
        try {
            $publication->publish($scenario->hr, $replacement->id);
            $this->fail('Requester cannot publish replacement');
        } catch (AuthorizationException|HttpException $exception) {
            $this->assertTrue($exception instanceof AuthorizationException || $exception->getStatusCode() === 403);
        }
        $publication->publish($checker, $replacement->id);
        $this->assertSame(ResultValidity::Superseded, $period->fresh()->result_validity);
        $this->assertTrue($replacement->fresh()->isReleased());
        $this->assertSame($checksum, $result->fresh()->checksum);
        $this->assertSame($receipt, EmployeeResultAcknowledgement::sole()->getRawOriginal());
        $this->assertDatabaseCount('aggregate_results', 4);
        $this->get($url)->assertOk()->assertDontSee('75,00 / 100')->assertSee('Lihat hasil pengganti');
        $this->get(route('employee-portal.result', $other))->assertNotFound();
    }

    public function test_retention_is_review_only_with_dynamic_policy_and_hold(): void
    {
        [$scenario, $result] = $this->published(self::POLICY);
        $period = $result->period;
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $review = app(RetentionReview::class);
        $this->assertNull(ApplicationSetting::current()->retention_review_policy);
        $this->assertSame('Belum diatur', $review::status($period));
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(Settings::class)
            ->fillForm(['retention_review_policy' => ['responses' => 2, 'snapshots' => 2, 'acknowledgements' => 2, 'audit' => 2]])
            ->call('save')->assertHasNoErrors();
        $this->assertSame(2, ApplicationSetting::current()->retention_review_policy['responses']);
        $this->assertDatabaseHas('audit_entries', ['event' => 'retention.policy_changed', 'actor_id' => $admin->id]);
        $this->assertSame('Belum jatuh tempo', $review::status($period));
        $this->travel(3)->days();
        $this->assertSame('Perlu tinjauan', $review::status($period));
        $this->assertTrue($review::due(AssessmentPeriod::whereKey($period->id))->exists());
        $this->assertStringContainsString('1 periode perlu tinjauan', $review::preview($admin));
        $this->assertDatabaseCount('assessment_responses', 3);
        $this->assertDatabaseCount('aggregate_results', 2);
        Livewire::test(ManageAssessmentPeriods::class)->mountAction(TestAction::make('holdRetention')->table($period))
            ->fillForm(['reason' => 'Audit sintetis'])->callMountedAction()->assertHasNoActionErrors();
        try {
            $review->setHold($admin, $period->id, true, 'Aksi lama');
            $this->fail('Stale hold must never become release');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }
        $this->assertSame('Ditahan', $review::status($period->fresh()));
        $this->assertFalse($review::due(AssessmentPeriod::whereKey($period->id))->exists());
        Livewire::test(ManageAssessmentPeriods::class)->mountAction(TestAction::make('releaseRetention')->table($period->fresh()))
            ->fillForm(['reason' => 'Audit selesai'])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('Perlu tinjauan', $review::status($period->fresh()));
        app(ResultCorrection::class)->request($scenario->hr, $period->id, 'Peninjauan');
        $this->assertSame('Belum memenuhi syarat', $review::status($period->fresh()));
        $this->assertDatabaseCount('assessment_responses', 3);
        $this->assertDatabaseCount('aggregate_results', 2);
        try {
            $review->setHold($scenario->hr, $period->id, true, 'Tidak berwenang');
            $this->fail('Only system administrator can hold retention');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_administrative_closure_is_not_a_receipt_and_keeps_real_confirmation_possible(): void
    {
        [$scenario, $result, $other] = $this->published(self::POLICY);
        $portal = app(EmployeePortal::class);
        $this->assertFalse(EmployeePortal::canCloseAdministratively($result));
        $this->assertFalse(EmployeePortal::overdueRequired(EmployeePortal::results())->exists());
        $other->participant->employee->update(['active' => false]);
        $this->actingAs($scenario->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(EmployeeAcknowledgements::class)
            ->mountAction(TestAction::make('closeAdministratively')->table($other))
            ->fillForm(['reason' => 'Pegawai nonaktif, tindak lanjut sintetis selesai'])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertDatabaseCount('employee_result_followups', 1);
        $this->assertDatabaseCount('employee_result_acknowledgements', 0);
        $this->assertSame('Belum dikonfirmasi', EmployeePortal::status($other->fresh()));
        $this->assertFalse(EmployeePortal::canCloseAdministratively($other->fresh()));
        $this->assertStringNotContainsString('tindak lanjut sintetis', DB::table('employee_result_followups')->value('reason'));
        $this->assertDatabaseHas('audit_entries', ['event' => 'employee_portal.administratively_closed', 'actor_id' => $scenario->hr->id]);
        $otherEmployee = $other->participant->employee;
        $otherEmployee->update(['active' => true]);
        $portal->reset($scenario->hr, $other->id, self::TEMPORARY);
        $this->post('/pegawai/masuk', ['username' => $otherEmployee->employee_number, 'password' => self::TEMPORARY])->assertRedirect('/pegawai');
        $this->post('/pegawai/kata-sandi', ['password' => self::PERSONAL, 'password_confirmation' => self::PERSONAL])->assertRedirect('/pegawai');
        $this->post(route('employee-portal.acknowledge', $other), ['confirmed' => 1])->assertRedirect(route('employee-portal.result', $other));
        $this->assertDatabaseCount('employee_result_acknowledgements', 1);
        $this->assertSame('Dikonfirmasi', EmployeePortal::status($other->fresh()));
        $this->assertSame($other->checksum, $other->fresh()->checksum);
        $this->travelTo(EmployeePortalPolicy::deadline($result->period));
        $this->assertTrue(EmployeePortal::overdueRequired(EmployeePortal::results())->whereKey($result->id)->exists());
        $this->assertTrue(EmployeePortal::canCloseAdministratively($result->fresh()));
        $analyst = User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]);
        try {
            $portal->closeAdministratively($analyst, $result->id, 'Tidak berwenang');
            $this->fail('Analis must not close');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        app(ResultCorrection::class)->request($scenario->hr, $result->assessment_period_id, 'Tahan hasil');
        $this->assertFalse(EmployeePortal::canCloseAdministratively($result->fresh()));
        $this->assertFalse(EmployeePortal::overdueRequired(EmployeePortal::results())->exists());
        $checker = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        app(ResultCorrection::class)->restore($checker, $result->assessment_period_id, 'Hasil sah');
        $portal->closeAdministratively($scenario->hr, $result->id, 'Tenggat terlewati, sudah ditindaklanjuti');
        $this->assertDatabaseCount('employee_result_followups', 2);
        $this->assertDatabaseCount('employee_result_acknowledgements', 1);
        $this->assertNull($result->fresh()->acknowledgement);
        $this->assertSame($result->checksum, $result->fresh()->checksum);
        $this->assertFalse(EmployeePortal::overdueRequired(EmployeePortal::results())->exists());
        $this->assertFalse(EmployeePortal::canCloseAdministratively($result->fresh()));
    }

    private function published(array $policy): array
    {
        $scenario = new AssessmentScenario;
        $other = Employee::factory()->create(['organizational_unit_id' => $scenario->employee->organizational_unit_id, 'position_id' => $scenario->employee->position_id]);
        $period = $scenario->period;
        $period->update(['scope_employee_ids' => [$scenario->employee->id, $other->id], 'employee_portal_policy' => $policy]);
        $lifecycle = app(PeriodLifecycle::class);
        $lifecycle->schedule($scenario->hr, $period->id);
        $lifecycle->advance($period->id);
        $participant = $period->participants()->where('employee_id', $scenario->employee->id)->firstOrFail();
        $issued = app(ReviewerCredentials::class)->issue($scenario->hr, $period->id, ['type' => 'external_unidentified', 'quantity' => 3], (string) Str::uuid());
        foreach ($issued as $entry) {
            $account = $entry['account'];
            app(AssignmentMapping::class)->confirm($scenario->hr, $period->id, [[
                'reviewer_account_id' => $account->id, 'period_employee_id' => $participant->id, 'reviewer_category_id' => $scenario->category->id,
            ]]);
            $assignment = $account->assignments()->firstOrFail();
            app(ReviewerSubmissions::class)->saveDraft($account, $assignment->id, 0, ['helps' => 4], review: true);
            app(ReviewerSubmissions::class)->submit($account, $assignment->id, 1);
        }
        $this->travelTo($period->ends_at);
        $lifecycle->advance($period->id);
        $publication = app(ResultPublication::class);
        $publication->process($scenario->hr, $period->id);
        $this->get('/pegawai')->assertNotFound();
        $publication->publish($scenario->hr, $period->id);

        return [$scenario, AggregateResult::where('period_employee_id', $participant->id)->firstOrFail(),
            AggregateResult::where('assessment_period_id', $period->id)->where('period_employee_id', '!=', $participant->id)->firstOrFail()];
    }
}
