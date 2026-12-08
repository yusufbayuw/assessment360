<?php

namespace App\Http\Controllers;

use App\Filament\Pages\IssueReviewerAccounts;
use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\DocumentTemplate;
use App\Models\ReviewerAccount;
use App\Models\User;
use App\Services\Assessment\AssignmentLetters;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\CredentialWorkbook;
use App\Services\Assessment\PdfRenderer;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerLetterSecrets;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReviewerLetterController
{
    public function __construct(private AssignmentLetters $letters, private PdfRenderer $pdf, private CredentialWorkbook $workbook) {}

    public function issue(Request $request, ReviewerCredentials $credentials, AssignmentMapping $mapping): StreamedResponse
    {
        $actor = $request->user('web');
        Gate::forUser($actor)->authorize('create', ReviewerAccount::class);
        $data = $request->validate([
            'period_id' => ['required', 'integer', 'exists:assessment_periods,id'],
            'format' => ['nullable', 'in:pdf,xlsx'],
            'request_id' => ['required', 'uuid'],
            'expires_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'template_id' => ['nullable', 'integer', 'exists:document_templates,id'],
            'participant_ids' => ['nullable', 'array', 'max:100'],
            'participant_ids.*' => ['integer', 'distinct', 'min:1'],
            'category_id' => ['required_with:participant_ids', 'nullable', 'integer', 'min:1'],
        ]);
        $period = AssessmentPeriod::findOrFail($data['period_id']);
        $template = DocumentTemplate::find($data['template_id'] ?? null);
        $expiresAt = isset($data['expires_at'])
            ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['expires_at'], ApplicationSetting::current()->timezone)->utc()->toDateTimeString()
            : null;
        if (count($data['participant_ids'] ?? []) * (int) $request->input('quantity') > 1000) {
            throw ValidationException::withMessages(['participant_ids' => 'Maksimal 1.000 penugasan per penerbitan.']);
        }

        $format = $data['format'] ?? 'pdf';
        $document = DB::transaction(function () use ($request, $credentials, $mapping, $data, $actor, $period, $template, $expiresAt, $format): string {
            $entries = $credentials->issue($actor, $period->id, [...$request->only(['type', 'quantity', 'employee_id', 'recipient_name']), 'expires_at' => $expiresAt], $data['request_id']);
            $rows = [];
            foreach ($entries as $entry) {
                foreach ($data['participant_ids'] ?? [] as $participantId) {
                    $rows[] = [
                        'reviewer_account_id' => $entry['account']->id,
                        'period_employee_id' => $participantId,
                        'reviewer_category_id' => $data['category_id'],
                    ];
                }
            }
            if ($rows !== []) {
                Gate::forUser($actor)->authorize('create', AssessmentAssignment::class);
                $mapping->confirm($actor, $period->id, $rows);
            }

            return $this->renderCredentials($entries, $format, $actor, 'issue', $template);
        }, 3);

        return $this->credentialDownload($document, $format, 'surat-penugasan-rahasia');
    }

    public function issueInternalMany(Request $request, ReviewerCredentials $credentials): StreamedResponse
    {
        $actor = $request->user('web');
        Gate::forUser($actor)->authorize('create', ReviewerAccount::class);
        $data = $request->validate([
            'period_id' => ['required', 'integer', 'exists:assessment_periods,id'],
            'employee_ids' => ['required', 'array', 'min:1', 'max:100'],
            'employee_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'request_id' => ['required', 'uuid'],
            'format' => ['required', 'in:pdf,xlsx'],
            'confirmed' => ['required', 'accepted'],
            'expires_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ]);
        $expiresAt = isset($data['expires_at'])
            ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['expires_at'], ApplicationSetting::current()->timezone)->utc()->toDateTimeString()
            : null;
        $document = DB::transaction(fn (): string => $this->renderCredentials(
            $credentials->issueInternalMany($actor, $data['period_id'], $data['employee_ids'], $expiresAt, $data['request_id']),
            $data['format'], $actor, 'internal_bulk',
        ), 3);

        return $this->credentialDownload($document, $data['format'], 'kredensial-internal-massal');
    }

    public function reset(Request $request, ReviewerAccount $account, ReviewerCredentials $credentials): StreamedResponse
    {
        $actor = $request->user('web');
        Gate::forUser($actor)->authorize('update', $account);
        $data = $request->validate(['format' => ['nullable', 'in:pdf,xlsx']]);
        $format = $data['format'] ?? 'pdf';
        $document = DB::transaction(fn (): string => $this->renderCredentials([$credentials->reset($actor, $account)], $format, $actor, 'reset'), 3);

        return $this->credentialDownload($document, $format, 'surat-penugasan-baru');
    }

    public function batch(Request $request, ReviewerCredentials $credentials): StreamedResponse|Response
    {
        $actor = $request->user('web');
        Gate::forUser($actor)->authorize('create', ReviewerAccount::class);
        $data = $request->validate([
            'operation' => ['required', 'in:reset,print'],
            'account_ids' => ['required', 'array', 'min:1', 'max:100'],
            'account_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'format' => ['required', 'in:pdf,xlsx,view,zip'],
            'request_id' => ['required', 'uuid'],
            'confirmed' => ['required', 'accepted'],
        ]);
        if ($data['format'] === 'zip' && ($data['operation'] !== 'print' || count($data['account_ids']) < 2 || count($data['account_ids']) > AssignmentLetters::ZIP_MAX_ACCOUNTS)) {
            throw ValidationException::withMessages(['format' => 'ZIP hanya tersedia untuk cetak ulang 2–25 akun.']);
        }
        if ($data['operation'] === 'print') {
            if ($data['format'] === 'view' && count($data['account_ids']) !== 1) {
                throw ValidationException::withMessages(['format' => 'Lihat kredensial hanya untuk satu akun. Gunakan Excel untuk beberapa akun.']);
            }
            $viewNonce = bin2hex(random_bytes(16));
            $document = DB::transaction(function () use ($credentials, $actor, $data, $viewNonce): string {
                $accounts = $credentials->batchSelection($actor, $data['account_ids'], 'print');
                // Match issuance/reset lock order; do not reprint a stale password during rotation.
                $period = AssessmentPeriod::lockForUpdate()->findOrFail($accounts->first()->assessment_period_id);
                $accounts = $credentials->batchSelection($actor, $data['account_ids'], 'print', lock: true);
                abort_unless($accounts->first()->assessment_period_id === $period->id, 409);
                $secrets = app(ReviewerLetterSecrets::class);
                $entries = $accounts->map(function (ReviewerAccount $account) use ($actor, $secrets, $period): array {
                    $account->setRelation('period', $period);
                    $password = $secrets->recover($actor, $account);

                    return [
                        'account' => $account,
                        'password' => $password,
                        'credential_note' => $password !== null ? null : ($secrets->eligible($account)
                            ? 'Kata sandi lama tidak tersedia. Hubungi SDM untuk pengaturan ulang.'
                            : 'Akun tidak aktif atau periode telah berakhir.'),
                    ];
                })->all();
                if ($data['format'] === 'view') {
                    $entry = $entries[0];
                    if ($entry['password'] !== null) {
                        AuditEntry::record('letter.credentials_viewed', $entry['account'], $actor, [
                            'credential_version' => $entry['account']->credential_version,
                        ]);
                    }

                    return view('documents.credential-access', [
                        'entry' => $entry,
                        'viewNonce' => $viewNonce,
                        'portal' => rtrim(config('app.url'), '/').'/',
                        'backUrl' => IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => [$entry['account']->id]]),
                        'resetUrl' => $secrets->eligible($entry['account']) ? IssueReviewerAccounts::getUrl(['account' => $entry['account']->id]) : null,
                    ])->render();
                }
                $document = $this->renderCredentials($entries, $data['format'], $actor, 'reprint');
                foreach ($entries as $entry) {
                    AuditEntry::record('letter.reprinted', $entry['account'], $actor, ['with_password' => $entry['password'] !== null, 'format' => $data['format']]);
                }

                return $document;
            }, 3);

            if ($data['format'] === 'view') {
                return response($document, 200, [
                    'Cache-Control' => 'private, no-store, max-age=0',
                    'Pragma' => 'no-cache',
                    'Referrer-Policy' => 'no-referrer',
                    'X-Content-Type-Options' => 'nosniff',
                    'X-Frame-Options' => 'DENY',
                    'X-Robots-Tag' => 'noindex, nofollow',
                    'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-{$viewNonce}'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'",
                ]);
            }
            if ($data['format'] === 'zip') {
                return $this->credentialDownload($document, 'zip', 'surat-penugasan-individual');
            }
            if ($data['format'] === 'xlsx') {
                return $this->credentialDownload($document, 'xlsx', 'kredensial-penilai-cetak-ulang');
            }

            return $this->pdf->download($document, count($data['account_ids']) === 1 ? 'surat-penugasan-cetak-ulang.pdf' : 'surat-penugasan-cetak-ulang-massal.pdf');
        }

        if ($data['format'] === 'view') {
            throw ValidationException::withMessages(['format' => 'Reset memerlukan unduhan PDF atau Excel.']);
        }
        $document = DB::transaction(fn (): string => $this->renderCredentials(
            $credentials->resetMany($actor, $data['account_ids'], $data['request_id']),
            $data['format'], $actor, 'batch_reset',
        ), 3);

        return $this->credentialDownload($document, $data['format'], 'kredensial-penilai-baru');
    }

    private function renderCredentials(#[\SensitiveParameter] array $entries, string $format, User $actor, string $source, ?DocumentTemplate $template = null): string
    {
        $document = match ($format) {
            'xlsx' => $this->workbook->render($entries, reprint: $source === 'reprint'),
            'zip' => $this->letters->renderZip($entries),
            default => $this->letters->render($entries, $template),
        };
        foreach ($entries as $entry) {
            if (isset($entry['password'])) {
                AuditEntry::record('letter.credentials_downloaded', $entry['account'], $actor, [
                    'source' => $source, 'format' => $format,
                    'credential_version' => $entry['account']->credential_version,
                ]);
            }
        }

        return $document;
    }

    private function credentialDownload(#[\SensitiveParameter] string $document, string $format, string $name): StreamedResponse
    {
        if ($format === 'zip') {
            return response()->streamDownload(static function () use ($document): void {
                echo $document;
            }, $name.'.zip', [
                'Content-Type' => 'application/zip',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy' => 'no-referrer',
            ]);
        }

        return $format === 'xlsx' ? $this->workbook->download($document, $name.'.xlsx') : $this->pdf->download($document, $name.'.pdf');
    }

    public function print(Request $request, ReviewerAccount $account): RedirectResponse
    {
        Gate::forUser($request->user('web'))->authorize('print', $account);

        // Old bookmarks must lead to the same confirmed confidential workflow.
        // Never release a password from a GET request.
        return redirect(IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => [$account->id]]));
    }
}
