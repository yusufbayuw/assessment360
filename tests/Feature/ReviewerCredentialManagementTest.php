<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Resources\Pages\ListReviewerAccounts;
use App\Models\ApplicationSetting;
use App\Models\ReviewerAccount;
use App\Models\User;
use App\Services\Assessment\AssignmentLetters;
use App\Services\Assessment\CredentialWorkbook;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReportCatalog;
use App\Services\Assessment\ReportDelivery;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\Workbook;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class ReviewerCredentialManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_roster_contains_even_unassigned_accounts_but_is_limited_to_recipient_administrators(): void
    {
        Storage::fake('local');
        $s = $this->scenario();
        $entry = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, [
            'type' => 'external_named', 'recipient_name' => 'Penerima QA', 'quantity' => 1,
        ], (string) Str::uuid())[0];
        $catalog = app(ReportCatalog::class);
        $params = ['period_id' => $s->period->id];
        $rows = iterator_to_array($catalog->records($s->hr, 'reviewer_accounts', $params));
        $this->assertCount(1, $rows);
        $this->assertSame($entry['account']->username, $rows[0][0]);
        $this->assertSame('Penerima QA', $rows[0][1]);
        $this->assertSame(0, $rows[0][3]);
        $this->assertFalse(str_contains(json_encode($rows), $entry['password']));
        $this->assertFalse(str_contains(json_encode($rows), $entry['account']->password));

        $delivery = app(ReportDelivery::class);
        $export = $delivery->request($s->hr, 'reviewer_accounts', 'xlsx', $params);
        $delivery->generate($export->id);
        $export->refresh();
        $this->assertTrue($export->ready());
        $file = Storage::disk('local')->path($export->path());
        $data = app(Workbook::class)->read($file, $catalog->headers('reviewer_accounts'));
        $this->assertSame('Penerima QA', $data[0]['penerima']);
        $this->assertSame('0', $data[0]['jumlah penugasan']);
        $this->actingAs($s->hr)->get(route('admin.report-download', $export))->assertOk();

        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->assertTrue($catalog->available($admin, 'reviewer_accounts'));
        $this->assertSame($rows, iterator_to_array($catalog->records($admin, 'reviewer_accounts', $params)));
        $adminExport = $delivery->request($admin, 'reviewer_accounts', 'xlsx', $params);
        $delivery->generate($adminExport->id);
        $this->assertTrue($adminExport->fresh()->ready());
        $this->actingAs($admin)->get(route('admin.report-download', $adminExport))->assertOk();
        $this->actingAs($admin)->get(route('admin.report-download', $export))->assertForbidden();
        $s->hr->update(['role' => AdminRole::Analyst]);
        $this->actingAs($s->hr->fresh())->get(route('admin.report-download', $export))->assertForbidden();
    }

    public static function recipientAdministrators(): array
    {
        return [
            'SDM' => [AdminRole::HumanResources],
            'Super Admin' => [AdminRole::SuperAdministrator],
        ];
    }

    #[DataProvider('recipientAdministrators')]
    public function test_new_credentials_xlsx_is_a_literal_valid_workbook_and_is_not_retained(AdminRole $role): void
    {
        Storage::fake('local');
        $s = $this->scenario();
        $s->hr->update(['role' => $role]);
        $data = [
            'period_id' => $s->period->id, 'type' => 'external_named',
            'recipient_name' => '=2+2 & <QA>', 'quantity' => 1, 'request_id' => (string) Str::uuid(),
            'format' => 'xlsx',
        ];
        $response = $this->actingAs($s->hr)->post(route('admin.letters.issue'), $data)
            ->assertOk()->assertDownload('surat-penugasan-rahasia.xlsx')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $rows = $this->rows($response->streamedContent(), literalXml: true);
        $account = ReviewerAccount::firstOrFail();
        $this->assertSame($account->username, $rows[0]['nama pengguna']);
        $this->assertSame('=2+2 & <QA>', $rows[0]['penerima']);
        $this->assertTrue(Hash::check($rows[0]['kata sandi baru'], $account->password));
        $this->assertFalse(str_contains(json_encode(DB::table('audit_entries')->get()), $rows[0]['kata sandi baru']));
        $this->assertDatabaseCount('report_exports', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->postJson(route('admin.letters.issue'), $data)->assertUnprocessable();
        $this->assertDatabaseCount('reviewer_accounts', 1);
    }

    #[DataProvider('recipientAdministrators')]
    public function test_batch_rotation_is_confirmed_atomic_and_idempotent_and_print_does_not_rotate(AdminRole $role): void
    {
        $s = $this->scenario();
        $s->hr->update(['role' => $role]);
        $entries = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, ['type' => 'external_unidentified', 'quantity' => 3], (string) Str::uuid());
        $ids = array_map(fn (array $entry): int => $entry['account']->id, $entries);
        $data = ['operation' => 'reset', 'account_ids' => array_slice($ids, 0, 2), 'format' => 'xlsx', 'request_id' => (string) Str::uuid()];
        foreach ([AdminRole::Analyst, AdminRole::Monitor] as $restrictedRole) {
            $restricted = User::factory()->create(['role' => $restrictedRole, 'active' => true]);
            $this->actingAs($restricted)->postJson(route('admin.letters.batch'), $data + ['confirmed' => '1'])->assertForbidden();
        }
        $this->actingAs($s->hr)->postJson(route('admin.letters.batch'), $data)->assertUnprocessable();
        $this->assertSame([1, 1, 1], ReviewerAccount::orderBy('id')->pluck('credential_version')->all());
        $this->get(IssueReviewerAccounts::getUrl(['operation' => 'reset', 'account_ids' => $data['account_ids']], panel: 'admin'))
            ->assertOk()->assertSee('Konfirmasi Reset Kata Sandi Massal')->assertSee('Format Unduhan Rahasia');
        $response = $this->post(route('admin.letters.batch'), $data + ['confirmed' => '1'])->assertOk()->assertDownload('kredensial-penilai-baru.xlsx');
        $rows = $this->rows($response->streamedContent());
        $this->assertCount(2, $rows);
        foreach ($rows as $index => $row) {
            $account = $entries[$index]['account']->fresh();
            $this->assertSame(2, $account->credential_version);
            $this->assertTrue(Hash::check($row['kata sandi baru'], $account->password));
            $this->assertFalse(Hash::check($entries[$index]['password'], $account->password));
        }
        $this->postJson(route('admin.letters.batch'), $data + ['confirmed' => '1'])->assertUnprocessable();
        $this->assertSame([2, 2, 1], ReviewerAccount::orderBy('id')->pluck('credential_version')->all());

        $this->mock(AssignmentLetters::class, function ($mock): void {
            $mock->shouldReceive('render')->once()->withArgs(fn (array $entries, $template): bool => count($entries) === 2
                && collect($entries)->every(fn (array $entry): bool => is_string($entry['password'] ?? null) && Hash::check($entry['password'], $entry['account']->password))
                && $template === null)->andReturn('%PDF synthetic print');
        });
        app('router')->getRoutes()->getByName('admin.letters.batch')->flushController();
        $this->post(route('admin.letters.batch'), [
            'operation' => 'print', 'account_ids' => array_slice($ids, 0, 2), 'format' => 'pdf', 'request_id' => (string) Str::uuid(), 'confirmed' => '1',
        ])->assertOk()->assertDownload('surat-penugasan-cetak-ulang-massal.pdf');
        $this->assertSame([2, 2, 1], ReviewerAccount::orderBy('id')->pluck('credential_version')->all());

        app(ReviewerCredentials::class)->revoke($s->hr, $entries[2]['account']);
        $invalid = array_replace($data, ['account_ids' => [$ids[0], $ids[2]], 'request_id' => (string) Str::uuid(), 'confirmed' => '1']);
        $this->postJson(route('admin.letters.batch'), $invalid)->assertUnprocessable();
        $this->assertSame(2, $entries[0]['account']->fresh()->credential_version);
    }

    public function test_failed_render_rolls_back_all_rotation_and_request_token(): void
    {
        $s = $this->scenario();
        $entries = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, ['type' => 'external_unidentified', 'quantity' => 2], (string) Str::uuid());
        $encryptedCopies = DB::table('reviewer_letter_secrets')->orderBy('reviewer_account_id')->pluck('ciphertext')->all();
        $id = (string) Str::uuid();
        $this->mock(CredentialWorkbook::class, fn ($mock) => $mock->shouldReceive('render')->once()->andThrow(new \RuntimeException('Synthetic rendering failure')));
        $this->actingAs($s->hr)->postJson(route('admin.letters.batch'), [
            'operation' => 'reset', 'account_ids' => array_map(fn ($entry) => $entry['account']->id, $entries),
            'format' => 'xlsx', 'request_id' => $id, 'confirmed' => '1',
        ])->assertServerError();
        $this->assertSame([1, 1], ReviewerAccount::orderBy('id')->pluck('credential_version')->all());
        $this->assertDatabaseMissing('reviewer_issuances', ['id' => $id]);
        $this->assertTrue($encryptedCopies === DB::table('reviewer_letter_secrets')->orderBy('reviewer_account_id')->pluck('ciphertext')->all());
        $this->assertDatabaseMissing('audit_entries', ['event' => 'reviewer.password_reset']);
    }

    #[DataProvider('recipientAdministrators')]
    public function test_native_bulk_action_redirects_to_confirmation_without_rotating_accounts(AdminRole $role): void
    {
        $s = $this->scenario();
        $s->hr->update(['role' => $role]);
        $entries = app(ReviewerCredentials::class)->issue($s->hr, $s->period->id, ['type' => 'external_unidentified', 'quantity' => 2], (string) Str::uuid());
        $ids = array_map(fn ($entry) => $entry['account']->id, $entries);
        $this->actingAs($s->hr, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListReviewerAccounts::class)
            ->selectTableRecords($ids)
            ->callAction(TestAction::make('resetSelected')->table()->bulk())
            ->assertHasNoActionErrors()
            ->assertRedirect(IssueReviewerAccounts::getUrl(['operation' => 'reset', 'account_ids' => $ids]));
        $this->assertSame([1, 1], ReviewerAccount::orderBy('id')->pluck('credential_version')->all());
    }

    public function test_super_admin_recipient_access_still_requires_active_user_and_enabled_modules(): void
    {
        $s = $this->scenario();
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $data = ['period_id' => $s->period->id, 'type' => 'external_unidentified', 'quantity' => 1, 'request_id' => (string) Str::uuid()];

        $this->actingAs($admin)->post(route('admin.letters.issue'), $data)
            ->assertOk()->assertDownload('surat-penugasan-rahasia.pdf');
        $account = ReviewerAccount::firstOrFail();
        $admin->update(['active' => false]);
        $this->actingAs($admin->fresh())->get(route('admin.letters.print', $account))->assertForbidden();
        $admin->update(['active' => true]);
        ApplicationSetting::updateOrCreate(['id' => 1], ['enabled_modules' => ['master']]);
        $this->actingAs($admin->fresh())->get(route('admin.letters.print', $account))->assertForbidden();
        $this->postJson(route('admin.letters.reset', $account))->assertForbidden();
        $this->assertFalse(app(ReportCatalog::class)->available($admin->fresh(), 'reviewer_accounts'));
        $this->assertSame(1, $account->fresh()->credential_version);
    }

    private function scenario(): AssessmentScenario
    {
        $s = new AssessmentScenario;
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        app(PeriodLifecycle::class)->advance($s->period->id);

        return $s;
    }

    /** Read synthetic download via independent ZIP and OpenSpout readers, with no durable fixture. */
    private function rows(#[\SensitiveParameter] string $bytes, bool $literalXml = false): array
    {
        $file = tmpfile();
        try {
            fwrite($file, $bytes);
            $path = stream_get_meta_data($file)['uri'];
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path, \ZipArchive::CHECKCONS));
            try {
                $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
                $this->assertFalse(str_contains($xml, '<f>'));
                $this->assertFalse(str_contains($xml, 'externalLink'));
                if ($literalXml) {
                    $sheet = simplexml_load_string($xml);
                    $sheet->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                    $rows = [];
                    foreach ($sheet->xpath('//s:sheetData/s:row') as $row) {
                        $cells = [];
                        foreach ($row->c as $cell) {
                            $this->assertSame('inlineStr', (string) $cell['t']);
                            $cells[] = (string) $cell->is->t;
                        }
                        $rows[] = $cells;
                    }
                    $headers = array_map('strtolower', array_shift($rows));

                    return array_map(fn (array $row): array => array_combine($headers, $row), $rows);
                }
            } finally {
                $zip->close();
            }

            return app(Workbook::class)->read($path, ['Nama Pengguna', 'Kata Sandi Baru', 'Penerima', 'Periode', 'Batas Akses', 'URL Portal']);
        } finally {
            fclose($file);
        }
    }
}
