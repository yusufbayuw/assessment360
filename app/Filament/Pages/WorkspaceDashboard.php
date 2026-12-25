<?php

namespace App\Filament\Pages;

use App\Enums\AdminRole;
use App\Filament\Resources\AggregateResultResource;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Filament\Resources\AuditEntryResource;
use App\Filament\Resources\DevelopmentPlanResource;
use App\Filament\Resources\InstrumentVersionResource;
use App\Filament\Resources\ReviewerAccountResource;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\ReportExport;
use App\Services\Assessment\AssignmentReadiness;
use App\Services\Assessment\CompletionMonitoring;
use App\Services\Assessment\ReportCatalog;
use App\Services\Assessment\WorkspacePeriod;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

class WorkspaceDashboard extends Dashboard
{
    use HasFiltersForm;

    protected static ?string $slug = 'dashboard';

    public function persistsFiltersInSession(): bool
    {
        return false;
    }

    public function mount(): void
    {
        $periods = $this->periods();
        $id = $this->filters['period_id'] ?? request()->integer('period');

        $this->filters = ['period_id' => $periods->firstWhere('id', $id)?->id ?? $periods->first()?->id];
    }

    private function periods(): Collection
    {
        $operational = AssessmentReadiness::canAccess() || CompletionProgress::canAccess()
            || IssueReviewerAccounts::canAccess() || ProcessResults::canAccess();

        return $operational ? WorkspacePeriod::operational()->visibleTo(Auth::guard('web')->user())->limit(200)->get()
            : (AggregateResultResource::canAccess() ? WorkspacePeriod::published()->visibleTo(Auth::guard('web')->user())->limit(200)->get() : collect());
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('period_id')->label('Periode ruang kerja')
                ->options(fn (): array => $this->periods()->mapWithKeys(fn (AssessmentPeriod $period): array => [$period->id => $period->name.' · '.$period->status->label()])->all())
                ->searchable()->live()->selectablePlaceholder(false)
                ->helperText('Pilih konteks periode pada dashboard ini.')
                ->hintIcon('heroicon-o-information-circle', 'Periode mengubah ringkasan dan tautan tindakan. Analis memakai hasil terpublikasi, role operasional memakai periode yang relevan dengan tugasnya. Tidak mengubah jadwal atau status periode.')
                ->visible(fn (): bool => $this->periods()->isNotEmpty()),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components(function (): array {
            $workspace = $this->workspace();
            $components = [];
            if ($workspace['periods']->isNotEmpty()) {
                $components[] = EmbeddedSchema::make('filtersForm');
            }
            if ($workspace['stats'] !== []) {
                $components[] = Grid::make(['default' => 1, 'sm' => 2, 'xl' => 4])
                    ->schema(collect($workspace['stats'])->map(fn ($value, $label) => Stat::make($label, $value))->values()->all());
            }
            if ($workspace['lateExports'] > 0 || $workspace['latePeriods'] > 0) {
                $components[] = Callout::make('Periksa layanan aplikasi')->warning()
                    ->description(trim(($workspace['lateExports'] > 0 ? $workspace['lateExports'].' ekspor belum selesai setelah 15 menit. Periksa antrean dan worker. ' : '')
                        .($workspace['latePeriods'] > 0 ? $workspace['latePeriods'].' periode belum beralih status lebih dari 5 menit setelah jadwal. Periksa scheduler. ' : '')
                        .'Indikator keterlambatan, bukan pemeriksaan langsung status layanan.'));
            }
            if ($workspace['tasks'] !== []) {
                $components[] = Section::make('Pekerjaan dan akses cepat sesuai kewenangan Anda.')->schema([
                    Grid::make(['default' => 1, 'md' => 2, 'xl' => 3])->schema(collect($workspace['tasks'])->map(fn (array $task, int $index) => Group::make([
                        Actions::make([Action::make('workspaceTask'.$index)->label($task['title'])->url($task['url'])
                            ->color(($task['count'] ?? 0) > 0 ? 'primary' : 'gray')->icon($task['icon'])])->fullWidth(),
                        Text::make($task['detail'].(($task['count'] ?? 0) > 0 ? ' '.number_format($task['count'], 0, ',', '.').' perlu ditinjau.' : ''))->size('sm'),
                    ]))->all()),
                ]);
            } else {
                $components[] = EmptyState::make('Belum ada pekerjaan untuk modul yang diaktifkan.')->icon('heroicon-o-clipboard-document-list');
            }

            return [Section::make($workspace['title'])->description($workspace['scopeLabel'] ?? ($workspace['settings']->organization_name ?: null))
                ->icon('heroicon-o-clipboard-document-check')->schema($components)];
        });
    }

