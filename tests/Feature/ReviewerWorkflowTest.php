<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\AssignmentStatus;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Pages\MapReviewers;
use App\Filament\Resources\ReviewerAccountResource;
use App\Http\Middleware\ReviewerSession;
use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentResponse;
use App\Models\ReviewerAccount;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ScoringEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class ReviewerWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_issuance_is_random_hashed_idempotent_and_separate_from_recipients(): void
    {
        $scenario = $this->openScenario();
        $token = (string) Str::uuid();
        $issued = $this->issue($scenario, 2, $token);
        $a = $issued[0];
        $b = $issued[1];

        $this->assertMatchesRegularExpression('/^RV-[A-HJ-NP-Z2-9]{8}$/', $a['account']->username);
        $this->assertNotSame($a['account']->username, $b['account']->username);
        $this->assertNotSame($a['password'], $b['password']);
        $this->assertTrue(Hash::check($a['password'], $a['account']->fresh()->password));
        $this->assertStringNotContainsString($a['password'], json_encode(DB::table('audit_entries')->get()));
        $this->assertArrayNotHasKey('password', $a['account']->toArray());
        $this->assertNull($a['account']->recipient->employee_id);

        try {
            $this->issue($scenario, 2, $token);
            $this->fail('Penerbitan yang sama tidak boleh diulang.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('reviewer_accounts', 2);
        }
    }

    public function test_native_admin_pages_and_confidential_pdf_are_authorized(): void
    {
        $scenario = $this->openScenario();
        $analyst = User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]);
        $request = ['period_id' => $scenario->period->id, 'type' => 'external_unidentified', 'quantity' => 1, 'request_id' => (string) Str::uuid()];
        $this->actingAs($analyst)->post(route('admin.letters.issue'), $request)->assertForbidden();

        $this->actingAs($scenario->hr)->get(IssueReviewerAccounts::getUrl(panel: 'admin'))->assertOk()->assertSee('Terbitkan dan Unduh');
        $this->get(ReviewerAccountResource::getUrl(panel: 'admin'))->assertOk();
        $this->get(MapReviewers::getUrl(panel: 'admin'))->assertOk();

        $response = $this->post(route('admin.letters.issue'), $request);
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload('surat-penugasan-rahasia.pdf');
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $this->get(route('admin.letters.print', ReviewerAccount::firstOrFail()))->assertOk()->assertDownload('surat-penugasan-cetak-ulang.pdf');
    }

    public function test_bulk_mapping_revalidates_and_never_duplicates_an_assignment(): void
    {
        $scenario = $this->openScenario();
        $issued = $this->issue($scenario, 2);
        $rows = array_map(fn (array $entry): array => $this->row($scenario, $entry['account']), $issued);
        $mapping = app(AssignmentMapping::class);

        $this->assertCount(2, $mapping->preview($scenario->hr, $scenario->period->id, $rows));
        $this->assertSame(2, $mapping->confirm($scenario->hr, $scenario->period->id, [...$rows, $rows[0]]));
        $this->assertSame(0, $mapping->confirm($scenario->hr, $scenario->period->id, $rows));
        $this->assertDatabaseCount('assessment_assignments', 2);

        $other = app(ReviewerCredentials::class)->issue($scenario->hr, $scenario->period->id, [
            'type' => 'internal', 'employee_id' => $scenario->employee->id, 'quantity' => 1,
        ], (string) Str::uuid())[0];
        $this->expectException(ValidationException::class);
        $mapping->confirm($scenario->hr, $scenario->period->id, [$this->row($scenario, $other['account'])]);
    }

    public function test_guard_separation_and_end_to_end_draft_submission_isolation(): void
    {
        $scenario = $this->openScenario();
        [$issued, $other] = $this->issue($scenario, 2);
        $this->assign($scenario, [$issued, $other]);
        $mine = $issued['account']->assignments()->firstOrFail();
        $foreign = $other['account']->assignments()->firstOrFail();

        $this->get(route('reviewer.assignment', $mine))->assertRedirect(route('reviewer.home'));
        $this->post(route('reviewer.login'), $this->loginData($issued))->assertRedirect(route('reviewer.home'));
        $this->assertAuthenticatedAs($issued['account'], 'reviewer');
        $this->assertGuest('web');
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get(route('reviewer.assignment', $foreign))->assertNotFound();
        $this->postJson(route('reviewer.autosave', $foreign), ['revision' => 0, 'answers' => ['helps' => 5]])->assertNotFound();
        $this->get(route('reviewer.assignment', $mine))->assertOk()->assertSee('Membantu tim menyelesaikan tugas');
        $this->postJson(route('reviewer.autosave', $mine), ['revision' => 0, 'answers' => ['helps' => 4, 'comment' => 'Catatan uji privat']])
            ->assertOk()->assertJsonPath('revision', 1);
        $this->get(route('reviewer.assignment', $mine))->assertOk()->assertSee('Catatan uji privat');

        $this->postJson(route('reviewer.autosave', $mine), ['revision' => 0, 'answers' => ['helps' => 1]])->assertConflict();
        $this->post(route('reviewer.submit', $mine), ['revision' => 1, 'confirm' => 1])->assertConflict();
        $this->post(route('reviewer.prepare-review', $mine), ['revision' => 1, 'answers' => ['helps' => 4, 'comment' => 'Catatan uji privat']])->assertRedirect(route('reviewer.review', $mine));
        $this->get(route('reviewer.review', $mine))->assertOk()->assertSee('Catatan uji privat');
        $this->post(route('reviewer.submit', $mine), ['revision' => 2, 'confirm' => 1])->assertRedirect(route('reviewer.assignment', $mine));
        $this->post(route('reviewer.submit', $mine), ['revision' => 2, 'confirm' => 1])->assertConflict();
        $this->get(route('reviewer.assignment', $mine))->assertOk()->assertSee('Penilaian Terkirim')->assertDontSee('Catatan uji privat');

        $response = AssessmentResponse::firstOrFail();
        $this->assertSame(4, (int) $response->answers['helps']);
        $this->assertArrayNotHasKey('reviewer_account_id', $response->getAttributes());
        $this->assertArrayNotHasKey('assessment_assignment_id', $response->getAttributes());
        $this->assertStringNotContainsString('Catatan uji privat', $response->getRawOriginal('answers'));
        $this->assertDatabaseCount('assessment_responses', 1);
        $this->assertDatabaseCount('assessment_drafts', 0);
        $this->assertSame(AssignmentStatus::Completed, $mine->fresh()->status);
        $this->expectException(\DomainException::class);
        $response->update(['answers' => ['helps' => 1]]);
    }

    public function test_all_seven_answer_types_are_validated_reviewed_and_submitted_without_changing_scoring(): void
    {
        $scenario = new AssessmentScenario;
        $definition = AssessmentScenario::allTypesDefinition();
        $scenario->version->update(['definition' => $definition]);
        app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        app(PeriodLifecycle::class)->advance($scenario->period->id);
        $issued = $this->issue($scenario)[0];
        $this->assign($scenario, [$issued]);
        $assignment = $issued['account']->assignments()->firstOrFail();

        $this->post(route('reviewer.login'), $this->loginData($issued))->assertRedirect(route('reviewer.home'));
        $form = $this->get(route('reviewer.assignment', $assignment))->assertOk()
            ->assertSee('data-number-slider', false)->assertSee('Belum dijawab')->assertSee('step="5"', false);
        foreach (['likert', 'numeric', 'single_choice', 'multiple_choice', 'short_text', 'long_text', 'yes_no'] as $type) {
            $form->assertSee('data-question-type="'.$type.'"', false);
        }

        $answers = [
            'q_likert' => 'opsi_5', 'q_numeric' => 72.5, 'q_single' => 'high',
            'q_multiple' => ['high', 'low'], 'q_short' => 'Umpan balik singkat',
            'q_long' => 'Umpan balik panjang yang bersifat rahasia', 'q_yes_no' => 'opsi_2',
        ];
        $this->postJson(route('reviewer.autosave', $assignment), ['revision' => 0, 'answers' => array_replace($answers, ['q_numeric' => 101])])
            ->assertUnprocessable()->assertJsonValidationErrors('answers.q_numeric');
        $this->postJson(route('reviewer.autosave', $assignment), ['revision' => 0, 'answers' => array_replace($answers, ['q_multiple' => ['invalid']])])
            ->assertUnprocessable()->assertJsonValidationErrors('answers.q_multiple');
        $this->postJson(route('reviewer.autosave', $assignment), ['revision' => 0, 'answers' => $answers, 'answers_na' => ['q_numeric' => '1']])
            ->assertOk()->assertJsonPath('revision', 1);
        $this->assertSame('__na', $assignment->draft()->firstOrFail()->answers['q_numeric']);
        $this->postJson(route('reviewer.autosave', $assignment), ['revision' => 1, 'answers' => $answers])
            ->assertOk()->assertJsonPath('revision', 2);
        $this->get(route('reviewer.assignment', $assignment))->assertOk()->assertSee('value="72.5"', false)->assertSee('Umpan balik singkat');
        $this->post(route('reviewer.prepare-review', $assignment), ['revision' => 2, 'answers' => $answers])
            ->assertRedirect(route('reviewer.review', $assignment));
        $this->get(route('reviewer.review', $assignment))->assertOk()->assertSee('Selalu')->assertSee('72.5')
            ->assertSee('Rendah, Tinggi')->assertSee('Umpan balik panjang yang bersifat rahasia')->assertSee('Ya');
        $this->post(route('reviewer.submit', $assignment), ['revision' => 3, 'confirm' => 1])
            ->assertRedirect(route('reviewer.assignment', $assignment));
        $response = AssessmentResponse::firstOrFail();
        $this->assertEquals(array_replace($answers, ['q_multiple' => ['low', 'high']]), $response->answers);
        $this->assertEqualsWithDelta(84.5, app(ScoringEngine::class)->grade($definition, $response->answers, 'strict')['overall'], 0.00001);
        $this->assertArrayNotHasKey('reviewer_account_id', $response->getAttributes());
        $this->assertDatabaseCount('assessment_drafts', 0);
    }

    public function test_expiration_revocation_and_reset_end_reviewer_sessions(): void
    {
        $scenario = $this->openScenario();
        $issued = $this->issue($scenario)[0];
        $account = $issued['account'];

        $this->post(route('reviewer.login'), $this->loginData($issued))->assertRedirect(route('reviewer.home'));
        $this->assertAuthenticated('reviewer');
        $reset = app(ReviewerCredentials::class)->reset($scenario->hr, $account);
        Auth::forgetGuards();
        $this->get('/')->assertOk()->assertSee('Masuk ke Portal');
        $this->assertGuest('reviewer');
        $this->post(route('reviewer.login'), $this->loginData($issued))->assertSessionHasErrors('username');
        $this->post(route('reviewer.login'), $this->loginData($reset))->assertRedirect(route('reviewer.home'));

        app(ReviewerCredentials::class)->revoke($scenario->hr, $account);
        Auth::forgetGuards();
        $this->get('/')->assertSee('Masuk ke Portal');
        $this->post(route('reviewer.login'), $this->loginData($reset))->assertSessionHasErrors('username');

        $expired = $this->issue($scenario)[0];
        $this->travelTo($scenario->period->ends_at);
        $this->post(route('reviewer.login'), $this->loginData($expired))->assertSessionHasErrors('username');
    }

    public function test_requests_recheck_time_and_module_toggles(): void
    {
        $scenario = $this->openScenario();
        $issued = $this->issue($scenario)[0];
        $this->assign($scenario, [$issued]);
        $assignment = AssessmentAssignment::firstOrFail();
        $this->actingAs($issued['account'], 'reviewer')
            ->withSession([ReviewerSession::CREDENTIAL_VERSION => 1]);

        $scenario->period->forceFill(['starts_at' => now()->addMinute()])->save();
        $this->postJson(route('reviewer.autosave', $assignment), ['revision' => 0])->assertStatus(423);
        ApplicationSetting::create(['enabled_modules' => ['master']]);
        $this->get('/')->assertNotFound();
        $this->postJson(route('reviewer.autosave', $assignment), ['revision' => 0])->assertNotFound();
    }

    private function openScenario(): AssessmentScenario
    {
        $scenario = new AssessmentScenario;
        app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        app(PeriodLifecycle::class)->advance($scenario->period->id);

        return $scenario;
    }

    private function issue(AssessmentScenario $scenario, int $quantity = 1, ?string $token = null): array
    {
        return app(ReviewerCredentials::class)->issue($scenario->hr, $scenario->period->id, [
            'type' => 'external_unidentified', 'quantity' => $quantity,
        ], $token ?? (string) Str::uuid());
    }

    private function row(AssessmentScenario $scenario, ReviewerAccount $account): array
    {
        return [
            'reviewer_account_id' => $account->id,
            'period_employee_id' => $scenario->period->participants()->value('id'),
            'reviewer_category_id' => $scenario->category->id,
        ];
    }

    private function assign(AssessmentScenario $scenario, array $entries): void
    {
        app(AssignmentMapping::class)->confirm($scenario->hr, $scenario->period->id,
            array_map(fn (array $entry): array => $this->row($scenario, $entry['account']), $entries));
    }

    private function loginData(array $entry): array
    {
        return ['username' => $entry['account']->username, 'password' => $entry['password']];
    }
}
