<?php

namespace App\Services\Assessment;

use App\Enums\PeriodStatus;
use App\Enums\QuestionType;
use App\Enums\ResultStatus;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\InstrumentVersion;
use App\Models\ReviewerAccount;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class ReportCatalog
{
    public const array LABELS = [
        'individual' => 'Hasil Agregat Individu',
        'unit' => 'Rekap Unit Organisasi',
        'period' => 'Rekap Periode',
        'aggregates' => 'Hasil Agregat Periode',
        'completion' => 'Monitoring Pengisian',
        'assignments' => 'Administrasi Penugasan',
        'reviewer_accounts' => 'Daftar Akun Penilai (Tanpa Kata Sandi)',
        'instrument' => 'Instrumen Penilaian',
        ...MasterSpreadsheet::TYPES,
    ];

    public const array PERIOD_TYPES = ['unit', 'period', 'aggregates', 'completion', 'assignments', 'reviewer_accounts'];

    public function available(User $user, string $type): bool
    {
        return match ($type) {
            'individual', 'unit', 'period', 'aggregates' => Gate::forUser($user)->allows('viewAny', AggregateResult::class),
            'completion' => CompletionMonitoring::allowed($user),
            'assignments' => Gate::forUser($user)->allows('viewAny', AssessmentAssignment::class),
            'reviewer_accounts' => Gate::forUser($user)->allows('create', ReviewerAccount::class),
            'instrument' => Gate::forUser($user)->allows('viewAny', InstrumentVersion::class),
            'units', 'positions', 'employees', 'categories' => Gate::forUser($user)->allows('viewAny', app(MasterSpreadsheet::class)->model($type)),
            default => false,
        };
    }

    public function authorize(User $actor, string $type, array $parameters): array
    {
        abort_unless($this->available($actor, $type), 403);
        if (in_array($type, self::PERIOD_TYPES, true)) {
            $data = Validator::make($parameters, ['period_id' => ['required', 'integer', 'min:1']])->validate();
            $period = AssessmentPeriod::findOrFail($data['period_id']);
            $requiresPublication = in_array($type, ['unit', 'period', 'aggregates'], true);
            abort_unless($requiresPublication
                ? in_array($period->status, [PeriodStatus::Published, PeriodStatus::Archived], true)
                : $period->status !== PeriodStatus::Draft, 404);

            return ['period_id' => $period->id];
        }
        if ($type === 'individual') {
            $data = Validator::make($parameters, ['result_id' => ['required', 'integer', 'min:1']])->validate();
            $result = AggregateResult::published()->findOrFail($data['result_id']);
            Gate::forUser($actor)->authorize('view', $result);

            return ['result_id' => $result->id];
        }
        if ($type === 'instrument') {
            $data = Validator::make($parameters, ['version_id' => ['required', 'integer', 'min:1']])->validate();
            $version = InstrumentVersion::findOrFail($data['version_id']);
            Gate::forUser($actor)->authorize('view', $version);

            return ['version_id' => $version->id];
        }

        return [];
    }

    public function headers(string $type): array
    {
        return match ($type) {
            'individual' => ['Pegawai', 'Periode', 'Kelompok', 'Metrik', 'Status', 'Skor'],
            'unit' => ['Unit Organisasi', 'Status', 'Skor Agregat'],
            'period' => ['Periode', 'Status Hasil Pegawai', 'Jumlah Pegawai'],
            'aggregates' => ['Nomor Pegawai', 'Nama', 'Unit', 'Periode', 'Status', 'Skor Agregat'],
            'completion', 'assignments' => ['nama_pengguna', 'nomor_pegawai', 'kode_kategori', 'Nama Pegawai', 'Kategori', 'Versi Instrumen', 'Status'],
            'reviewer_accounts' => ['Nama Pengguna', 'Penerima', 'Periode', 'Jumlah Penugasan', 'Akses', 'Batas Akses'],
            'instrument' => ['Templat', 'Versi', 'Dimensi', 'Indikator', 'Pertanyaan', 'Jenis', 'Bobot', 'Konfigurasi'],
            default => app(MasterSpreadsheet::class)->headers($type),
        };
    }

    public function records(User $actor, string $type, array $parameters): iterable
    {
        $parameters = $this->authorize($actor, $type, $parameters);
        $period = isset($parameters['period_id']) ? AssessmentPeriod::findOrFail($parameters['period_id']) : null;

        yield from match ($type) {
            'individual' => $this->individual(AggregateResult::published()->with(['period', 'participant'])->findOrFail($parameters['result_id'])),
            'unit' => app(PublishedAnalytics::class)->unitSummaries($actor, $period)->map(fn (array $row): array => [
                $row['unit'], ResultStatus::from($row['status'])->label(), $row['score'],
            ]),
            'period' => $this->periodRecap($period),
            'aggregates' => $this->aggregates($period),
            'assignments', 'completion' => $this->completion($period),
            'reviewer_accounts' => $this->reviewerAccounts($period),
            'instrument' => $this->instrument(InstrumentVersion::with('instrumentTemplate')->findOrFail($parameters['version_id'])),
            default => app(MasterSpreadsheet::class)->records($actor, $type),
        };
    }

    private function individual(AggregateResult $result): iterable
    {
        $employee = $result->participant->identity_snapshot['name'];
        $period = $result->period->name;
        $report = $result->report;
        $groups = [['label' => 'Agregat', ...$report['overall']]];
        foreach ($report['categories'] as $category) {
            $minimum = CategoryPrivacy::reportMinimum($category);
            $suffix = $category['attributable_self'] ? (array_key_exists('anonymous', $category) ? ' (penilaian diri, tidak anonim)' : ' (penilaian diri)')
                : (array_key_exists('anonymous', $category) ? ($category['anonymous']
                    ? ' (anonim, minimum '.$minimum.($minimum < 3 ? '; risiko identifikasi' : '').')'
                    : ' (tidak anonim)') : '');
            $groups[] = ['label' => $category['name'].$suffix, ...$category];
        }
        foreach ($groups as $group) {
            $name = $group['label'];
            yield [$employee, $period, $name, 'Keseluruhan', ResultStatus::from($group['status'])->label(), $group['score']];
            foreach (['dimensions' => 'Dimensi', 'indicators' => 'Indikator'] as $level => $label) {
                foreach ($group[$level] as $metric) {
                    yield [$employee, $period, $name, "{$label}: {$metric['label']}", ResultStatus::Valid->label(), $metric['score']];
                }
            }
        }
        if ($report['self_gap'] !== null) {
            yield [$employee, $period, 'Penilaian Diri', 'Selisih dari Agregat', ResultStatus::Valid->label(), $report['self_gap']];
        }
    }

    private function periodRecap(AssessmentPeriod $period): iterable
    {
        $counts = [];
        foreach ($this->periodResults($period) as $result) {
            $status = $result->report['overall']['status'];
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }
        foreach (ResultStatus::cases() as $status) {
            yield [$period->name, $status->label(), $counts[$status->value] ?? 0];
        }
    }

    private function aggregates(AssessmentPeriod $period): iterable
    {
        foreach ($this->periodResults($period) as $result) {
            $identity = $result->participant->identity_snapshot;
            $overall = $result->report['overall'];
            yield [$identity['number'], $identity['name'], $identity['unit'], $period->name, ResultStatus::from($overall['status'])->label(), $overall['score']];
        }
    }

    private function periodResults(AssessmentPeriod $period): iterable
    {
        return AggregateResult::published()->where('assessment_period_id', $period->id)->with('participant')->lazyById(300);
    }

    private function completion(AssessmentPeriod $period): iterable
    {
        $query = AssessmentAssignment::where('assessment_period_id', $period->id)->with(['reviewerAccount', 'participant', 'version']);
        foreach ($query->lazyById(500) as $assignment) {
            $category = $assignment->participant->scoringConfiguration($period)['categories'][$assignment->reviewer_category_id];
            yield [
                $assignment->reviewerAccount->username,
                $assignment->participant->identity_snapshot['number'],
                $category['code'],
                $assignment->participant->identity_snapshot['name'],
                $category['name'],
                $assignment->version->version,
                $assignment->status->label(),
            ];
        }
    }

    private function reviewerAccounts(AssessmentPeriod $period): iterable
    {
        $timezone = ApplicationSetting::current()->timezone;
        $query = ReviewerAccount::where('assessment_period_id', $period->id)
            ->with(['period', 'recipient.employee'])->withCount('assignments');

        foreach ($query->lazyById(300) as $account) {
            yield [
                $account->username,
                $account->recipient?->displayName() ?? 'Penilai',
                $period->name,
                $account->assignments_count,
                $account->revoked_at !== null ? 'Dicabut' : ($account->usable() ? 'Aktif' : 'Kedaluwarsa'),
                ($account->expires_at?->min($period->ends_at) ?? $period->ends_at)->timezone($timezone)->format('d/m/Y H:i T'),
            ];
        }
    }

    private function instrument(InstrumentVersion $version): iterable
    {
        foreach ($version->definition as $dimension) {
            foreach ($dimension['indicators'] as $indicator) {
                foreach ($indicator['questions'] as $question) {
                    yield [
                        $version->instrumentTemplate->name,
                        $version->version,
                        $dimension['label'].' ('.$dimension['weight'].'%)',
                        $indicator['label'].' ('.$indicator['weight'].'%)',
                        $question['label'],
                        QuestionType::from($question['type'])->label(),
                        (float) $question['weight'],
                        json_encode($question, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    ];
                }
            }
        }
    }
}
