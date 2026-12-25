<?php

namespace App\Filament\Pages;

use App\Enums\AdminRole;
use App\Enums\PeriodStatus;
use App\Enums\PublicationApprovalPolicy;
use App\Filament\Resources\AggregateResultResource;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Filament\Resources\AuditEntryResource;
use App\Filament\Resources\DevelopmentPlanResource;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\InstrumentVersionResource;
use App\Filament\Resources\OrganizationalUnitResource;
use App\Filament\Resources\PositionResource;
use App\Filament\Resources\ReviewerAccountResource;
use App\Filament\Resources\ReviewerCategoryResource;
use App\Filament\Resources\ScoringPolicyResource;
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
use Filament\Support\Enums\FontWeight;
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

        $actor = Auth::guard('web')->user();
        $periods = $operational ? WorkspacePeriod::operational()->visibleTo($actor)->limit(200)->get()
            : (AggregateResultResource::canAccess() ? WorkspacePeriod::published()->visibleTo($actor)->limit(200)->get() : collect());

        // Drafts are configuration context, never operational assignment context.
        if (AssessmentPeriodResource::canAccess()) {
            $periods = $periods->concat(AssessmentPeriod::query()->visibleTo($actor)
                ->where('status', PeriodStatus::Draft)->latest('starts_at')->latest('id')->limit(200)->get());
            // Configuration-only actors may still inspect their existing periods.
            if (! $operational) {
                $periods = $periods->concat(WorkspacePeriod::operational()->visibleTo($actor)->limit(200)->get())->unique('id');
            }
        }

        return $periods;
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('period_id')->label('Periode Penilaian')
                ->options(fn (): array => $this->periods()->mapWithKeys(fn (AssessmentPeriod $period): array => [$period->id => $period->name.' · '.$period->status->label()])->all())
                ->searchable()->live()->selectablePlaceholder(false)
                ->helperText('Pilih periode untuk melihat pekerjaan yang relevan.')
                ->hintIcon('heroicon-o-information-circle', 'Pilihan ini hanya mengubah ringkasan dan tautan di dashboard. Tidak mengubah jadwal atau status periode.')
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
            if ($workspace['stage'] !== null) {
                $components[] = Grid::make(['default' => 2, 'md' => 4])->schema(
                    collect(['Persiapan', 'Pelaksanaan', 'Hasil dan Evaluasi', 'Pengembangan'])
                        ->map(fn (string $stage) => Text::make($stage.($stage === $workspace['stage'] ? ' (saat ini)' : ''))
                            ->color($stage === $workspace['stage'] ? 'primary' : 'gray')
                            ->weight($stage === $workspace['stage'] ? FontWeight::SemiBold : FontWeight::Normal))->all()
                );
            }
            if ($workspace['guidance'] !== null) {
                $primary = $workspace['primary'];
                $components[] = Section::make('Pekerjaan berikutnya')->schema([
                    Text::make($workspace['guidance']),
                    ...($primary !== null ? [Text::make($primary['detail'].(($primary['count'] ?? 0) > 0 ? ' '.number_format($primary['count'], 0, ',', '.').' perlu ditinjau.' : ''))->size('sm')] : []),
                    ...($primary !== null ? [Actions::make([
                        Action::make('workspacePrimary')->label($primary['title'])->url($primary['url'])->icon($primary['icon']),
                    ])] : []),
                ]);
            }
            if ($workspace['onboarding'] !== []) {
                $components[] = Section::make('Panduan memulai penilaian')->description('Ikuti urutan berikut sesuai kewenangan Anda.')->schema(
                    collect($workspace['onboarding'])->map(fn (array $task, string $key) => Group::make([
                        Text::make($task['detail'])->size('sm'),
                        Actions::make([Action::make('onboarding'.$key)->label($task['title'])->url($task['url'])->color('gray')->icon($task['icon'])]),
                    ]))->values()->all()
                );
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
                $groups = collect($workspace['tasks'])->groupBy('group', preserveKeys: true);
                $components[] = Section::make('Akses cepat')->schema($groups->map(fn (Collection $tasks, string $group) => Group::make([
                    Text::make($group)->weight(FontWeight::SemiBold),
                    Grid::make(['default' => 1, 'md' => 2, 'xl' => 3])->schema($tasks->map(fn (array $task, string $key) => Group::make([
                        Actions::make([Action::make('workspaceTask'.$key)->label($task['title'])->url($task['url'])
                            ->color('gray')->icon($task['icon'])])->fullWidth(),
                        Text::make($task['detail'].(($task['count'] ?? 0) > 0 ? ' '.number_format($task['count'], 0, ',', '.').' perlu ditinjau.' : ''))->size('sm'),
                    ]))->values()->all()),
                ]))->values()->all());
            } elseif ($workspace['primary'] === null && $workspace['onboarding'] === []) {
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
        $periods = $this->periods();
        $period = $periods->firstWhere('id', $this->filters['period_id'] ?? null) ?? $periods->first();
        $periodArgs = $period ? ['period' => $period->id] : [];
        $operationalPeriod = $period && $period->status !== PeriodStatus::Draft;
        $activePeriod = $period && in_array($period->status->value, ['scheduled', 'open'], true) && $period->ends_at > now();
        $published = $canResults ? WorkspacePeriod::published()->visibleTo(Auth::guard('web')->user())->first() : null;
        $stats = [];
        $tasks = [];
        $add = function (string $key, string $group, string $title, string $detail, string $url, string $icon, ?int $count = null) use (&$tasks): void {
            $tasks[$key] = compact('group', 'title', 'detail', 'url', 'icon', 'count');
        };
        if ($operationalPeriod && $canReadiness) {
            $readiness = app(AssignmentReadiness::class);
            $summary = $readiness->summary($readiness->rows($actor, $period));
            $stats[$activePeriod ? 'Pegawai kurang penilai' : 'Pegawai belum memenuhi minimum pengiriman'] = $summary['people'];
            $add('readiness', 'Pelaksanaan', $activePeriod ? 'Periksa kekurangan penilai' : 'Periksa kecukupan pengiriman', $activePeriod ? 'Lihat peserta dan kategori yang masih membutuhkan penugasan aktif.' : 'Lihat peserta yang belum mencapai minimum pengiriman; skor valid diperiksa terpisah.', AssessmentReadiness::getUrl($periodArgs + ['status' => $activePeriod ? 'shortfall' : 'closed_shortfall']), 'heroicon-o-clipboard-document-check', $summary['people']);
        }
        if ($operationalPeriod && $canMonitor) {
            $progress = app(CompletionMonitoring::class)->summary($actor, $period);
            $stats['Penugasan selesai'] = $progress['complete'].' / '.$progress['assignments'];
            if ($activePeriod) {
                $minutes = $progress['remaining_minutes'];
                $stats['Sisa waktu'] = $minutes >= 1440 ? intdiv($minutes, 1440).' hari' : ($minutes >= 60 ? intdiv($minutes, 60).' jam' : $minutes.' menit');
            }
            $add('monitor', 'Pelaksanaan', 'Tindak lanjuti pengisian', 'Buka penugasan yang belum selesai.', CompletionProgress::getUrl($periodArgs + ['progress' => 'incomplete']), 'heroicon-o-chart-bar', $progress['incomplete']);
        }
        if ($activePeriod && BulkIssueReviewers::canAccess()) {
            $add('bulk', 'Pelaksanaan', 'Terbitkan akun internal massal', 'Pilih peserta, unit, jabatan atau pegawai tertentu.', BulkIssueReviewers::getUrl($periodArgs), 'heroicon-o-user-plus');
        }
        if (ReviewerAccountResource::canAccess()) {
            $add('accounts', 'Pelaksanaan', 'Kelola akun dan kredensial', 'Perpanjang akses, reset atau unduh kredensial.', ReviewerAccountResource::getUrl(parameters: $operationalPeriod ? ['filters' => ['assessment_period_id' => ['value' => $period->id]]] : []), 'heroicon-o-key');
        }
        if ($activePeriod && MapReviewers::canAccess()) {
            $add('mapping', 'Pelaksanaan', 'Atur Penugasan Penilai', 'Susun pasangan atau koreksi penugasan.', MapReviewers::getUrl($periodArgs), 'heroicon-o-user-group');
        }
        if (ProcessResults::canAccess()) {
            $contextual = ProcessResults::hasPeriodContext($period);
            $count = $contextual
                ? (int) in_array($period->status->value, ['closed', 'finalized'], true)
                : AssessmentPeriod::visibleTo($actor)->whereIn('status', ['closed', 'finalized'])->count();
            $add('process', 'Hasil dan Evaluasi', 'Pengolahan dan publikasi', $contextual ? 'Periode: '.$period->name.'.' : 'Periksa semua periode yang siap diolah atau disetujui publikasinya.', ProcessResults::urlForPeriod($period), 'heroicon-o-document-check', $count);
        }
        $reportPeriod = null;
        if ($canResults) {
            $reportPeriod = $period?->isReleased() ? $period : $published;
            if ($reportPeriod) {
                $stats[$reportPeriod->is($period) ? 'Hasil terpublikasi' : 'Hasil publikasi terakhir'] = AggregateResult::published()->visibleTo($actor)->where('assessment_period_id', $reportPeriod->id)->count();
                $add('analytics', 'Hasil dan Evaluasi', 'Analitik unit', 'Hasil publikasi: '.$reportPeriod->name.'.', UnitAnalytics::getUrl(['period' => $reportPeriod->id]), 'heroicon-o-chart-pie');
            }
            $add('reports', 'Hasil dan Evaluasi', 'Laporan penilaian', $reportPeriod ? 'Hasil publikasi: '.$reportPeriod->name.'.' : 'Buka hasil individu yang telah dipublikasikan.', AggregateResultResource::getUrl(parameters: $reportPeriod ? ['filters' => ['assessment_period_id' => ['value' => $reportPeriod->id]]] : []), 'heroicon-o-document-chart-bar');
        }
        if (DevelopmentPlanResource::canAccess()) {
            $add('development', 'Pengembangan', 'Tindak lanjut pengembangan', 'Kelola rencana dan aktivitas pengembangan.', DevelopmentPlanResource::getUrl(), 'heroicon-o-academic-cap');
        }
        if (ReportFiles::canAccess()) {
            $exportArgs = $reportPeriod && $reportPeriod->is($period) && app(ReportCatalog::class)->available($actor, 'aggregates') ? ['type' => 'aggregates', 'period' => $reportPeriod->id]
                : ($operationalPeriod && $canMonitor ? ['type' => 'completion', 'period' => $period->id] : []);
            $add('exports', 'Alat bantu dan sistem', 'Ekspor dan unduhan', 'Buat dan unduh dokumen sesuai hak akses.', ReportFiles::getUrl($exportArgs), 'heroicon-o-arrow-down-tray');
        }
        if (AssessmentPeriodResource::canAccess()) {
            $add('period', 'Persiapan', $period ? 'Kelola periode terpilih' : 'Persiapan periode',
                $period ? 'Periode: '.$period->name.'. Hapus filter untuk melihat seluruh periode.' : 'Atur peserta, instrumen dan jadwal.',
                AssessmentPeriodResource::getUrl(parameters: $period ? ['filters' => ['id' => ['value' => $period->id]]] : []), 'heroicon-o-calendar-days');
        }
        if (InstrumentVersionResource::canAccess()) {
            $add('instrument', 'Persiapan', 'Instrumen Penilaian', 'Susun dimensi, indikator dan pertanyaan.', InstrumentVersionResource::getUrl(), 'heroicon-o-rectangle-stack');
        }
        if (Settings::canAccess()) {
            $add('settings', 'Alat bantu dan sistem', 'Pengaturan sistem', 'Kelola identitas, modul dan konfigurasi aplikasi.', Settings::getUrl(), 'heroicon-o-cog-6-tooth');
        }
        if (AuditEntryResource::canAccess()) {
            $add('audit', 'Alat bantu dan sistem', 'Audit aktivitas', 'Tinjau aktivitas administratif.', AuditEntryResource::getUrl(), 'heroicon-o-shield-check');
        }
        $stage = match ($period?->status) {
            PeriodStatus::Draft, PeriodStatus::Scheduled => 'Persiapan',
            PeriodStatus::Open => 'Pelaksanaan',
            PeriodStatus::Closed, PeriodStatus::Processing, PeriodStatus::Finalized,
            PeriodStatus::Published, PeriodStatus::Archived => 'Hasil dan Evaluasi',
            default => null,
        };
        $guidance = match ($period?->status) {
            PeriodStatus::Draft => 'Periode masih draf. Lengkapi konfigurasi dan periksa Kesiapan Konfigurasi sebelum menjadwalkan.',
            PeriodStatus::Scheduled => $activePeriod ? 'Periode terjadwal. Siapkan akun, penugasan, dan kecukupan penilai sebelum pengisian.' : 'Jadwal penilaian telah berlalu. Periksa pengiriman dan status periode.',
            PeriodStatus::Open => $activePeriod ? 'Penilaian sedang berlangsung. Pantau pengisian dan tindak lanjuti penugasan yang belum selesai.' : 'Tenggat pengisian sudah berlalu. Periksa pengiriman dan status periode.',
            PeriodStatus::Closed => 'Pengisian ditutup. Periksa kecukupan pengiriman dan kesiapan pengolahan hasil.',
            PeriodStatus::Processing => 'Hasil sedang diproses. Tinjau perkembangan pengolahan sebelum publikasi.',
            PeriodStatus::Finalized => $period->approval_return_reason !== null && $period->publication_policy === PublicationApprovalPolicy::MakerChecker
                ? 'Hasil memerlukan klarifikasi sebelum publikasi dilanjutkan.'
                : 'Hasil difinalisasi. Tinjau status dan ketentuan publikasi sesuai kewenangan Anda.',
            PeriodStatus::Published, PeriodStatus::Archived => $period->isReleased()
                ? 'Hasil telah dipublikasikan dan berlaku. Tinjau laporan dan tindak lanjut sesuai kewenangan Anda.'
                : 'Hasil periode ini tidak berlaku untuk digunakan. Status: '.$period->result_validity->label().'.',
            default => isset($tasks['period']) ? 'Belum ada periode penilaian dalam ruang kerja Anda. Mulai dari panduan persiapan.' : 'Belum ada periode penilaian yang tersedia sesuai cakupan dan kewenangan Anda.',
        };
        $candidates = match ($period?->status) {
            PeriodStatus::Draft => ['period'],
            PeriodStatus::Scheduled => ! $activePeriod ? ['readiness', 'monitor', 'period'] : (($tasks['readiness']['count'] ?? 0) > 0 ? ['readiness', 'bulk', 'mapping', 'monitor', 'accounts', 'period'] : ['bulk', 'mapping', 'readiness', 'monitor', 'accounts', 'period']),
            PeriodStatus::Open => ! $activePeriod ? ['readiness', 'monitor', 'period'] : ['monitor', 'readiness', 'mapping', 'bulk', 'accounts', 'period'],
            PeriodStatus::Closed, PeriodStatus::Processing, PeriodStatus::Finalized => ['process', 'readiness', 'monitor', 'period'],
            PeriodStatus::Published, PeriodStatus::Archived => $period->isReleased() ? ['reports', 'analytics', 'development'] : ['process'],
            default => [],
        };
        // If no authorized contextual action exists, present guidance without an unrelated CTA.
        $primary = null;
        foreach ($candidates as $key) {
            if (isset($tasks[$key])) {
                $primary = $tasks[$key];
                unset($tasks[$key]);
                break;
            }
        }
        $onboarding = [];
        if ($period === null && isset($tasks['period'])) {
            foreach ([
                'units' => [OrganizationalUnitResource::class, 'Unit organisasi', 'Siapkan unit organisasi.'],
                'positions' => [PositionResource::class, 'Jabatan', 'Lengkapi jabatan pegawai.'],
                'employees' => [EmployeeResource::class, 'Pegawai', 'Lengkapi data pegawai.'],
                'categories' => [ReviewerCategoryResource::class, 'Kategori penilai', 'Tentukan kategori penilai.'],
                'instrument' => [InstrumentVersionResource::class, 'Instrumen Penilaian', 'Susun instrumen, dimensi, indikator dan pertanyaan.'],
                'scoring' => [ScoringPolicyResource::class, 'Kebijakan Skor', 'Periksa aturan perhitungan skor.'],
                'period' => [AssessmentPeriodResource::class, 'Persiapan periode', 'Atur peserta, instrumen dan jadwal. Buka Kesiapan Konfigurasi sebelum menjadwalkan.'],
            ] as $key => [$resource, $title, $detail]) {
                if ($resource::canAccess()) {
                    $onboarding[$key] = ['title' => $title, 'detail' => $detail, 'url' => $resource::getUrl(), 'icon' => 'heroicon-o-arrow-right'];
                    unset($tasks[$key]);
                }
            }
        }
        // Keep group order aligned to the assessment lifecycle.
        $groupOrder = ['Persiapan', 'Pelaksanaan', 'Hasil dan Evaluasi', 'Pengembangan', 'Alat bantu dan sistem'];
        $tasks = collect($tasks)->sortBy(fn (array $task) => array_search($task['group'], $groupOrder, true))->all();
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

        return compact('scopeLabel', 'settings', 'title', 'periods', 'stats', 'tasks', 'stage', 'guidance', 'primary', 'onboarding', 'lateExports', 'latePeriods');
    }
}
