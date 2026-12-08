@php
    $settings = \App\Models\ApplicationSetting::current();
    $actor = \Illuminate\Support\Facades\Auth::guard('web')->user();
    $canReadiness = \App\Filament\Pages\AssessmentReadiness::canAccess();
    $canMonitor = \App\Filament\Pages\CompletionProgress::canAccess();
    $canResults = \App\Filament\Resources\AggregateResultResource::canAccess();
    $canOperate = \App\Filament\Pages\IssueReviewerAccounts::canAccess() || \App\Filament\Pages\ProcessResults::canAccess();
    $canSelect = $canReadiness || $canMonitor || $canOperate || $canResults;
    $periods = $canSelect ? ($canReadiness || $canMonitor || $canOperate
        ? \App\Services\Assessment\WorkspacePeriod::operational()->limit(200)->get()
        : \App\Services\Assessment\WorkspacePeriod::published()->limit(200)->get()) : collect();
    $period = $periods->firstWhere('id', request()->integer('period')) ?? $periods->first();
    $periodArgs = $period ? ['period' => $period->id] : [];
    $activePeriod = $period && in_array($period->status->value, ['scheduled', 'open'], true) && $period->ends_at > now();
    $published = $canResults ? \App\Services\Assessment\WorkspacePeriod::published()->first() : null;
    $stats = [];
    $tasks = [];
    $add = function (string $title, string $detail, string $url, string $icon, ?int $count = null) use (&$tasks): void {
        $tasks[] = compact('title', 'detail', 'url', 'icon', 'count');
    };
    if ($period && $canReadiness) {
        $readiness = app(\App\Services\Assessment\AssignmentReadiness::class);
        $summary = $readiness->summary($readiness->rows($actor, $period));
        $stats[$activePeriod ? 'Pegawai kurang penilai' : 'Pegawai belum memenuhi minimum pengiriman'] = $summary['people'];
        $add($activePeriod ? 'Periksa kekurangan penilai' : 'Periksa kecukupan pengiriman', $activePeriod ? 'Lihat peserta dan kategori yang masih membutuhkan penugasan aktif.' : 'Lihat peserta yang belum mencapai minimum pengiriman; skor valid diperiksa terpisah.', \App\Filament\Pages\AssessmentReadiness::getUrl($periodArgs + ['status' => $activePeriod ? 'shortfall' : 'closed_shortfall']), 'heroicon-o-clipboard-document-check', $summary['people']);
    }
    if ($period && $canMonitor) {
        $progress = app(\App\Services\Assessment\CompletionMonitoring::class)->summary($actor, $period);
        $stats['Penugasan selesai'] = $progress['complete'].' / '.$progress['assignments'];
        if ($activePeriod) {
            $minutes = $progress['remaining_minutes'];
            $stats['Sisa waktu'] = $minutes >= 1440 ? intdiv($minutes, 1440).' hari' : ($minutes >= 60 ? intdiv($minutes, 60).' jam' : $minutes.' menit');
        }
        $add('Tindak lanjuti pengisian', 'Buka penugasan yang belum selesai.', \App\Filament\Pages\CompletionProgress::getUrl($periodArgs + ['progress' => 'incomplete']), 'heroicon-o-chart-bar', $progress['incomplete']);
    }
    if ($activePeriod && \App\Filament\Pages\BulkIssueReviewers::canAccess()) {
        $add('Terbitkan akun internal massal', 'Pilih peserta, unit, jabatan atau pegawai tertentu.', \App\Filament\Pages\BulkIssueReviewers::getUrl($periodArgs), 'heroicon-o-user-plus');
    }
    if (\App\Filament\Resources\ReviewerAccountResource::canAccess()) {
        $add('Kelola akun dan kredensial', 'Perpanjang akses, reset atau unduh kredensial.', \App\Filament\Resources\ReviewerAccountResource::getUrl(parameters: $period ? ['filters' => ['assessment_period_id' => ['value' => $period->id]]] : []), 'heroicon-o-key');
    }
    if ($activePeriod && \App\Filament\Pages\MapReviewers::canAccess()) {
        $add('Mapping penilai', 'Susun pasangan atau koreksi penugasan.', \App\Filament\Pages\MapReviewers::getUrl($periodArgs), 'heroicon-o-user-group');
    }
    if (\App\Filament\Pages\ProcessResults::canAccess()) {
        $count = \App\Models\AssessmentPeriod::whereIn('status', ['closed', 'finalized'])->count();
        $add('Pengolahan dan publikasi', 'Periksa periode yang siap diolah atau disetujui publikasinya.', \App\Filament\Pages\ProcessResults::getUrl(), 'heroicon-o-document-check', $count);
    }
    $reportPeriod = null;
    if ($canResults) {
        $reportPeriod = in_array($period?->status?->value, ['published','archived'], true) ? $period : $published;
        if ($reportPeriod) {
            $stats[$reportPeriod->is($period) ? 'Hasil terpublikasi' : 'Hasil publikasi terakhir'] = \App\Models\AggregateResult::published()->where('assessment_period_id', $reportPeriod->id)->count();
            $add('Analitik unit', 'Hasil publikasi: '.$reportPeriod->name.'.', \App\Filament\Pages\UnitAnalytics::getUrl(['period' => $reportPeriod->id]), 'heroicon-o-chart-pie');
        }
        $add('Laporan penilaian', 'Buka hasil individu yang telah dipublikasikan.', \App\Filament\Resources\AggregateResultResource::getUrl(parameters: $reportPeriod ? ['filters' => ['assessment_period_id' => ['value' => $reportPeriod->id]]] : []), 'heroicon-o-document-chart-bar');
    }
    if (\App\Filament\Resources\DevelopmentPlanResource::canAccess()) {
        $add('Tindak lanjut pengembangan', 'Kelola rencana dan aktivitas pengembangan.', \App\Filament\Resources\DevelopmentPlanResource::getUrl(), 'heroicon-o-academic-cap');
    }
    if (\App\Filament\Pages\ReportFiles::canAccess()) {
        $exportArgs = $reportPeriod && $reportPeriod->is($period) ? ['type' => 'aggregates', 'period' => $reportPeriod->id]
            : ($period && $canMonitor ? ['type' => 'completion', 'period' => $period->id] : []);
        $add('Ekspor dan unduhan', 'Buat dan unduh dokumen sesuai hak akses.', \App\Filament\Pages\ReportFiles::getUrl($exportArgs), 'heroicon-o-arrow-down-tray');
    }
    if (\App\Filament\Resources\AssessmentPeriodResource::canAccess()) {
        $add('Persiapan periode', 'Atur peserta, instrumen dan jadwal.', \App\Filament\Resources\AssessmentPeriodResource::getUrl(), 'heroicon-o-calendar-days');
    }
    if (\App\Filament\Resources\InstrumentVersionResource::canAccess()) {
        $add('Versi instrumen', 'Susun dimensi, indikator dan pertanyaan.', \App\Filament\Resources\InstrumentVersionResource::getUrl(), 'heroicon-o-rectangle-stack');
    }
    if (\App\Filament\Pages\Settings::canAccess()) {
        $add('Pengaturan sistem', 'Kelola identitas, modul dan konfigurasi aplikasi.', \App\Filament\Pages\Settings::getUrl(), 'heroicon-o-cog-6-tooth');
    }
    if (\App\Filament\Resources\AuditEntryResource::canAccess()) {
        $add('Audit aktivitas', 'Tinjau aktivitas administratif.', \App\Filament\Resources\AuditEntryResource::getUrl(), 'heroicon-o-shield-check');
    }
    $lateExports = 0;
    $latePeriods = 0;
    if ($actor?->hasPermission('system')) {
        $lateExports = \App\Models\ReportExport::delayed()->count();
        $latePeriods = \App\Models\AssessmentPeriod::where(function ($query) {
            $cutoff = now()->subMinutes(5);
            $query->where(fn ($due) => $due->where('status', 'scheduled')->where('starts_at', '<=', $cutoff))
                ->orWhere(fn ($due) => $due->where('status', 'open')->where('ends_at', '<=', $cutoff));
        })->count();
    }
    $title = match ($actor?->role) {
        \App\Enums\AdminRole::SuperAdministrator => 'Pusat Kendali Assessment360',
        \App\Enums\AdminRole::HumanResources => 'Ruang Kerja SDM',
        \App\Enums\AdminRole::Monitor => 'Pusat Monitoring',
        \App\Enums\AdminRole::Analyst => 'Ruang Kerja Analis',
        default => 'Ruang Kerja Penilaian',
    };
