<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Pages\Settings;
use App\Models\ApplicationSetting;
use App\Models\DocumentTemplate;
use App\Models\ReviewerAccount;
use App\Models\User;
use App\Services\Assessment\AssignmentLetters;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\PdfRenderer;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerLetterSecrets;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class ConfidentialLetterReprintTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_letter_omits_assessed_employees_even_in_placeholder_and_setting_can_enable_them(): void
    {
        $s = $this->scenario();
        $participant = $s->period->participants()->firstOrFail();
        $name = $participant->identity_snapshot['name'];
        $entry = $this->issue($s);
        app(AssignmentMapping::class)->confirm($s->hr, $s->period->id, [[
            'reviewer_account_id' => $entry['account']->id,
            'period_employee_id' => $participant->id,
            'reviewer_category_id' => $s->category->id,
        ]]);
        $template = DocumentTemplate::create(['name' => 'Synthetic', 'body' => 'Rincian: {{employees}}']);
        $capture = $this->captureHtml();
        $letters = app(AssignmentLetters::class);
        $this->assertFalse(ApplicationSetting::current()->letter_show_assessed_employees);
        $letters->render([$entry], $template);
        $this->assertStringContainsString('<div class="organization">Assessment360</div>', $capture->html);
        $this->assertStringContainsString('Kredensial Akses', $capture->html);
        $this->assertStringContainsString('Daftar pegawai yang dinilai tersedia', $capture->html);
        $this->assertFalse(str_contains($capture->html, $name));
        $this->assertTrue(str_contains($capture->html, $entry['password']));
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(Settings::class)->fillForm(['letter_show_assessed_employees' => true])
            ->call('save')->assertHasNoFormErrors();
        $this->assertTrue(ApplicationSetting::current()->letter_show_assessed_employees);
        $this->assertDatabaseHas('audit_entries', ['event' => 'settings.updated', 'actor_id' => $admin->id]);
        $letters->render([$entry], $template);
        $this->assertStringContainsString('Pegawai yang Dinilai', $capture->html);
        $this->assertStringContainsString(e($name), $capture->html);
        $this->assertStringNotContainsString('Pegawai yang Ditugaskan', $capture->html);
    }

    public function test_confirmed_reprint_keeps_existing_password_and_version_without_plaintext_retention(): void
    {
        Storage::fake('local');
        $s = $this->scenario();
        $entry = $this->issue($s);
        $account = $entry['account'];
        $secret = DB::table('reviewer_letter_secrets')->where('reviewer_account_id', $account->id)->value('ciphertext');
        $this->assertIsString($secret);
        $this->assertFalse(str_contains($secret, $entry['password']));
        $this->assertTrue(Hash::check($entry['password'], $account->fresh()->password));
        $this->assertArrayNotHasKey('password', $account->toArray());
        $this->assertArrayNotHasKey('ciphertext', $account->toArray());
        $capture = $this->captureHtml();
        $this->actingAs($s->hr)->get(IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => [$account->id]], panel: 'admin'))
            ->assertOk()->assertSee('Salinan kredensial tersedia')->assertDontSee($entry['password']);
        $this->postJson(route('admin.letters.batch'), $this->printData($account, false))->assertUnprocessable();
        $this->get(route('admin.letters.print', $account))->assertRedirect(IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => [$account->id]]));
        $this->assertFalse(str_contains($capture->html, $entry['password']));
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        foreach ([$s->hr, $admin] as $actor) {
            $response = $this->actingAs($actor)->post(route('admin.letters.batch'), $this->printData($account))
                ->assertOk()->assertDownload('surat-penugasan-cetak-ulang.pdf');
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertTrue(str_contains($capture->html, $entry['password']));
            $this->assertSame(1, $account->fresh()->credential_version);
            $this->assertTrue(Hash::check($entry['password'], $account->fresh()->password));
            $this->assertDatabaseHas('audit_entries', ['event' => 'letter.credentials_downloaded', 'subject_id' => $account->id, 'actor_id' => $actor->id]);
        }
        foreach ([AdminRole::Analyst, AdminRole::Monitor] as $role) {
            $restricted = User::factory()->create(['role' => $role, 'active' => true]);
            $this->actingAs($restricted)->postJson(route('admin.letters.batch'), $this->printData($account))->assertForbidden();
        }
        $admin->update(['active' => false]);
        $this->actingAs($admin->fresh())->postJson(route('admin.letters.batch'), $this->printData($account))->assertForbidden();
        $admin->update(['active' => true]);
        ApplicationSetting::updateOrCreate(['id' => 1], ['enabled_modules' => ['master']]);
        $this->actingAs($admin->fresh())->postJson(route('admin.letters.batch'), $this->printData($account))->assertForbidden();
        $this->assertFalse(str_contains(json_encode(DB::table('audit_entries')->get()), $entry['password']));
        $this->assertDatabaseCount('report_exports', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_legacy_reset_revoke_and_expiry_lifecycle(): void
    {
        $s = $this->scenario();
        $legacy = ReviewerAccount::create(['assessment_period_id' => $s->period->id, 'username' => 'RV-ABCDEFGH', 'password' => Str::random(32)]);
        $capture = $this->captureHtml();
        $this->actingAs($s->hr)->post(route('admin.letters.batch'), $this->printData($legacy))->assertOk();
        $this->assertStringContainsString('Kata sandi lama tidak tersedia', $capture->html);
        $this->assertDatabaseMissing('reviewer_letter_secrets', ['reviewer_account_id' => $legacy->id]);
        $entry = app(ReviewerCredentials::class)->reset($s->hr, $legacy);
        $this->post(route('admin.letters.batch'), $this->printData($legacy))->assertOk();
        $this->assertTrue(str_contains($capture->html, $entry['password']));
        $this->assertSame(2, $legacy->fresh()->credential_version);
        app(ReviewerCredentials::class)->revoke($s->hr, $legacy);
        $this->assertDatabaseMissing('reviewer_letter_secrets', ['reviewer_account_id' => $legacy->id]);
        $this->post(route('admin.letters.batch'), $this->printData($legacy))->assertOk();
        $this->assertFalse(str_contains($capture->html, $entry['password']));
        $this->assertStringContainsString('Akun tidak aktif atau periode telah berakhir', $capture->html);
        $other = $this->issue($s);
        $this->travelTo($s->period->ends_at);
        $this->post(route('admin.letters.batch'), $this->printData($other['account']))->assertOk();
        $this->assertFalse(str_contains($capture->html, $other['password']));
        $this->assertSame(1, app(ReviewerLetterSecrets::class)->purgeExpired());
        $this->assertDatabaseCount('reviewer_letter_secrets', 0);
    }

    public function test_copy_is_bound_to_account_and_reset_replaces_it(): void
    {
        $s = $this->scenario();
        $first = $this->issue($s);
        $second = $this->issue($s);
        $a = $first['account'];
        $b = $second['account'];
        $copy = DB::table('reviewer_letter_secrets')->where('reviewer_account_id', $a->id)->value('ciphertext');
        DB::table('reviewer_letter_secrets')->where('reviewer_account_id', $b->id)->update(['ciphertext' => $copy]);
        $this->actingAs($s->hr)->postJson(route('admin.letters.batch'), $this->printData($b))->assertUnprocessable();
        $this->assertDatabaseMissing('audit_entries', ['event' => 'letter.credentials_downloaded', 'subject_id' => $b->id]);
        $reset = app(ReviewerCredentials::class)->reset($s->hr, $a);
        DB::table('reviewer_letter_secrets')->where('reviewer_account_id', $a->id)->update(['ciphertext' => $copy]);
        $this->postJson(route('admin.letters.batch'), $this->printData($a))->assertUnprocessable();
        $this->assertTrue(Hash::check($reset['password'], $a->fresh()->password));
        $this->assertSame(2, $a->fresh()->credential_version);
    }

    public function test_zip_contains_one_confidential_letter_per_recipient_and_does_not_rotate_credentials(): void
    {
        Storage::fake('local');
        $s = $this->scenario();
        $entries = [$this->issue($s), $this->issue($s)];
        $ids = array_map(fn (array $entry): int => $entry['account']->id, $entries);
        // Render the real confidential Blade to check that each archive member has only its own credential.
        $this->partialMock(PdfRenderer::class, function ($mock): void {
            $mock->shouldReceive('render')->withAnyArgs()->andReturnUsing(fn (string $template, #[\SensitiveParameter] array $data): string => '%PDF synthetic '.view($template, $data)->render());
        });
        $data = ['operation' => 'print', 'account_ids' => $ids, 'format' => 'zip',
            'request_id' => (string) Str::uuid(), 'confirmed' => 1];
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        foreach ([$s->hr, $admin] as $actor) {
            $this->actingAs($actor, 'web')->get(IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => $ids], panel: 'admin'))
                ->assertOk()->assertSee('Unduh Surat Individual ZIP')->assertDontSee($entries[0]['password']);
            $this->postJson(route('admin.letters.batch'), array_replace($data, ['confirmed' => 0]))->assertUnprocessable();
            $response = $this->post(route('admin.letters.batch'), $data)->assertOk()->assertDownload('surat-penugasan-individual.zip');
            $this->assertSame('application/zip', $response->headers->get('Content-Type'));
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $path = tempnam(sys_get_temp_dir(), 'assessment360-zip-qa-');
            $zip = new \ZipArchive;
            try {
                file_put_contents($path, $response->streamedContent());
                $this->assertTrue($zip->open($path) === true);
                $this->assertSame(2, $zip->numFiles);
                foreach ($entries as $index => $entry) {
                    $name = $zip->getNameIndex($index);
                    $this->assertStringEndsWith('-'.$entry['account']->id.'.pdf', $name);
                    $this->assertStringNotContainsString('/', $name);
                    $pdf = $zip->getFromIndex($index);
                    $this->assertTrue(str_starts_with($pdf, '%PDF'));
                    $this->assertTrue(str_contains($pdf, $entry['password']));
                    $this->assertFalse(str_contains($pdf, $entries[1 - $index]['password']));
                    $this->assertSame(1, $entry['account']->fresh()->credential_version);
                    $this->assertTrue(Hash::check($entry['password'], $entry['account']->fresh()->password));
                    $this->assertDatabaseHas('audit_entries', ['event' => 'letter.credentials_downloaded', 'actor_id' => $actor->id, 'subject_id' => $entry['account']->id]);
                }
                $zip->close();
            } finally {
                unlink($path);
            }
        }
        $this->actingAs($s->hr, 'web')->postJson(route('admin.letters.batch'), array_replace($data, ['account_ids' => [$ids[0]]]))->assertUnprocessable();
        $this->postJson(route('admin.letters.batch'), array_replace($data, ['account_ids' => range(1, 26)]))->assertUnprocessable();
        $this->postJson(route('admin.letters.batch'), array_replace($data, ['operation' => 'reset']))->assertUnprocessable();
        app(ReviewerCredentials::class)->revoke($s->hr, $entries[1]['account']);
        $this->postJson(route('admin.letters.batch'), $data)->assertUnprocessable();
        $this->get(IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => $ids], panel: 'admin'))->assertOk()->assertDontSee('Unduh Surat Individual ZIP');
        foreach ([AdminRole::Analyst, AdminRole::Monitor] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'active' => true]), 'web')->postJson(route('admin.letters.batch'), $data)->assertForbidden();
        }
        $this->assertFalse(str_contains(json_encode(DB::table('audit_entries')->get()), $entries[0]['password']));
        $this->assertDatabaseCount('report_exports', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function scenario(): AssessmentScenario
    {
        $s = new AssessmentScenario;
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        app(PeriodLifecycle::class)->advance($s->period->id);

        return $s;
    }

    private function issue(AssessmentScenario $s): array
    {
        return app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, [
            'type' => 'external_unidentified', 'quantity' => 1,
        ], (string) Str::uuid())[0];
    }

    private function printData(ReviewerAccount $account, bool $confirm = true): array
    {
        return ['operation' => 'print', 'account_ids' => [$account->id], 'format' => 'pdf',
            'request_id' => (string) Str::uuid(), 'confirmed' => $confirm ? '1' : '0'];
    }

    /** Render actual Blade without persisting or printing synthetic credentials. */
    private function captureHtml(): object
    {
        $capture = (object) ['html' => ''];
        $this->partialMock(PdfRenderer::class, function ($mock) use ($capture): void {
            $mock->shouldReceive('render')->withAnyArgs()->andReturnUsing(function (string $template, #[\SensitiveParameter] array $data) use ($capture): string {
                $capture->html = view($template, $data)->render();

                return '%PDF synthetic';
            });
        });

        return $capture;
    }
}
