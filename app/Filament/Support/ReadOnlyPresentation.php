<?php

namespace App\Filament\Support;

use App\Enums\ResultStatus;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\CategoryPrivacy;
use App\Services\Assessment\ResultInterpretationPolicy;
use App\Services\Assessment\ReviewerRelationshipPolicy;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Presentation only: the caller obtains already-authorized, frozen or operational data. */
final class ReadOnlyPresentation
{
    public static function summary(array $summary): array
    {
        $entries = [];
        foreach ($summary['items'] as $index => $item) {
            if ($item['primary'] ?? false) {
                $entries[] = Stat::make($item['label'], $item['value'])
                    ->key('primary-score')->columnSpanFull();

                continue;
            }
            $entry = TextEntry::make('summary_'.$index)->label($item['label'])->state($item['value'])->weight('semibold');
            if ($item['label'] === 'Status hasil') {
                $entry->badge();
            }
            $entries[] = $entry;
        }

        return [Section::make($summary['title'])->schema([
            Grid::make(['default' => 1, 'sm' => 2])->schema($entries),
            Section::make('Cara membaca hasil')->compact()->contained(false)->schema([
                UnorderedList::make(array_map(fn (string $note) => Text::make($note)->size('sm'), $summary['notes']))->columns(1),
            ]),
        ])];
    }

    public static function readiness(array $readiness): array
    {
        $entries = [];
        $blocked = false;
        foreach ($readiness['checks'] as $key => $label) {
            $passed = in_array($key, $readiness['passed'], true);
            $entries[] = TextEntry::make('check_'.$key)->label($label)
                ->state($passed ? 'Siap' : ($blocked ? 'Belum diperiksa' : 'Perlu diperbaiki'))
                ->badge()->color($passed ? 'success' : ($blocked ? 'gray' : 'warning'))->inlineLabel();
            $blocked = $blocked || ! $passed;
        }

        return [
            ...$entries,
            $readiness['ready']
                ? Callout::make('Konfigurasi siap dijadwalkan')->success()->description('Pemeriksaan konfigurasi saat ini lulus. Akun dan penugasan dapat disiapkan setelah periode dijadwalkan.')
                : Callout::make('Perbaiki konfigurasi terlebih dahulu')->warning()->description($readiness['message']),
            ...($readiness['ready'] ? [] : [Text::make('Pemeriksaan berhenti pada kendala pertama. Perbaiki bagian terkait, lalu periksa kembali.')->size('sm')]),
            Text::make('Pemeriksaan ini tidak mengubah data. Sistem memvalidasi ulang ketika periode dijadwalkan.')->size('sm'),
        ];
    }

    public static function interpretationPolicy(AssessmentPeriod $period): array
    {
        if ($period->result_interpretation_policy === null) {
            return [];
        }
        $policy = ResultInterpretationPolicy::settings($period->result_interpretation_policy);
        $bands = collect($policy['bands'])->map(fn (array $band): string => $band['label'].' (≥ '.number_format($band['minimum_score'], 2, ',', '.').')')->implode('; ');

        return [Section::make('Kebijakan Interpretasi Hasil')->compact()->schema([
            TextEntry::make('interpretation_bands')->label('Predikat dan batas bawah')->state($bands ?: 'Tidak diatur'),
            TextEntry::make('interpretation_target')->label('Target skor')->state($policy['target'] === null ? 'Tidak diatur' : number_format($policy['target'], 2, ',', '.')),
            TextEntry::make('interpretation_self')->label('Pembanding diri')->state(ResultInterpretationPolicy::SELF_COMPARISONS[$policy['self_comparison']]),
            TextEntry::make('interpretation_unit')->label('Minimum peserta rekap unit')->state((string) $policy['unit_minimum']),
        ])];
    }