    private function workspace(): array
    {
        $settings = ApplicationSetting::current();
        $actor = Auth::guard('web')->user();
        $canReadiness = AssessmentReadiness::canAccess();
        $canMonitor = CompletionProgress::canAccess();
        $canResults = AggregateResultResource::canAccess();
        $canOperate = IssueReviewerAccounts::canAccess() || ProcessResults::canAccess();
        $periods = $this->periods();
        $period = $periods->firstWhere('id', $this->filters['period_id'] ?? null) ?? $periods->first();
        $periodArgs = $period ? ['period' => $period->id] : [];
        $activePeriod = $period && in_array($period->status->value, ['scheduled', 'open'], true) && $period->ends_at > now();
        $published = $canResults ? WorkspacePeriod::published()->visibleTo(Auth::guard('web')->user())->first() : null;
        $stats = [];
        $tasks = [];
        $add = function (string $title, string $detail, string $url, string $icon, ?int $count = null) use (&$tasks): void {
            $tasks[] = compact('title', 'detail', 'url', 'icon', 'count');
        };
        if ($period && $canReadiness) {
            $readiness = app(AssignmentReadiness::class);
            $summary = $readiness->summary($readiness->rows($actor, $period));
            $stats[$activePeriod ? 'Pegawai kurang penilai' : 'Pegawai belum memenuhi minimum pengiriman'] = $summary['people'];
            $add($activePeriod ? 'Periksa kekurangan penilai' : 'Periksa kecukupan pengiriman', $activePeriod ? 'Lihat peserta dan kategori yang masih membutuhkan penugasan aktif.' : 'Lihat peserta yang belum mencapai minimum pengiriman; skor valid diperiksa terpisah.', AssessmentReadiness::getUrl($periodArgs + ['status' => $activePeriod ? 'shortfall' : 'closed_shortfall']), 'heroicon-o-clipboard-document-check', $summary['people']);
        }
        if ($period && $canMonitor) {
            $progress = app(CompletionMonitoring::class)->summary($actor, $period);
            $stats['Penugasan selesai'] = $progress['complete'].' / '.$progress['assignments'];
            if ($activePeriod) {
                $minutes = $progress['remaining_minutes'];
                $stats['Sisa waktu'] = $minutes >= 1440 ? intdiv($minutes, 1440).' hari' : ($minutes >= 60 ? intdiv($minutes, 60).' jam' : $minutes.' menit');
            }
            $add('Tindak lanjuti pengisian', 'Buka penugasan yang belum selesai.', CompletionProgress::getUrl($periodArgs + ['progress' => 'incomplete']), 'heroicon-o-chart-bar', $progress['incomplete']);
        }
        if ($activePeriod && BulkIssueReviewers::canAccess()) {
            $add('Terbitkan akun internal massal', 'Pilih peserta, unit, jabatan atau pegawai tertentu.', BulkIssueReviewers::getUrl($periodArgs), 'heroicon-o-user-plus');
        }
        if (ReviewerAccountResource::canAccess()) {
            $add('Kelola akun dan kredensial', 'Perpanjang akses, reset atau unduh kredensial.', ReviewerAccountResource::getUrl(parameters: $period ? ['filters' => ['assessment_period_id' => ['value' => $period->id]]] : []), 'heroicon-o-key');
        }
        if ($activePeriod && MapReviewers::canAccess()) {
            $add('Mapping penilai', 'Susun pasangan atau koreksi penugasan.', MapReviewers::getUrl($periodArgs), 'heroicon-o-user-group');
        }
        if (ProcessResults::canAccess()) {
            $contextual = ProcessResults::hasPeriodContext($period);
            $count = $contextual
                ? (int) in_array($period->status->value, ['closed', 'finalized'], true)
                : AssessmentPeriod::visibleTo($actor)->whereIn('status', ['closed', 'finalized'])->count();
            $add('Pengolahan dan publikasi', $contextual ? 'Periode: '.$period->name.'.' : 'Periksa semua periode yang siap diolah atau disetujui publikasinya.', ProcessResults::urlForPeriod($period), 'heroicon-o-document-check', $count);
        }
        $reportPeriod = null;
        if ($canResults) {
            $reportPeriod = $period?->isReleased() ? $period : $published;
            if ($reportPeriod) {
                $stats[$reportPeriod->is($period) ? 'Hasil terpublikasi' : 'Hasil publikasi terakhir'] = AggregateResult::published()->visibleTo($actor)->where('assessment_period_id', $reportPeriod->id)->count();
                $add('Analitik unit', 'Hasil publikasi: '.$reportPeriod->name.'.', UnitAnalytics::getUrl(['period' => $reportPeriod->id]), 'heroicon-o-chart-pie');
            }
            $add('Laporan penilaian', 'Buka hasil individu yang telah dipublikasikan.', AggregateResultResource::getUrl(parameters: $reportPeriod ? ['filters' => ['assessment_period_id' => ['value' => $reportPeriod->id]]] : []), 'heroicon-o-document-chart-bar');
        }
        if (DevelopmentPlanResource::canAccess()) {
            $add('Tindak lanjut pengembangan', 'Kelola rencana dan aktivitas pengembangan.', DevelopmentPlanResource::getUrl(), 'heroicon-o-academic-cap');
        }
        if (ReportFiles::canAccess()) {
            $exportArgs = $reportPeriod && $reportPeriod->is($period) && app(ReportCatalog::class)->available($actor, 'aggregates') ? ['type' => 'aggregates', 'period' => $reportPeriod->id]
                : ($period && $canMonitor ? ['type' => 'completion', 'period' => $period->id] : []);
            $add('Ekspor dan unduhan', 'Buat dan unduh dokumen sesuai hak akses.', ReportFiles::getUrl($exportArgs), 'heroicon-o-arrow-down-tray');
        }
        if (AssessmentPeriodResource::canAccess()) {
            $add($period ? 'Kelola periode terpilih' : 'Persiapan periode',
                $period ? 'Periode: '.$period->name.'. Hapus filter untuk melihat seluruh periode.' : 'Atur peserta, instrumen dan jadwal.',
                AssessmentPeriodResource::getUrl(parameters: $period ? ['filters' => ['id' => ['value' => $period->id]]] : []), 'heroicon-o-calendar-days');
        }
        if (InstrumentVersionResource::canAccess()) {
            $add('Versi instrumen', 'Susun dimensi, indikator dan pertanyaan.', InstrumentVersionResource::getUrl(), 'heroicon-o-rectangle-stack');
        }
        if (Settings::canAccess()) {
            $add('Pengaturan sistem', 'Kelola identitas, modul dan konfigurasi aplikasi.', Settings::getUrl(), 'heroicon-o-cog-6-tooth');
        }
        if (AuditEntryResource::canAccess()) {
            $add('Audit aktivitas', 'Tinjau aktivitas administratif.', AuditEntryResource::getUrl(), 'heroicon-o-shield-check');
        }
        $lateExports = 0;
        $latePeriods = 0;
        if ($actor?->hasPermission('system')) {
            $lateExports = ReportExport::delayed()->count();
            $latePeriods = AssessmentPeriod::where(function ($query) {
                $cutoff = now()->subMinutes(5);
                $query->where(fn ($due) => $due->where('status', 'scheduled')->where('starts_at', '<=', $cutoff))
                    ->orWhere(fn ($due) => $due->where('status', 'open')->where('ends_at', '<=', $cutoff));
            })->count();
        }
        $title = $actor?->custom_admin_role_id !== null ? $actor->roleLabel() : match ($actor?->role) {
            AdminRole::SuperAdministrator => 'Pusat Kendali Assessment360',
            AdminRole::HumanResources => 'Ruang Kerja SDM',
            AdminRole::Monitor => 'Pusat Monitoring',
            AdminRole::Analyst => 'Ruang Kerja Analis',
            default => 'Ruang Kerja Penilaian',
        };

        $scopeLabel = $actor?->scope_unit_id !== null ? 'Cakupan akses: '.$actor->scopeUnit?->name.($actor->scope_include_subunits ? ' dan subunit' : '') : null;

        return compact('scopeLabel', 'settings', 'title', 'periods', 'stats', 'tasks', 'lateExports', 'latePeriods');
    }
}
