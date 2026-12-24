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
use Illuminate\Support\Str;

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
            'individual', 'unit', 'period', 'aggregates' => $user->hasPermission('results.export') && Gate::forUser($user)->allows('viewAny', AggregateResult::class),
            'completion' => CompletionMonitoring::allowed($user),
            'assignments' => Gate::forUser($user)->allows('viewAny', AssessmentAssignment::class),
            'reviewer_accounts' => Gate::forUser($user)->allows('create', ReviewerAccount::class),
            'instrument' => Gate::forUser($user)->allows('viewAny', InstrumentVersion::class),
            'units', 'positions', 'employees', 'categories' => Gate::forUser($user)->allows('viewAny', app(MasterSpreadsheet::class)->model($type)),
            default => false,
        };
    }

    public function authorize(User $actor, string $type, array $parameters, bool $forExport = true): array
    {
        abort_unless(! $forExport && in_array($type, ['individual', 'period', 'aggregates'], true)
            ? Gate::forUser($actor)->allows('viewAny', AggregateResult::class)
            : $this->available($actor, $type), 403);
        if (in_array($type, self::PERIOD_TYPES, true)) {
            $data = Validator::make($parameters, ['period_id' => ['required', 'integer', 'min:1']])->validate();
            $period = AssessmentPeriod::visibleTo($actor)->findOrFail($data['period_id']);
            $requiresPublication = in_array($type, ['unit', 'period', 'aggregates'], true);
            abort_unless($requiresPublication
                ? $period->isReleased()
                : $period->status !== PeriodStatus::Draft, 404);

            return ['period_id' => $period->id];
        }
        if ($type === 'individual') {
            $data = Validator::make($parameters, ['result_id' => ['required', 'integer', 'min:1']])->validate();
            $result = AggregateResult::published()->visibleTo($actor)->findOrFail($data['result_id']);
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

    /** Lock the source before creating or finalizing an official result export. */
    public function lockResultPeriod(string $type, array $parameters): void
    {
        $periodId = match ($type) {
            'individual' => AggregateResult::findOrFail($parameters['result_id'])->assessment_period_id,
            'unit', 'period', 'aggregates' => $parameters['period_id'],
            default => null,
        };
        if ($periodId !== null) {
            abort_unless(AssessmentPeriod::lockForUpdate()->findOrFail($periodId)->isReleased(), 404);
        }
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

    public function records(User $actor, string $type, array $parameters, bool $forPdf = false): iterable
    {
        $parameters = $this->authorize($actor, $type, $parameters);
        $period = isset($parameters['period_id']) ? AssessmentPeriod::findOrFail($parameters['period_id']) : null;

        yield from match ($type) {
            'individual' => $this->individual(AggregateResult::published()->visibleTo($actor)->with(['period', 'participant'])->findOrFail($parameters['result_id']), $forPdf),
            'unit' => app(PublishedAnalytics::class)->unitSummaries($actor, $period)->map(fn (array $row): array => [
                $row['unit'], ResultStatus::from($row['status'])->label(), $row['score'],
            ]),
            'period' => $this->periodRecap($actor, $period),
            'aggregates' => $this->aggregates($actor, $period),
            'assignments', 'completion' => $this->completion($actor, $period),
            'reviewer_accounts' => $this->reviewerAccounts($period),
            'instrument' => $this->instrument(InstrumentVersion::with('instrumentTemplate')->findOrFail($parameters['version_id'])),
            default => app(MasterSpreadsheet::class)->records($actor, $type),
        };
    }

    /** Shared interpretation for the on-screen report and PDF, based only on published snapshots. */
    public function summary(User $actor, string $type, array $parameters): ?array
    {
        if (! in_array($type, ['individual', 'period', 'aggregates'], true)) {
            return null;
        }
        $parameters = $this->authorize($actor, $type, $parameters, forExport: false);
        if ($type === 'individual') {
            return $this->individualSummary(AggregateResult::published()->visibleTo($actor)->with(['period', 'participant'])->findOrFail($parameters['result_id']));
        }

        $period = AssessmentPeriod::findOrFail($parameters['period_id']);
        $rows = collect($this->periodRecap($actor, $period));
        $total = (int) $rows->sum(2);
        $valid = (int) $rows->firstWhere(1, ResultStatus::Valid->label())[2];
        $items = [
            ['label' => 'Periode', 'value' => $period->name],
            ['label' => 'Hasil pegawai terpublikasi', 'value' => (string) $total],
            ['label' => 'Skor tersedia', 'value' => $total > 0 ? $valid.' dari '.$total.' ('.number_format($valid * 100 / $total, 1, ',', '.').'%)' : '0'],
            ['label' => 'Tanpa skor numerik', 'value' => (string) ($total - $valid)],
        ];
        $notes = ['Persentase skor tersedia menunjukkan kelengkapan hasil, bukan persentase pegawai yang memenuhi target.'];
        foreach (ResultStatus::cases() as $status) {
            if ($status !== ResultStatus::Valid && (int) $rows->firstWhere(1, $status->label())[2] > 0) {
                $items[] = ['label' => $status->label(), 'value' => (string) $rows->firstWhere(1, $status->label())[2]];
                $notes[] = $status->label().': '.$status->explanation();
            }
        }
        $notes[] = 'Hasil tanpa skor bukan nilai nol. Rekap ini bukan peringkat kinerja antarpegawai atau antarunit.';

        return ['title' => 'Ringkasan Periode', 'items' => $items, 'notes' => $notes];
    }

    private function individualSummary(AggregateResult $result): array
    {
        $report = $result->report;
        $overall = $report['overall'];
        $status = ResultStatus::from($overall['status']);
        $interpretation = ResultInterpretationPolicy::interpret($report, $result->period->result_interpretation_policy);
        $valid = $status === ResultStatus::Valid && $overall['score'] !== null;
        $format = static fn (float $score): string => number_format($score, 2, ',', '.');
        $identity = $result->participant->identity_snapshot;
        $categories = collect($report['categories']);
        $items = [
            ['label' => 'Skor agregat (0–100)', 'value' => $valid ? $format($overall['score']).' / 100' : 'Tidak tersedia', 'primary' => true],
            ['label' => 'Pegawai', 'value' => $identity['name']],
            ['label' => 'Jabatan dan unit', 'value' => $identity['position'].' · '.$identity['unit']],
            ['label' => 'Periode', 'value' => $result->period->name],
            ['label' => 'Status hasil', 'value' => $status->label()],
            ['label' => 'Kategori dengan skor valid', 'value' => $categories->where('status', ResultStatus::Valid->value)->count().' dari '.$categories->count()],
        ];
        $notes = [$status->explanation()];
        if ($valid) {
            if ($interpretation['band'] !== null) {
                $items[] = ['label' => 'Predikat berdasarkan kebijakan periode', 'value' => $interpretation['band']];
            }
            if ($interpretation['target_met'] !== null) {
                $items[] = ['label' => 'Target skor', 'value' => $format($interpretation['target']).' / 100 · '.($interpretation['target_met'] ? 'Mencapai target' : 'Belum mencapai target')];
            }
            $dimensions = collect($overall['dimensions'])->sortByDesc('score');
            if ($dimensions->count() > 1 && $dimensions->first()['score'] > $dimensions->last()['score']) {
                foreach (['Dimensi tertinggi' => $dimensions->first()['score'], 'Dimensi terendah' => $dimensions->last()['score']] as $label => $score) {
                    $names = $dimensions->filter(fn (array $metric): bool => (float) $metric['score'] === (float) $score)->pluck('label')->implode(', ');
                    $items[] = ['label' => $label, 'value' => $names.' ('.$format($score).')'];
                }
                $notes[] = 'Dimensi tertinggi dan terendah merupakan perbandingan dalam hasil pegawai ini, bukan penetapan lulus, gagal, atau kebutuhan pelatihan otomatis.';
            } elseif ($dimensions->count() > 1) {
                $notes[] = 'Skor dimensi sama; tidak ada dimensi terendah yang berbeda.';
            } elseif ($dimensions->isEmpty()) {
                $notes[] = 'Profil dimensi gabungan tidak tersedia ketika instrumen tidak memiliki dimensi yang sebanding.';
            }
            if ($interpretation['self_gap'] !== null) {
                $gap = (float) $interpretation['self_gap'];
                $others = $interpretation['self_comparison'] === 'others';
                $items[] = ['label' => $others ? 'Selisih penilaian diri dari penilai lain' : 'Selisih penilaian diri dari agregat', 'value' => ($gap > 0 ? '+' : '').$format($gap).' poin'];
                $notes[] = $others
                    ? 'Pembanding adalah rata-rata berbobot penilai lain tanpa penilaian diri; hanya kategori berbobot positif yang valid.'
                    : ($gap === 0.0 ? 'Skor diri sama dengan skor agregat.' : 'Skor diri '.($gap > 0 ? 'lebih tinggi' : 'lebih rendah').' daripada agregat; agregat dapat mencakup bobot penilaian diri.');
            }
            if ($categories->contains('attributable_self', true) && $interpretation['self_gap'] === null) {
                if ($interpretation['self_comparison'] === 'none') {
                    $notes[] = 'Selisih penilaian diri tidak ditampilkan sesuai kebijakan periode.';
                } elseif ($interpretation['self_comparison'] === 'others') {
                    $notes[] = 'Selisih dari penilai lain tidak tersedia karena skor diri atau pembanding tidak memenuhi syarat.';
                }
            }
            $notes[] = $interpretation['band'] !== null || $interpretation['target_met'] !== null
                ? 'Predikat dan target mengikuti kebijakan periode; bukan keputusan kepegawaian otomatis.'
                : 'Interpretasikan skor terhadap standar organisasi yang telah disepakati; aplikasi tidak menetapkan predikat kinerja.';
        } else {
            $notes[] = 'Skor agregat tidak tersedia bukan berarti nilai nol. Tinjau status masing-masing kategori; jangan gunakan hasil ini untuk menyimpulkan kinerja.';
        }

        return ['title' => 'Ringkasan Hasil Individu', 'items' => $items, 'notes' => $notes];
    }

    private function individual(AggregateResult $result, bool $forPdf): iterable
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
                foreach ($group[$level] as $code => $metric) {
                    $metricLabel = $metric['label'];
                    if ($forPdf && $level === 'indicators') {
                        $dimension = Str::before((string) $code, '.');
                        $dimensionLabel = $group['dimensions'][$dimension]['label'] ?? $dimension;
                        $metricLabel = $dimensionLabel.' — '.$metricLabel;
                    }
                    yield [$employee, $period, $name, "{$label}: {$metricLabel}", ResultStatus::Valid->label(), $metric['score']];
                }
            }
        }
        $interpretation = ResultInterpretationPolicy::interpret($report, $result->period->result_interpretation_policy);
        if ($interpretation['band'] !== null) {
            yield [$employee, $period, 'Interpretasi', 'Predikat: '.$interpretation['band'], ResultStatus::Valid->label(), $report['overall']['score']];
        }
        if ($interpretation['target_met'] !== null) {
            yield [$employee, $period, 'Interpretasi', 'Target skor', $interpretation['target_met'] ? 'Mencapai target' : 'Belum mencapai target', $interpretation['target']];
        }
        if ($interpretation['self_gap'] !== null) {
            yield [$employee, $period, 'Penilaian Diri', $interpretation['self_comparison'] === 'others' ? 'Selisih dari Penilai Lain' : 'Selisih dari Agregat', ResultStatus::Valid->label(), $interpretation['self_gap']];
        }
    }

    private function periodRecap(User $actor, AssessmentPeriod $period): iterable
    {
        $counts = [];
        foreach ($this->periodResults($actor, $period) as $result) {
            $status = $result->report['overall']['status'];
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }
        foreach (ResultStatus::cases() as $status) {
            yield [$period->name, $status->label(), $counts[$status->value] ?? 0];
        }
    }

    private function aggregates(User $actor, AssessmentPeriod $period): iterable
    {
        foreach ($this->periodResults($actor, $period) as $result) {
            $identity = $result->participant->identity_snapshot;
            $overall = $result->report['overall'];
            yield [$identity['number'], $identity['name'], $identity['unit'], $period->name, ResultStatus::from($overall['status'])->label(), $overall['score']];
        }
    }

    private function periodResults(User $actor, AssessmentPeriod $period): iterable
    {
        return AggregateResult::published()->visibleTo($actor)->where('assessment_period_id', $period->id)->with('participant')->lazyById(300);
    }

    private function completion(User $actor, AssessmentPeriod $period): iterable
    {
        $query = AssessmentAssignment::where('assessment_period_id', $period->id)->visibleTo($actor)->with(['reviewerAccount', 'participant', 'version']);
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
