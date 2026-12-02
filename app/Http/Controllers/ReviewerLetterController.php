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
    public function __construct(private AssignmentLetters $letters, private PdfRenderer $pdf) {}

    public function issue(Request $request, ReviewerCredentials $credentials, AssignmentMapping $mapping): StreamedResponse
    {
        $actor = $request->user('web');
        Gate::forUser($actor)->authorize('create', ReviewerAccount::class);
        $data = $request->validate([
            'period_id' => ['required', 'integer', 'exists:assessment_periods,id'],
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

        $pdf = DB::transaction(function () use ($request, $credentials, $mapping, $data, $actor, $period, $template, $expiresAt): string {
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

            return $this->letters->render($entries, $template);
        }, 3);

        return $this->pdf->download($pdf, 'surat-penugasan-rahasia.pdf');
    }

    public function reset(Request $request, ReviewerAccount $account, ReviewerCredentials $credentials): StreamedResponse
    {
        $actor = $request->user('web');
        Gate::forUser($actor)->authorize('update', $account);
        $pdf = DB::transaction(fn (): string => $this->letters->render([$credentials->reset($actor, $account)], null), 3);

        return $this->pdf->download($pdf, 'surat-penugasan-baru.pdf');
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