@endphp
<x-filament::section :heading="$title" :description="$settings->organization_name" icon="heroicon-o-clipboard-document-check">
    @if($periods->isNotEmpty())
        <form method="get" class="assessment-period-picker">
            <div class="grid gap-1 min-w-0">
                <label class="grid gap-1">
                    <span class="text-sm font-medium">Periode ruang kerja</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select aria-describedby="workspace-period-help" name="period">
                            @foreach($periods as $option)
                                <option value="{{ $option->id }}" @selected($option->is($period))>{{ $option->name }} · {{ $option->status->label() }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <x-field-guidance hint="Pilih konteks periode pada dashboard ini." detail="Periode mengubah ringkasan dan tautan tindakan. Analis memakai hasil terpublikasi, role operasional memakai periode yang relevan dengan tugasnya. Tidak mengubah jadwal atau status periode." id="workspace-period-help" label="Periode ruang kerja" />
            </div>
            <x-filament::button type="submit" color="gray">Pilih Periode</x-filament::button>
        </form>
    @endif
    @if($stats !== [])
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" style="margin-top: 1rem; margin-bottom: 1rem">
            @foreach($stats as $label => $value)
                <x-filament::section compact>
                    <p class="text-sm text-gray-500">{{ $label }}</p>
                    <p class="text-xl font-semibold">{{ $value }}</p>
                </x-filament::section>
            @endforeach
        </div>
    @endif
    @if($lateExports > 0 || $latePeriods > 0)
        <x-filament::callout color="warning" heading="Periksa layanan aplikasi" :description="trim(($lateExports > 0 ? $lateExports.' ekspor belum selesai setelah 15 menit. Periksa antrean dan worker. ' : '').($latePeriods > 0 ? $latePeriods.' periode belum beralih status lebih dari 5 menit setelah jadwal. Periksa scheduler. ' : '').'Indikator keterlambatan, bukan pemeriksaan langsung status layanan.')" />
    @endif
    @if($tasks !== [])
        <p class="assessment-dashboard-intro">Pekerjaan dan akses cepat sesuai kewenangan Anda.</p>
        <div class="assessment-dashboard-shortcuts">
            @foreach($tasks as $task)
                <div class="assessment-workspace-action">
                    <x-filament::button tag="a" :href="$task['url']" :color="($task['count'] ?? 0) > 0 ? 'primary' : 'gray'" :icon="$task['icon']">{{ $task['title'] }}</x-filament::button>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $task['detail'] }} @if(($task['count'] ?? 0) > 0)<strong>{{ number_format($task['count'], 0, ',', '.') }} perlu ditinjau.</strong>@endif</p>
                </div>
            @endforeach
        </div>
    @else
        <p>Belum ada pekerjaan untuk modul yang diaktifkan.</p>
    @endif
</x-filament::section>
