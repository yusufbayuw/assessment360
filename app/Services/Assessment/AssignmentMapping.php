<?php

namespace App\Services\Assessment;

use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\InstrumentVersion;
use App\Models\ReviewerAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AssignmentMapping
{
    public function preview(User $actor, int $periodId, array $rows): array
    {
        Gate::forUser($actor)->authorize('create', AssessmentAssignment::class);
        $period = AssessmentPeriod::findOrFail($periodId);

        return $this->prepare($actor, $period, $rows);
    }

    /** Only the employee's own usable internal account may receive a self assignment. */
    public function previewSelf(User $actor, int $periodId): array
    {
        Gate::forUser($actor)->authorize('create', AssessmentAssignment::class);
        $period = AssessmentPeriod::findOrFail($periodId);
        $this->require(in_array($period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && now() < $period->ends_at, 'Periode belum siap atau sudah berakhir.');
        $accounts = ReviewerAccount::where('assessment_period_id', $period->id)
            ->whereHas('recipient', fn ($recipient) => $recipient->whereNotNull('employee_id'))
            ->with('recipient:id,reviewer_account_id,employee_id')->get(['id', 'assessment_period_id', 'revoked_at', 'expires_at'])
            ->each(fn (ReviewerAccount $account) => $account->setRelation('period', $period))
            ->keyBy(fn (ReviewerAccount $account) => $account->recipient->employee_id);
        $existing = AssessmentAssignment::where('assessment_period_id', $period->id)
            ->get(['reviewer_account_id', 'period_employee_id', 'reviewer_category_id', 'status'])
            ->keyBy(fn (AssessmentAssignment $assignment): string => $assignment->reviewer_account_id.':'.$assignment->period_employee_id);
        $rules = $period->instrumentRules()->get()->keyBy(fn ($rule): string => $rule->position_id.':'.$rule->reviewer_category_id);
        $rows = [];
        $missing = $inactive = $already = $remaining = $notConfigured = 0;
        foreach ($period->participants()->lazyById(250) as $participant) {
            $categories = $participant->scoringConfiguration($period)['categories'];
            $selfId = null;
            foreach ($categories as $id => $category) {
                if ($category['is_self'] && ($category['instrument_version_id'] ?? ($participant->frozen_configuration === null
                    ? $rules->get($participant->position_id.':'.$id)?->instrument_version_id : null)) !== null) {
                    $selfId = $id;
                    break;
                }
            }
            if ($selfId === null) {
                $notConfigured++;

                continue;
            }
            $account = $accounts->get($participant->employee_id);
            if ($account === null) {
                $missing++;

                continue;
            }
            $previous = $existing->get($account->id.':'.$participant->id);
            if ($previous !== null) {
                $this->require((int) $previous->reviewer_category_id === (int) $selfId, 'Penugasan diri menggunakan kategori yang berbeda. Periksa Kelola Penugasan.');
            }
            if ($previous?->status === AssignmentStatus::Completed) {
                $already++;

                continue;
            }
            if (! $account->usable()) {
                $inactive++;

                continue;
            }
            if ($previous !== null) {
                $already++;

                continue;
            }
            if (count($rows) >= 1000) {
                $remaining++;

                continue;
            }
            $rows[] = ['reviewer_account_id' => $account->id, 'period_employee_id' => $participant->id, 'reviewer_category_id' => (int) $selfId];
        }

        return [
            'preview' => $rows === [] ? [] : $this->prepare($actor, $period, $rows),
            'missing' => $missing, 'inactive' => $inactive, 'already' => $already, 'remaining' => $remaining, 'not_configured' => $notConfigured,
        ];
    }

    public function confirm(User $actor, int $periodId, array $rows): int
    {
        Gate::forUser($actor)->authorize('create', AssessmentAssignment::class);

        return DB::transaction(function () use ($actor, $periodId, $rows): int {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            $this->lockReviewers($period, array_column($rows, 'reviewer_account_id'));
            $plan = $this->prepare($actor, $period, $rows);
            $created = 0;
            foreach ($plan as $item) {
                if ($item['existing']) {
                    continue;
                }
                $assignment = AssessmentAssignment::create($item['attributes']);
                AuditEntry::record('assignment.created', $assignment, $actor, ['period_id' => $period->id]);
                $this->auditException($actor, $assignment, $item);
                $created++;
            }

            return $created;
        }, 3);
    }

    public const array CORRECTION_REASONS = [
        'mistake' => 'Kesalahan mapping',
        'replacement' => 'Penggantian penilai',
        'scope' => 'Perubahan kebutuhan penugasan',
        'technical' => 'Gangguan teknis',
    ];

    /**
     * Replace with a NEW assignment ID; an open browser cannot submit answers
     * from the old instrument to the new assignment. Never read draft answers.
     * A completed assignment is immutable and has no reviewer-to-response link.
     */
    public function correct(User $actor, int $assignmentId, int $expectedRevision, string $reason, ?array $replacement = null): ?AssessmentAssignment
    {
        Gate::forUser($actor)->authorize('create', AssessmentAssignment::class);
        Validator::make(['reason' => $reason, 'revision' => $expectedRevision], [
            'reason' => ['required', Rule::in(array_keys(self::CORRECTION_REASONS))],
            'revision' => ['required', 'integer', 'min:0'],
        ])->validate();

        // Read the immutable period identity outside the transaction so MariaDB
        // cannot establish a stale consistent-read snapshot before the period lock.
        $initial = AssessmentAssignment::findOrFail($assignmentId);

        return DB::transaction(function () use ($actor, $assignmentId, $expectedRevision, $reason, $replacement, $initial): ?AssessmentAssignment {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($initial->assessment_period_id);
            Gate::forUser($actor)->authorize('create', AssessmentAssignment::class);
            $this->require(in_array($period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && now() < $period->ends_at,
                'Koreksi hanya dapat dilakukan pada periode terjadwal atau dibuka yang belum berakhir.');
            $reviewerIds = [$initial->reviewer_account_id];
            if ($replacement !== null && isset($replacement['reviewer_account_id'])) {
                $reviewerIds[] = $replacement['reviewer_account_id'];
            }
            $this->lockReviewers($period, $reviewerIds);
            $assignment = AssessmentAssignment::where('assessment_period_id', $period->id)->lockForUpdate()->findOrFail($assignmentId);
            $this->require($assignment->status !== AssignmentStatus::Completed, 'Penilaian terkirim tidak dapat diubah atau dihapus.');
            $this->require($assignment->revision === $expectedRevision, 'Penugasan telah berubah. Muat ulang sebelum melakukan koreksi.');
            $before = $assignment->only(['reviewer_account_id', 'period_employee_id', 'reviewer_category_id', 'instrument_version_id']);
            $hadDraft = $assignment->draft()->exists();
            if ($replacement !== null) {
                $this->require(collect(['reviewer_account_id', 'period_employee_id', 'reviewer_category_id'])->contains(
                    fn (string $field): bool => (int) ($replacement[$field] ?? 0) !== (int) $before[$field]), 'Tidak ada perubahan penugasan.');
            }
            $assignment->delete(); // FK removes only the unsubmitted encrypted draft.
            $newAssignment = null;
            if ($replacement !== null) {
                $plan = $this->prepare($actor, $period, [$replacement]);
                $this->require(! $plan[0]['existing'], 'Penugasan pengganti sudah ada. Hapus penugasan lama saja jika memang diperlukan.');
                $newAssignment = AssessmentAssignment::create($plan[0]['attributes']);
                $this->auditException($actor, $newAssignment, $plan[0]);
            }
            AuditEntry::record($replacement === null ? 'assignment.cancelled' : 'assignment.replaced', $assignment, $actor, [
                'period_id' => $period->id, ...$before, 'reason_code' => $reason, 'draft_discarded' => $hadDraft,
                'replacement_id' => $newAssignment?->id,
            ]);
            if ($newAssignment !== null) {
                AuditEntry::record('assignment.created', $newAssignment, $actor, ['period_id' => $period->id, 'replaces_assignment_id' => $assignment->id]);
            }

            return $newAssignment;
        }, 3);
    }

    private function lockReviewers(AssessmentPeriod $period, array $reviewers): void
    {
        ReviewerAccount::where('assessment_period_id', $period->id)->whereKey($reviewers)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    private function prepare(User $actor, AssessmentPeriod $period, array $rows): array
    {
        $this->require(in_array($period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && now() < $period->ends_at, 'Periode belum siap atau sudah berakhir.');
        $rows = Validator::make(['rows' => $rows], [
            'rows' => ['required', 'array', 'min:1', 'max:1000'],
            'rows.*.reviewer_account_id' => ['required', 'integer', 'min:1'],
            'rows.*.period_employee_id' => ['required', 'integer', 'min:1'],
            'rows.*.reviewer_category_id' => ['required', 'integer', 'min:1'],
            'rows.*.exception_reason' => ['nullable', 'string', 'max:500'],
        ])->validate()['rows'];
        $reviewers = ReviewerAccount::where('assessment_period_id', $period->id)
            ->whereKey(array_column($rows, 'reviewer_account_id'))->with('recipient')->get()->each(fn (ReviewerAccount $account) => $account->setRelation('period', $period))->keyBy('id');
        $participants = $period->participants()->whereKey(array_column($rows, 'period_employee_id'))->get()->keyBy('id');
        $rules = $period->instrumentRules()->with('version')->get()->keyBy(fn ($rule): string => $rule->position_id.':'.$rule->reviewer_category_id);
        $existing = AssessmentAssignment::where('assessment_period_id', $period->id)
            ->whereIn('reviewer_account_id', $reviewers->keys())->whereIn('period_employee_id', $participants->keys())
            ->get(['reviewer_account_id', 'period_employee_id', 'reviewer_category_id'])
            ->keyBy(fn (AssessmentAssignment $assignment): string => $assignment->reviewer_account_id.':'.$assignment->period_employee_id);

        $versionIds = $participants->flatMap(fn ($participant): array => array_filter(array_column($participant->scoringConfiguration($period)['categories'], 'instrument_version_id')))->unique()->values()->all();
        $versions = InstrumentVersion::whereKey($versionIds)->get()->keyBy('id');
        $reviewerPeople = $period->participants()->whereIn('employee_id', $reviewers->map(fn (ReviewerAccount $account) => $account->recipient?->employee_id)->filter()->unique())->get()->keyBy('employee_id');
        // Include all existing assignments, not just accounts in the submitted batch.
        // Confirmation and corrections serialize on the existing period lock.
        $counts = AssessmentAssignment::where('assessment_period_id', $period->id)
            ->whereIn('period_employee_id', $participants->keys())
            ->selectRaw('period_employee_id, reviewer_category_id, count(*) as total')
            ->groupBy('period_employee_id', 'reviewer_category_id')->get()
            ->mapWithKeys(fn ($count): array => [$count->period_employee_id.':'.$count->reviewer_category_id => (int) $count->total])->all();
        $plan = [];
        foreach ($rows as $row) {
            $reviewer = $reviewers->get($row['reviewer_account_id']);
            $participant = $participants->get($row['period_employee_id']);
            $category = $participant?->scoringConfiguration($period)['categories'][$row['reviewer_category_id']] ?? null;
            $this->require($reviewer !== null && $reviewer->usable() && $participant !== null && $category !== null, 'Penilai, pegawai atau kategori tidak sesuai dengan periode.');
            $isSelf = $reviewer->recipient?->employee_id === $participant->employee_id;
            $this->require($isSelf === $category['is_self'], 'Penilaian diri memerlukan akun internal milik pegawai dan kategori penilaian diri.');
            $version = $participant->frozen_configuration === null
                ? $rules->get($participant->position_id.':'.$row['reviewer_category_id'])?->version
                : $versions->get($category['instrument_version_id'] ?? 0);
            $this->require($version?->frozen_at !== null, 'Tidak ada versi instrumen beku untuk peserta dan kategori tersebut.');

            $key = $reviewer->id.':'.$participant->id;
            $previous = $existing->get($key)?->reviewer_category_id ?? $plan[$key]['attributes']['reviewer_category_id'] ?? null;
            $this->require($previous === null || (int) $previous === (int) $row['reviewer_category_id'], 'Pasangan penilai dan pegawai sudah menggunakan kategori lain.');
            if (isset($plan[$key])) {
                continue; // An identical pair in the batch must not consume quota twice.
            }
            $exceptionReason = null;
            $policy = $category['relationship_policy'] ?? null;
            if ($policy !== null && ! $existing->has($key)) {
                $person = $reviewerPeople->get($reviewer->recipient?->employee_id);
                if (! ReviewerRelationshipPolicy::matches($policy, $reviewer, $person, $participant)) {
                    $reason = trim($row['exception_reason'] ?? '');
                    $this->require($policy['allow_exception'] && $actor->hasPermission('system') && $reason !== '',
                        'Hubungan penilai tidak sesuai kebijakan '.$category['name'].' untuk '.$participant->identity_snapshot['name'].'. Pilih penilai yang sesuai atau pengecualian Administrator Sistem yang diizinkan.');
                    $exceptionReason = $reason;
                }
                $cohort = $participant->id.':'.$row['reviewer_category_id'];
                $count = $counts[$cohort] ?? 0;
                $this->require($policy['maximum'] === null || $count < $policy['maximum'],
                    'Maksimum penugasan kategori '.$category['name'].' untuk '.$participant->identity_snapshot['name'].' telah tercapai.');
                $counts[$cohort] = $count + 1;
            }
            $plan[$key] = [
                'exception_reason' => $exceptionReason,
                'attributes' => [
                    'assessment_period_id' => $period->id,
                    'reviewer_account_id' => $reviewer->id,
                    'period_employee_id' => $participant->id,
                    'reviewer_category_id' => (int) $row['reviewer_category_id'],
                    'instrument_version_id' => $version->id,
                ],
                'username' => $reviewer->username,
                'employee' => $participant->identity_snapshot['name'],
                'category' => $category['name'],
                'version' => $version->version,
                'existing' => $existing->has($key),
            ];
        }

        return array_values($plan);
    }

    private function auditException(User $actor, AssessmentAssignment $assignment, array $item): void
    {
        if ($item['exception_reason'] !== null) {
            AuditEntry::record('assignment.relationship_exception', $assignment, $actor, [
                'period_id' => $assignment->assessment_period_id,
                'reason' => $item['exception_reason'],
            ]);
        }
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['rows' => $message]);
        }
    }
}
