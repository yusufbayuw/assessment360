<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
use App\Enums\ResultStatus;
use App\Filament\Support\ReadOnlyPresentation;
use App\Models\AggregateResult;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\PublishedAnalytics;
use App\Services\Assessment\ReportCatalog;
use App\Services\Assessment\ResultInterpretationPolicy;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class UnitAnalytics extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Analitik Unit';

    protected static string|\UnitEnum|null $navigationGroup = 'Hasil dan Evaluasi';

    protected static ?int $navigationSort = 330;

    protected string $view = 'filament.pages.unit-analytics';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', AggregateResult::class);
    }

    public function mount(): void
    {
        Gate::authorize('viewAny', AggregateResult::class);
        $periods = $this->periods();
        $selection = request()->integer('period');
        $this->form->fill(['period_id' => isset($periods[$selection]) ? $selection : array_key_first($periods)]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Periode publikasi')->description('Hanya hasil yang telah dipublikasikan dan memenuhi aturan kerahasiaan.')
                ->schema([
                    Select::make('period_id')
                        ->helperText('Pilih periode yang sudah dipublikasikan atau diarsipkan.')
                        ->hintIcon('heroicon-o-information-circle', 'Mengubah konteks analitik unit dan ringkasan hasil. Sistem menghitung agregat dari snapshot yang dipublikasikan dan menyembunyikan kelompok kecil sesuai aturan privasi. Pilihan tidak mengubah skor.')->label('Pilih periode')->options(fn (): array => $this->periods())
                        ->searchable()->preload()->live()->required()->afterStateUpdated(fn () => $this->resetTable()),
                ]),
        ]);
    }

    public function table(Table $table): Table
    {
        Gate::authorize('viewAny', AggregateResult::class);

        return $table->heading('Rekap Unit Organisasi')
            ->description(fn (): string => 'Minimum '.ResultInterpretationPolicy::settings($this->selectedPeriod()?->result_interpretation_policy)['unit_minimum'].' peserta per unit; seluruh skor harus tersedia dan sebanding.')
            ->records(function (?string $search, ?string $sortColumn, ?string $sortDirection): Collection {
                Gate::authorize('viewAny', AggregateResult::class);
                $period = $this->selectedPeriod();
                $rows = $period ? app(PublishedAnalytics::class)->unitSummaries(Auth::guard('web')->user(), $period) : collect();

                return $rows->mapWithKeys(fn (array $row, int $index): array => [$index + 1 => $row])
                    ->when(filled($search), fn (Collection $items): Collection => $items->filter(fn (array $row): bool => Str::contains(Str::lower($row['unit']), Str::lower($search))))
                    ->when(in_array($sortColumn, ['unit', 'status', 'score'], true), fn (Collection $items): Collection => $items->sortBy($sortColumn, SORT_REGULAR, $sortDirection === 'desc'));
            })
            ->columns([
                TextColumn::make('unit')->label('Unit Organisasi')->sortable()->wrap(),
                TextColumn::make('status')->label('Status')->badge()->sortable()
                    ->formatStateUsing(fn (string $state): string => ResultStatus::from($state)->label())
                    ->color(fn (string $state): string => $state === ResultStatus::Valid->value ? 'success' : 'gray'),
                TextColumn::make('score')->label('Skor Agregat')->numeric(decimalPlaces: 2)->placeholder('—')->sortable(),
            ])
            ->searchable()->paginated(false)
            ->emptyStateHeading('Belum ada hasil yang dipublikasikan');
    }

    protected function getViewData(): array
    {
        Gate::authorize('viewAny', AggregateResult::class);

        $period = $this->selectedPeriod();

        return ['period' => $period];
    }

    public function reportSummary(Schema $schema): Schema
    {
        return $schema->components(function (): array {
            $period = $this->selectedPeriod();

            return $period ? ReadOnlyPresentation::summary(app(ReportCatalog::class)->summary(Auth::guard('web')->user(), 'period', ['period_id' => $period->id])) : [];
        });
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportPeriod')->label('Ekspor Rekap Periode')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => $this->selectedPeriod() !== null && app(ReportCatalog::class)->available(Auth::guard('web')->user(), 'period'))
                ->url(fn (): string => ReportFiles::getUrl(['type' => 'period', 'period' => $this->selectedPeriod()?->id, 'format' => 'pdf'])),
        ];
    }

    private function periods(): array
    {
        Gate::authorize('viewAny', AggregateResult::class);

        return AssessmentPeriod::visibleTo(Auth::guard('web')->user())->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value])->latest('starts_at')->pluck('name', 'id')->all();
    }

    private function selectedPeriod(): ?AssessmentPeriod
    {
        Gate::authorize('viewAny', AggregateResult::class);
        $id = $this->data['period_id'] ?? null;

        return is_numeric($id) ? AssessmentPeriod::visibleTo(Auth::guard('web')->user())->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value])->find((int) $id) : null;
    }
}
