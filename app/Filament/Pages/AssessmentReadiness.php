<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\AssignmentReadiness;
use App\Services\Assessment\WorkspacePeriod;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class AssessmentReadiness extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Kesiapan Penugasan';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.assessment-readiness';

    public ?array $data = [];

    private ?Collection $rows = null;

    public static function canAccess(): bool
    {
        return AssignmentReadiness::allowed(Auth::guard('web')->user());
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $periods = $this->periods();
        $id = request()->integer('period');
        $selected = isset($periods[$id]) ? $id : array_key_first($periods);
        $period = $selected ? AssessmentPeriod::find($selected) : null;
        $default = $period && in_array($period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && $period->ends_at > now()
            ? 'shortfall' : 'closed_shortfall';
        $status = request()->query('status', $default);
        $this->form->fill(['period_id' => $selected, 'status' => is_string($status) && isset(AssignmentReadiness::STATUSES[$status]) ? $status : $default]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)->components([
            Select::make('period_id')
                ->helperText('Pilih periode untuk memeriksa kecukupan penugasan.')
                ->hintIcon('heroicon-o-information-circle', 'Menampilkan peserta dan kategori dari snapshot periode. Pemeriksaan membandingkan minimum yang dibekukan dengan respons terkirim dan penugasan yang masih dapat diselesaikan; tidak memproses skor.')->label('Periode')->options(fn (): array => $this->periods())->searchable()->live()->required()->afterStateUpdated(function (): void {
                    $this->data['status'] = null;
                    $this->refreshRows();
                }),
            Select::make('status')
                ->helperText('Saring kondisi kesiapan.')
                ->hintIcon('heroicon-o-information-circle', 'Kekurangan menunjukkan penugasan yang dapat digunakan belum cukup; Menunggu berarti respons masih dapat melengkapi minimum; Minimum pengiriman tercapai berarti jumlah terkirim cukup, bukan jaminan skor valid. Periode berakhir dapat menunjukkan minimum belum tercapai. Filter tidak mengubah data.')->label('Kondisi')->options(AssignmentReadiness::STATUSES)->placeholder('Semua kondisi')->live()->afterStateUpdated(fn () => $this->refreshRows()),
        ]);
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table->stackedOnMobile()->heading('Kecukupan per peserta dan kategori')
            ->description('Kategori berbobot atau memiliki kebijakan hubungan. Target adalah sasaran perencanaan, maksimum membatasi penugasan; bukan syarat rilis skor. Terkirim belum tentu memenuhi syarat skor valid; mesin agregasi tetap memeriksa hasil sebelum publikasi.')
            ->records(function (?string $search, ?string $sortColumn, ?string $sortDirection, int|string $page, int|string|null $recordsPerPage): LengthAwarePaginator {
                $rows = $this->rows()->when(filled($this->data['status'] ?? null), fn (Collection $items): Collection => $items->where('status', $this->data['status']))
                    ->when(filled($search), fn (Collection $items): Collection => $items->filter(fn (array $row): bool => Str::contains(Str::lower($row['participant'].' '.$row['unit'].' '.$row['category']), Str::lower($search))))
                    ->when(in_array($sortColumn, ['participant', 'unit', 'category', 'minimum', 'assigned', 'submitted', 'reachable', 'unavailable', 'gap'], true), fn (Collection $items): Collection => $items->sortBy($sortColumn, SORT_REGULAR, $sortDirection === 'desc'));
                $page = max(1, (int) $page);
                $size = in_array((int) $recordsPerPage, [10, 25, 50, 100], true) ? (int) $recordsPerPage : 25;

                return new LengthAwarePaginator($rows->forPage($page, $size), $rows->count(), $size, $page, ['pageName' => $this->getTablePaginationPageName()]);
            })
            ->columns([
                TextColumn::make('participant')->label('Pegawai')->wrap()->sortable()
                    ->url(fn (array $record): ?string => MapReviewers::canAccess() && $record['status'] === 'shortfall' && $this->selectedPeriod()?->ends_at > now()
                        && in_array($this->selectedPeriod()?->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true)
                        ? MapReviewers::getUrl(['period' => $record['period_id'], 'participant' => $record['participant_id'], 'category' => $record['category_id']]) : null),
                TextColumn::make('unit')->label('Unit')->wrap()->sortable(),
                TextColumn::make('category')->label('Kategori')->wrap()->sortable(),
                TextColumn::make('minimum')->label('Minimum')->sortable(),
                TextColumn::make('target')->label('Target')->placeholder('—')->toggleable(),
                TextColumn::make('maximum')->label('Maksimum')->placeholder('—')->toggleable(),
                TextColumn::make('target_gap')->label('Kurang target')->placeholder('—')->toggleable(),
                TextColumn::make('assigned')->label('Ditugaskan')->sortable(),
                TextColumn::make('submitted')->label('Terkirim')->sortable(),
                TextColumn::make('reachable')->label('Belum selesai, akun aktif')->sortable(),
                TextColumn::make('unavailable')->label('Belum selesai, tidak tersedia')->sortable(),
                TextColumn::make('gap')->label('Kekurangan')->sortable()->color(fn (int $state): string => $state > 0 ? 'danger' : 'success'),
                TextColumn::make('status')->label('Kondisi')->badge()->formatStateUsing(fn (string $state): string => AssignmentReadiness::STATUSES[$state])
                    ->color(fn (string $state): string => match ($state) {
                        'shortfall', 'closed_shortfall' => 'danger', 'waiting' => 'warning', default => 'success'
                    }),
            ])->searchable()->paginated([10, 25, 50, 100])->defaultPaginationPageOption(25)->emptyStateHeading('Tidak ada kelompok pada pilihan ini');
    }

    public function statistics(Schema $schema): Schema
    {
        return $schema->columns(['default' => 1, 'sm' => 2, 'xl' => 4])->components(function (): array {
            $summary = app(AssignmentReadiness::class)->summary($this->rows());
            $active = $this->activePeriod();

            return [
                Stat::make($active ? 'Pegawai kurang penilai' : 'Pegawai di bawah minimum', number_format($summary['people'], 0, ',', '.')),
                Stat::make($active ? 'Tambahan minimal' : 'Kekurangan pengiriman', number_format($summary['missing'], 0, ',', '.')),
                Stat::make('Kelompok menunggu', number_format($summary['waiting'], 0, ',', '.')),
                Stat::make('Minimum pengiriman tercapai', number_format($summary['complete'], 0, ',', '.')),
            ];
        });
    }

    private function activePeriod(): bool
    {
        $period = $this->selectedPeriod();

        return $period && in_array($period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && $period->ends_at > now();
    }

    protected function getViewData(): array
    {
        return ['active' => $this->activePeriod()];
    }

    private function refreshRows(): void
    {
        $this->rows = null;
        $this->resetTable();
    }

    private function rows(): Collection
    {
        abort_unless(static::canAccess(), 403);
        $period = $this->selectedPeriod();

        return $this->rows ??= $period ? app(AssignmentReadiness::class)->rows(Auth::guard('web')->user(), $period) : collect();
    }

    private function selectedPeriod(): ?AssessmentPeriod
    {
        $id = $this->data['period_id'] ?? null;

        return is_numeric($id) ? AssessmentPeriod::visibleTo(Auth::guard('web')->user())->where('status', '!=', PeriodStatus::Draft->value)->find((int) $id) : null;
    }

    private function periods(): array
    {
        abort_unless(static::canAccess(), 403);

        return WorkspacePeriod::operational()->visibleTo(Auth::guard('web')->user())->pluck('name', 'id')->all();
    }
}
