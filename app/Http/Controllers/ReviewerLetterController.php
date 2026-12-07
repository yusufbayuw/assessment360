<?php

namespace App\Http\Controllers;

use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\DocumentTemplate;
use App\Models\ReviewerAccount;
use App\Services\Assessment\AssignmentLetters;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\CredentialWorkbook;
use App\Services\Assessment\PdfRenderer;
use App\Services\Assessment\ReviewerCredentials;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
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

            return $this->renderCredentials($entries, $format, $template);
        }, 3);

        return $this->credentialDownload($document, $format, 'surat-penugasan-rahasia');
    }

    public function reset(Request $request, ReviewerAccount $account, ReviewerCredentials $credentials): StreamedResponse
    {
        $actor = $request->user('web');
        Gate::forUser($actor)->authorize('update', $account);
        $data = $request->validate(['format' => ['nullable', 'in:pdf,xlsx']]);
        $format = $data['format'] ?? 'pdf';
        $document = DB::transaction(fn (): string => $this->renderCredentials([$credentials->reset($actor, $account)], $format), 3);

        return $this->credentialDownload($document, $format, 'surat-penugasan-baru');
    }

    public function batch(Request $request, ReviewerCredentials $credentials): StreamedResponse
    {
        $actor = $request->user('web');
        Gate::forUser($actor)->authorize('create', ReviewerAccount::class);
        $data = $request->validate([
            'operation' => ['required', 'in:reset,print'],
            'account_ids' => ['required', 'array', 'min:1', 'max:100'],
            'account_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'format' => ['required', 'in:pdf,xlsx'],
            'request_id' => ['required', 'uuid'],
            'confirmed' => ['exclude_unless:operation,reset', 'required', 'accepted'],
        ]);
        if ($data['operation'] === 'print') {
            if ($data['format'] !== 'pdf') {
                throw ValidationException::withMessages(['format' => 'Cetak ulang surat hanya tersedia dalam PDF.']);
            }
            $document = DB::transaction(function () use ($credentials, $actor, $data): string {
                $accounts = $credentials->batchSelection($actor, $data['account_ids'], 'print');
                $document = $this->letters->render($accounts->map(fn (ReviewerAccount $account): array => ['account' => $account])->all(), null);
                foreach ($accounts as $account) {
                    AuditEntry::record('letter.reprinted', $account, $actor);
                }

                return $document;
            }, 3);

            return $this->pdf->download($document, 'surat-penugasan-cetak-ulang-massal.pdf');
        }

        $document = DB::transaction(fn (): string => $this->renderCredentials(
            $credentials->resetMany($actor, $data['account_ids'], $data['request_id']),
            $data['format'],
        ), 3);

        return $this->credentialDownload($document, $data['format'], 'kredensial-penilai-baru');
    }

    private function renderCredentials(#[\SensitiveParameter] array $entries, string $format, ?DocumentTemplate $template = null): string
    {
        return $format === 'xlsx' ? $this->workbook->render($entries) : $this->letters->render($entries, $template);
    }

    private function credentialDownload(#[\SensitiveParameter] string $document, string $format, string $name): StreamedResponse
    {
        return $format === 'xlsx' ? $this->workbook->download($document, $name.'.xlsx') : $this->pdf->download($document, $name.'.pdf');
    }

    public function print(Request $request, ReviewerAccount $account): StreamedResponse
    {
        $actor = $request->user('web');
        Gate::forUser($actor)->authorize('print', $account);
        $pdf = $this->letters->render([['account' => $account]], null);
        AuditEntry::record('letter.reprinted', $account, $actor);

        return $this->pdf->download($pdf, 'surat-penugasan-cetak-ulang.pdf');
    }
}