    public static function publication(AssessmentPeriod $period, array $summary, bool $canApprove): array
    {
        $entries = [];
        foreach (ResultStatus::cases() as $status) {
            if ($status === ResultStatus::Valid || $summary['counts'][$status->value] > 0) {
                $entries[] = TextEntry::make('publication_'.$status->value)->label($status->label())
                    ->state((string) $summary['counts'][$status->value])->badge()
                    ->color($status === ResultStatus::Valid ? 'success' : 'gray')->inlineLabel();
            }
        }
        if ($summary['unknown'] > 0) {
            $entries[] = Text::make('Status hasil tidak dikenal: '.$summary['unknown'].'. Hubungi administrator.');
        }
        $components = [
            Text::make($summary['snapshots'].' dari '.$summary['participants'].' hasil pegawai telah difinalisasi.')->weight('semibold'),
            Section::make()->compact()->schema($entries),
            TextEntry::make('approval_policy')->label('Kebijakan persetujuan')->state($period->publication_policy->label()),
            TextEntry::make('processed_by')->label('Pemroses hasil')->state($period->processedBy?->name ?? 'Tidak tercatat (historis)'),
            ...($period->approvalSubmittedBy !== null ? [TextEntry::make('submitted_by')->label('Pengaju terakhir')->state($period->approvalSubmittedBy->name)] : []),
        ];
        if (! $canApprove) {
            $components[] = Callout::make('Menunggu pemeriksa lain')->warning()->description('Pada maker-checker, pemeriksa harus berbeda dari pemroses dan pengaju terakhir. Identitas pemroses wajib tercatat.');
        }
        if ($period->approval_return_reason !== null) {
            $components[] = Callout::make('Perlu klarifikasi')->warning()->description($period->approval_return_reason);
        }
        if ($summary['snapshots'] !== $summary['participants']) {
            $components[] = Callout::make('Snapshot belum lengkap')->danger()->description('Publikasi tidak dapat dilakukan. Hubungi administrator.');
        } elseif ($summary['counts']['valid'] < $summary['participants']) {
            $components[] = Callout::make('Ada hasil tanpa skor valid')->warning()->description('Status tersebut tetap tercatat tanpa skor; publikasi tidak akan mengubahnya menjadi nilai nol.');
        }
        if ($period->publish_not_before?->isFuture()) {
            $components[] = Callout::make('Waktu publikasi belum tiba')->warning()->description($period->publish_not_before->timezone(ApplicationSetting::current()->timezone)->translatedFormat('d M Y, H:i T'));
        }
        $components[] = Text::make('Ringkasan jumlah hasil, bukan daftar skor atau jawaban individu. Kategori tidak anonim atau minimum anonim 1–2 meningkatkan risiko identifikasi. Jika hanya satu orang menilai, skor adalah skor individu walaupun identitasnya disembunyikan. Pastikan penilai telah diberi informasi sebelum publikasi.')->size('sm');

        return $components;
    }

    public static function frozenConfiguration(array $configuration): array
    {
        $components = [
            TextEntry::make('missing_policy')->label('Kebijakan jawaban kosong')
                ->state($configuration['missing_policy'] === 'strict' ? 'Tahan skor' : 'Hitung dari yang tersedia'),
        ];
        foreach (array_values($configuration['categories']) as $index => $category) {
            $prefix = 'frozen_'.$index.'_';
            $policy = $category['relationship_policy'] ?? null;
            $relationship = $category['is_self'] ? 'Penilaian diri' : ReviewerRelationshipPolicy::TYPES[$policy['type'] ?? 'manual'];
            $components[] = Section::make($category['name'])->compact()->key($prefix.'section')->columns(2)->schema([
                TextEntry::make($prefix.'weight')->label('Bobot')->state($category['weight'].'%'),
                TextEntry::make($prefix.'minimum')->label('Minimum penilai')->state((string) CategoryPrivacy::effectiveMinimum($category)),
                TextEntry::make($prefix.'relationship')->label('Aturan hubungan')->state($relationship)->columnSpanFull(),
                TextEntry::make($prefix.'target')->label('Target penilai')->state((string) ($category['is_self'] ? 1 : ($policy['target'] ?? 'Tidak ditetapkan'))),
                TextEntry::make($prefix.'maximum')->label('Maksimum penugasan')->state((string) ($category['is_self'] ? 1 : ($policy['maximum'] ?? 'Tidak dibatasi'))),
                ...($policy !== null && $policy['type'] !== 'manual' ? [
                    TextEntry::make($prefix.'cross_unit')->label('Lintas unit')->state($policy['cross_unit'] ? 'Diizinkan' : 'Tidak diizinkan'),
                    TextEntry::make($prefix.'exception')->label('Pengecualian')->state($policy['allow_exception'] ? 'Administrator Sistem dengan alasan' : 'Tidak diizinkan'),
                ] : []),
                TextEntry::make($prefix.'privacy')->label('Kerahasiaan')->state(CategoryPrivacy::label($category))->columnSpanFull(),
                TextEntry::make($prefix.'version')->label('Versi instrumen')->state((string) ($category['instrument_version_id'] ?? 'Aturan historis per jabatan'))->columnSpanFull(),
            ]);
        }

        return $components;
    }

