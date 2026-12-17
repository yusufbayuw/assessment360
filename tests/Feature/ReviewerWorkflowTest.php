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
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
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

    public function test_native_issuance_prepares_only_parameters_and_posts_credentials_directly(): void
    {
        $s = $this->openScenario();
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $participant = $s->period->participants()->firstOrFail();
        $component = Livewire::withQueryParams(['period' => $s->period->id])->test(IssueReviewerAccounts::class)
            ->assertSet('data.period_id', $s->period->id)
            ->fillForm(['type' => 'external_unidentified', 'quantity' => 2, 'format' => 'xlsx',
                'category_id' => $s->category->id, 'participant_ids' => [$participant->id]])
            ->call('prepareIssue')->assertHasNoErrors()->assertNotDispatched('assessment-credential-post')
            ->assertSee('Pratinjau Penugasan untuk Setiap Akun Baru');
        $this->assertDatabaseCount('reviewer_accounts', 0);
        $component->set('data.quantity', 3)->assertSet('preview', null)
            ->call('prepareIssue')->assertHasNoErrors()->assertNotDispatched('assessment-credential-post')
            ->call('prepareIssue')->assertHasNoErrors()
            ->assertDispatched('assessment-credential-post', fn ($name, $params) => $params['target'] === 'credential-issue-post'
                && $params['parameters']['quantity'] === 3 && $params['parameters']['format'] === 'xlsx'
                && ! array_key_exists('password', $params['parameters']));
        $this->assertDatabaseCount('reviewer_accounts', 0);
        $this->post(route('admin.letters.issue'), $component->get('preview'))->assertOk()->assertDownload('surat-penugasan-rahasia.xlsx');
        $this->assertDatabaseCount('reviewer_accounts', 3);
        $this->assertDatabaseCount('assessment_assignments', 3);
        $this->postJson(route('admin.letters.issue'), $component->get('preview'))->assertUnprocessable();
        $this->assertDatabaseCount('reviewer_accounts', 3);
    }

    public function test_native_admin_pages_and_confidential_pdf_are_authorized(): void
    {
        $scenario = $this->openScenario();
        $analyst = User::factory()->create(['role' => AdminRole::Analyst, 'active' => true]);
        $request = ['period_id' => $scenario->period->id, 'type' => 'external_unidentified', 'quantity' => 1, 'request_id' => (string) Str::uuid()];
        $this->actingAs($analyst)->post(route('admin.letters.issue'), $request)->assertForbidden();

        $this->actingAs($scenario->hr)->get(IssueReviewerAccounts::getUrl(panel: 'admin'))->assertOk()->assertSee('Terbitkan dan Unduh')
            ->assertSee('Isi 1–100 untuk penerima tanpa nama.')
            ->assertSee('Perpanjangan periode tidak otomatis memperpanjang batas khusus ini.')
            ->assertSee('credential-issue-post')->assertSee('wire:submit="prepareIssue"', false);
        $this->get(ReviewerAccountResource::getUrl(panel: 'admin'))->assertOk();
        $this->get(MapReviewers::getUrl(panel: 'admin'))->assertOk();

        $response = $this->post(route('admin.letters.issue'), $request);
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload('surat-penugasan-rahasia.pdf');
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $this->get(route('admin.letters.print', ReviewerAccount::firstOrFail()))->assertRedirect(IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => [ReviewerAccount::firstOrFail()->id]]));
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
        $this->get(route('reviewer.assignment', $mine))->assertOk()->assertSee('Membantu tim menyelesaikan tugas')
            ->assertSee('data-dimension-progress', false)->assertSee('0/1 wajib');
        $this->postJson(route('reviewer.autosave', $mine), ['revision' => 0, 'answers' => ['helps' => 4, 'comment' => 'Catatan uji privat']])
            ->assertOk()->assertJsonPath('revision', 1);
        $this->get(route('reviewer.assignment', $mine))->assertOk()->assertSee('Catatan uji privat')->assertSee('1/1 wajib');

        $this->postJson(route('reviewer.autosave', $mine), ['revision' => 0, 'answers' => ['helps' => 1]])->assertConflict();
        $this->post(route('reviewer.submit', $mine), ['revision' => 1, 'confirm' => 1])->assertConflict();
        $this->post(route('reviewer.prepare-review', $mine), ['revision' => 1, 'answers' => ['helps' => 4, 'comment' => 'Catatan uji privat']])->assertRedirect(route('reviewer.review', $mine));
        $this->get(route('reviewer.review', $mine))->assertOk()->assertSee('Catatan uji privat')
            ->assertSee(route('reviewer.assignment', $mine).'#dimensi-teamwork', false)
            ->assertSee('Ubah bagian Kerja Sama');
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
        foreach ([
            'Pilih satu tingkat pada skala yang tersedia.',
            'Pilih satu jawaban yang paling sesuai.',
            'Pilih satu atau beberapa jawaban yang sesuai.',
            'Tuliskan jawaban singkat, maksimal 255 karakter.',
            'Tuliskan uraian, maksimal 4.000 karakter.',
            'Pilih Ya atau Tidak sesuai pengamatan.',
            'Pilih hanya jika pertanyaan tidak relevan.',
        ] as $hint) {
            $form->assertSee($hint);
        }
        $form->assertSee('id="answer-q_numeric-guidance"', false)
            ->assertSee('aria-describedby="answer-q_numeric-guidance"', false)
            ->assertDontSee('Skor mentah untuk pilihan ini.')
            ->assertDontSee('Skor hasil normalisasi menjadi');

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

    public function test_review_with_a_missing_required_answer_preserves_the_encrypted_draft(): void
    {
        $this->freezeTime();
        $scenario = $this->openScenario();
        $issued = $this->issue($scenario)[0];
        $this->assign($scenario, [$issued]);
        $assignment = $issued['account']->assignments()->firstOrFail();
        $formUrl = route('reviewer.assignment', $assignment);
        $reviewUrl = route('reviewer.review', $assignment);
        $brandUrl = route('branding.asset', 'logo');
        $comment = 'Catatan uji yang belum tersimpan';

        $this->post(route('reviewer.login'), $this->loginData($issued))->assertRedirect(route('reviewer.home'));
        $response = $this->withSession(['_previous.url' => $brandUrl])->post(route('reviewer.prepare-review', $assignment), [
            'revision' => 0, 'answers' => ['comment' => $comment],
        ])->assertRedirect($formUrl)->assertSessionHasErrors(['answers.helps' => 'Jawaban wajib diisi.'])
            ->assertSessionMissing('_old_input.answers')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
        $this->get($formUrl)->assertOk()->assertSee('1 jawaban perlu diperiksa')->assertSee('Jawaban wajib diisi.')
            ->assertSee('href="#question-helps"', false)->assertSee('id="question-helps"', false)
            ->assertSee('answer-helps-field-error')->assertSee($comment);
        $draft = $assignment->draft()->firstOrFail();
        $this->assertSame(['comment' => $comment], $draft->answers);
        $this->assertStringNotContainsString($comment, $draft->getRawOriginal('answers'));
        $this->assertSame(1, $assignment->refresh()->revision);
        $this->assertNull($assignment->reviewed_revision);
        $this->get($reviewUrl)->assertRedirect($formUrl);
        $this->post(route('reviewer.submit', $assignment), ['revision' => 1, 'confirm' => 1])->assertConflict();
        $this->assertDatabaseCount('assessment_responses', 0);

        $this->withSession(['_previous.url' => $brandUrl])->post(route('reviewer.prepare-review', $assignment), [
            'revision' => 1, 'answers' => ['helps' => 6, 'comment' => 'Perubahan uji dengan nilai di luar rentang'],
        ])->assertRedirect($formUrl)->assertSessionHasErrors('answers.helps');
        $this->assertSame(1, $assignment->refresh()->revision);
        $this->assertSame(['comment' => $comment], $draft->refresh()->answers);

        $this->post(route('reviewer.prepare-review', $assignment), [
            'revision' => 1, 'answers' => ['helps' => 4, 'comment' => $comment],
        ])->assertRedirect($reviewUrl);
        $this->get($reviewUrl)->assertOk()->assertSee($comment);
        $this->post(route('reviewer.submit', $assignment), ['revision' => 2, 'confirm' => 1])->assertRedirect($formUrl);
        $this->assertDatabaseCount('assessment_responses', 1);
        $this->assertDatabaseCount('assessment_drafts', 0);
    }

    public function test_reviewer_validation_returns_to_the_matching_form_or_responds_with_json(): void
    {
        $scenario = $this->openScenario();
        $issued = $this->issue($scenario)[0];
        $this->assign($scenario, [$issued]);
        $assignment = $issued['account']->assignments()->firstOrFail();
        $formUrl = route('reviewer.assignment', $assignment);
        $reviewUrl = route('reviewer.review', $assignment);
        $brandUrl = route('branding.asset', 'logo');

        $this->post(route('reviewer.login'), $this->loginData($issued))->assertRedirect(route('reviewer.home'));
        $this->withSession(['_previous.url' => $brandUrl])->post(route('reviewer.prepare-review', $assignment), [
            'answers' => 'Format jawaban sintetis yang salah',
        ])->assertRedirect($formUrl)->assertSessionHasErrors(['revision', 'answers'])->assertSessionMissing('_old_input.answers');

        $this->postJson(route('reviewer.prepare-review', $assignment), ['revision' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('answers.helps')->assertHeaderMissing('Location');
        $this->post(route('reviewer.prepare-review', $assignment), ['revision' => 1, 'answers' => ['helps' => 4]])
            ->assertRedirect($reviewUrl);
        $this->withSession(['_previous.url' => $brandUrl])->post(route('reviewer.submit', $assignment), ['revision' => 2])
            ->assertRedirect($reviewUrl)->assertSessionHasErrors('confirm');
        $this->get($reviewUrl)->assertOk()->assertSee('Konfirmasi pengiriman');
        $this->assertSame(2, $assignment->refresh()->reviewed_revision);
        $this->assertDatabaseCount('assessment_responses', 0);
    }

    public function test_reviewer_login_failures_return_to_login_without_flashing_input(): void
    {
        $issued = $this->issue($this->openScenario())[0];
        $brandUrl = route('branding.asset', 'logo');
        $homeUrl = route('reviewer.home');
        $loginUrl = route('reviewer.login');
        $invalidPassword = 'Sandi sintetis yang salah';
        $invalidUsername = 'format-salah';
        $message = 'Nama pengguna atau kata sandi tidak dapat digunakan.';

        $response = $this->withSession(['_previous.url' => $brandUrl])->post($loginUrl, [
            'username' => $issued['account']->username, 'password' => $invalidPassword,
        ])->assertRedirect($homeUrl)->assertSessionHasErrors(['username' => $message])->assertSessionMissing('_old_input');
        $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
        $this->get($homeUrl)->assertOk()->assertSee('Masuk ke Portal')->assertSee($message)
            ->assertDontSee($invalidPassword)->assertDontSee($issued['account']->username);
        $this->assertGuest('reviewer');

        $this->withSession(['_previous.url' => $brandUrl])->post($loginUrl, [
            'username' => $invalidUsername, 'password' => $invalidPassword,
        ])->assertRedirect($homeUrl)->assertSessionHasErrors('username')->assertSessionMissing('_old_input');
        $this->get($homeUrl)->assertOk()->assertSee('Masuk ke Portal')->assertDontSee($invalidUsername)->assertDontSee($invalidPassword);
        $this->assertGuest('reviewer');

        $this->postJson($loginUrl, ['username' => $invalidUsername, 'password' => $invalidPassword])
            ->assertUnprocessable()->assertJsonValidationErrors('username')->assertHeaderMissing('Location');
        $this->postJson($loginUrl, ['username' => $issued['account']->username, 'password' => $invalidPassword])
            ->assertUnprocessable()->assertJsonPath('errors.username.0', $message)->assertHeaderMissing('Location');
        $this->withSession(['_previous.url' => $brandUrl])->post($loginUrl, $this->loginData($issued))->assertRedirect($homeUrl);
        $this->assertAuthenticatedAs($issued['account'], 'reviewer');
    }

    public function test_branding_images_do_not_update_navigation_or_age_validation_errors(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO9+B9sAAAAASUVORK5CYII=');
        Storage::fake('local')->put('branding/test-logo.png', $png);
        ApplicationSetting::create(['logo_path' => 'branding/test-logo.png', 'favicon_path' => 'branding/test-logo.png']);
        $homeUrl = route('reviewer.home');

        $this->get($homeUrl)->assertOk()->assertSessionHas('_previous.url', $homeUrl);
        $response = $this->post(route('reviewer.login'))->assertSessionHasErrors(['username', 'password']);
        $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
        foreach (['logo', 'favicon'] as $asset) {
            $response = $this->get(route('branding.asset', $asset))->assertOk()
                ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertCookieMissing(config('session.cookie'))->assertCookieMissing('XSRF-TOKEN')
                ->assertSessionHas('_previous.url', $homeUrl)->assertSessionHasErrors(['username', 'password']);
            $this->assertSame($png, $response->streamedContent());
        }
        $this->get($homeUrl)->assertOk()->assertSee('portal-error');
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

    public function test_reviewer_error_pages_are_localized_and_status_codes_preserved(): void
    {
        $scenario = $this->openScenario();
        $issued = $this->issue($scenario)[0];
        $this->assign($scenario, [$issued]);
        $assignment = $issued['account']->assignments()->firstOrFail();
        $this->actingAs($issued['account'], 'reviewer')->withSession([ReviewerSession::CREDENTIAL_VERSION => 1]);
        $this->get(route('reviewer.assignment', 999999))->assertNotFound()
            ->assertSee('Halaman tidak ditemukan')->assertSee('Kembali ke portal penilai')->assertDontSee('Not Found');
        $scenario->period->forceFill(['starts_at' => now()->addMinute()])->save();
        $this->get(route('reviewer.assignment', $assignment))->assertStatus(423)
            ->assertSee('Pengisian belum tersedia')->assertSee('Kembali ke portal penilai')->assertDontSee('Oops!');
        $this->postJson(route('reviewer.autosave', $assignment), ['revision' => 0])->assertStatus(423)->assertJsonStructure(['message']);
        Auth::guard('reviewer')->user()->unsetRelation('period');
        $this->get(route('reviewer.home'))->assertOk()->assertSee('Pengisian tidak tersedia');
    }

    public function test_reviewer_rate_limit_has_recovery_and_retry_after_without_credentials(): void
    {
        $issued = $this->issue($this->openScenario())[0];
        $data = ['username' => $issued['account']->username, 'password' => 'Demo salah untuk pengujian'];
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('reviewer.login'), $data)->assertRedirect(route('reviewer.home'));
        }
        $response = $this->post(route('reviewer.login'), $data)->assertStatus(429)
            ->assertSee('Terlalu banyak percobaan')->assertSee('Coba kembali setelah')
            ->assertSee('Kembali ke portal penilai')->assertDontSee($data['username'])->assertDontSee($data['password']);
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->postJson(route('reviewer.login'), $data)->assertStatus(429)->assertJsonStructure(['message']);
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
