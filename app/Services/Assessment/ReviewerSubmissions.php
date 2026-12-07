<?php

namespace App\Services\Assessment;

use App\Enums\AssignmentStatus;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentResponse;
use App\Models\ReviewerAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ReviewerSubmissions
{
    public function __construct(private AnswerValidation $validation) {}

    public function saveDraft(ReviewerAccount $reviewer, int $assignmentId, int $revision, #[\SensitiveParameter] array $answers, bool $review = false): int
    {
        $result = DB::transaction(function () use ($reviewer, $assignmentId, $revision, $answers, $review): int|ValidationException {
            $assignment = $this->lockWritableAssignment($reviewer, $assignmentId, $revision);
            $definition = $assignment->version->definition;
            $reviewError = null;
            try {
                $normalized = $this->validation->normalize($definition, $answers, $review);
            } catch (ValidationException $exception) {
                if (! $review) {
                    throw $exception;
                }

                try {
                    $normalized = $this->validation->normalize($definition, $answers, false);
                } catch (ValidationException) {
                    throw $exception;
                }
                $reviewError = $exception;
            }
            $assignment->draft()->updateOrCreate([], ['answers' => $normalized]);
            $assignment->forceFill([
                'status' => AssignmentStatus::Draft,
                'revision' => $revision + 1,
                'reviewed_revision' => $review && $reviewError === null ? $revision + 1 : null,
            ])->save();

            return $reviewError ?? $assignment->revision;
        }, 3);

        if ($result instanceof ValidationException) {
            throw $result;
        }

        return $result;
    }

    public function submit(ReviewerAccount $reviewer, int $assignmentId, int $revision): void
    {
        DB::transaction(function () use ($reviewer, $assignmentId, $revision): void {
            $assignment = $this->lockWritableAssignment($reviewer, $assignmentId, $revision);
            abort_unless($assignment->reviewed_revision === $revision, 409, 'Tinjau versi jawaban terbaru sebelum mengirim.');
            $draft = $assignment->draft()->first();
            if ($draft === null) {
                throw ValidationException::withMessages(['answers' => 'Simpan dan tinjau jawaban sebelum mengirim.']);
            }
            $answers = $this->validation->normalize($assignment->version->definition, $draft->answers, true);

            AssessmentResponse::create([
                ...$assignment->only(['assessment_period_id', 'period_employee_id', 'reviewer_category_id', 'instrument_version_id']),
                'answers' => $answers,
            ]);
            $assignment->forceFill(['status' => AssignmentStatus::Completed, 'revision' => $revision + 1, 'reviewed_revision' => null])->save();
            $draft->delete();
        }, 3);
    }

    private function lockWritableAssignment(ReviewerAccount $reviewer, int $id, int $revision): AssessmentAssignment
    {
        $period = AssessmentPeriod::lockForUpdate()->findOrFail($reviewer->assessment_period_id);
        $freshReviewer = ReviewerAccount::lockForUpdate()->findOrFail($reviewer->id)->setRelation('period', $period);
        abort_unless($freshReviewer->credential_version === $reviewer->credential_version && $freshReviewer->usable(), 403);
        $assignment = $freshReviewer->assignments()->where('assessment_period_id', $period->id)->lockForUpdate()->findOrFail($id);
        Gate::forUser($freshReviewer)->authorize('answer', $assignment);

        abort_unless($period->acceptsResponses(), 423, 'Periode pengisian sedang tidak terbuka.');
        abort_if($assignment->status === AssignmentStatus::Completed || $assignment->revision !== $revision, 409, 'Jawaban sudah berubah atau telah dikirim. Muat ulang halaman.');

        return $assignment;
    }
}