    public static function deletion(array $blockers): array
    {
        if ($blockers === []) {
            return [Callout::make('Tidak ada referensi penghalang')->success()->description('Data akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.')];
        }

        return [
            Callout::make('Penghapusan diblokir')->danger()->description('Data masih digunakan oleh:'),
            UnorderedList::make(collect($blockers)->map(fn ($count, $label) => Text::make($label.': '.$count.' data'))->values()->all())->columns(1),
            Text::make('Relasi dan histori tetap dipertahankan. Identitas penerima akun penilai tidak ditampilkan.')->size('sm'),
        ];
    }

    public static function report(array $report, Collection $history): array
    {
        $components = [];
        if ($report['overall']['dimensions'] || $report['overall']['indicators']) {
            $components[] = Section::make('Dimensi dan Indikator')->schema(self::metrics($report['overall'], 'overall'));
        }
        $categories = [];
        foreach (array_values($report['categories']) as $index => $category) {
            $prefix = 'category_'.$index;
            $entries = [];
            if ($category['attributable_self']) {
                $entries[] = Text::make('Penilaian diri dapat dikaitkan dengan pegawai.')->size('sm');
            } elseif (! ($category['anonymous'] ?? true)) {
                $entries[] = Callout::make('Tidak anonim')->warning()->description('Skor kelompok kecil dapat dikaitkan dengan penilai.');
            } elseif (isset($category['anonymity_threshold'])) {
                $entries[] = Text::make('Anonim · identitas penilai tidak ditampilkan.')->size('sm');
                $minimum = CategoryPrivacy::reportMinimum($category);
                if ($minimum === 1) {
                    $entries[] = Callout::make('Minimum 1: skor dapat berasal dari satu orang dan identitasnya dapat disimpulkan.')->warning();
                } elseif ($minimum === 2) {
                    $entries[] = Callout::make('Minimum 2 memiliki risiko identifikasi lebih tinggi.')->warning();
                }
            }
            if (isset($category['weight'])) {
                $entries[] = Text::make('Bobot '.$category['weight'].'% · minimum '.CategoryPrivacy::reportMinimum($category).' respons valid.')->size('sm');
            }
            $status = ResultStatus::from($category['status']);
            $entries[] = TextEntry::make($prefix.'_score')->label('Skor kategori')
                ->state($category['score'] === null ? $status->label() : number_format($category['score'], 2, ',', '.').' / 100')
                ->weight('semibold')->badge($category['score'] === null)->size('lg');
            if ($category['score'] === null) {
                $entries[] = Text::make($status->explanation())->size('sm');
            }
            if ($category['dimensions'] || $category['indicators']) {
                $entries[] = Section::make('Lihat dimensi dan indikator')->key($prefix.'_metrics')->collapsed()->compact()->schema(self::metrics($category, $prefix));
            }
            $categories[] = Section::make($category['name'])->key($prefix)->compact()->schema($entries);
        }
        $components[] = Section::make('Perbandingan Kategori Penilai')->schema([
            Grid::make(['default' => 1, 'md' => 2])->schema($categories),
        ]);
        if ($history->isNotEmpty()) {
            $components[] = Section::make('Riwayat yang Sebanding')->schema(
                $history->values()->map(fn ($earlier, int $index) => TextEntry::make('history_'.$index)->label($earlier->period->name)
                    ->state(number_format($earlier->report['overall']['score'], 2, ',', '.'))->inlineLabel())->all()
            );
        }

        return $components;
    }

    private static function metrics(array $metrics, string $prefix): array
    {
        $indicators = collect($metrics['indicators'])->groupBy(fn ($metric, $code) => Str::before((string) $code, '.'));
        $components = [];
        foreach ($metrics['dimensions'] as $code => $dimension) {
            $group = $prefix.'_'.count($components);
            $components[] = Section::make($dimension['label'])->key($group)->compact()->schema([
                TextEntry::make($group.'_dimension')->label('Skor dimensi')->state(number_format($dimension['score'], 2, ',', '.'))->weight('bold')->inlineLabel(),
                ...$indicators->get($code, collect())->values()->map(fn (array $indicator, int $index) => TextEntry::make($group.'_indicator_'.$index)
                    ->label($indicator['label'])->state(number_format($indicator['score'], 2, ',', '.'))->inlineLabel())->all(),
            ]);
        }
        $other = $indicators->except(array_keys($metrics['dimensions']));
        if ($other->isNotEmpty()) {
            $components[] = Section::make('Indikator lain')->key($prefix.'_other')->compact()->schema(
                $other->flatten(1)->values()->map(fn (array $indicator, int $index) => TextEntry::make($prefix.'_other_'.$index)
                    ->label($indicator['label'])->state(number_format($indicator['score'], 2, ',', '.'))->inlineLabel())->all()
            );
        }

        return $components;
    }
}
