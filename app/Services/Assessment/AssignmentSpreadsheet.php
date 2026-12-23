<?php

namespace App\Services\Assessment;

use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\PeriodEmployee;
use App\Models\ReviewerAccount;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AssignmentSpreadsheet
{
    public const array HEADERS = ['nama_pengguna', 'nomor_pegawai', 'kode_kategori'];

    public const array OPTIONAL_HEADERS = ['alasan_pengecualian'];

    public function __construct(private AssignmentMapping $mapping) {}

    public function preview(User $actor, int $periodId, array $rows): array
    {
        return $this->mapping->preview($actor, $periodId, $this->translate($actor, $periodId, $rows));
    }

    public function apply(User $actor, int $periodId, array $rows): int
    {
        return $this->mapping->confirm($actor, $periodId, $this->translate($actor, $periodId, $rows));
    }

    private function translate(User $actor, int $periodId, array $rows): array
    {
        Gate::forUser($actor)->authorize('create', AssessmentAssignment::class);
        $period = AssessmentPeriod::findOrFail($periodId);
        $usernames = array_map('strtoupper', array_column($rows, 'nama_pengguna'));
        $reviewers = ReviewerAccount::where('assessment_period_id', $periodId)->whereIn('username', $usernames)->pluck('id', 'username');
        $participants = $period->participants()->get()->mapWithKeys(fn (PeriodEmployee $employee): array => [
            $employee->identity_snapshot['number'] => $employee,
        ]);

        return array_map(function (array $row) use ($reviewers, $participants, $period): array {
            $reviewer = $reviewers->get(strtoupper($row['nama_pengguna']));
            $participant = $participants->get($row['nomor_pegawai']);
            $categories = collect($participant?->scoringConfiguration($period)['categories'] ?? [])->mapWithKeys(fn (array $category, int $id): array => [$category['code'] => $id]);
            $category = $categories->get($row['kode_kategori']);
            if ($reviewer === null || $participant === null || $category === null) {
                throw ValidationException::withMessages(['file' => "Baris {$row['row']}: nama pengguna, nomor pegawai atau kategori tidak ditemukan dalam periode."]);
            }

            return ['reviewer_account_id' => $reviewer, 'period_employee_id' => $participant->id, 'reviewer_category_id' => $category, 'exception_reason' => $row['alasan_pengecualian'] ?? null];
        }, $rows);
    }
}
