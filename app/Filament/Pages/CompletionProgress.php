<?php

namespace App\Filament\Pages;

use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Filament\Resources\ReviewerAccountResource;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\PeriodEmployee;
use App\Services\Assessment\CompletionMonitoring;
use App\Services\Assessment\WorkspacePeriod;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class CompletionProgress extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Monitoring Pengisian';

    protected static string|\UnitEnum|null $navigationGroup = 'Pelaksanaan';

    protected static ?int $navigationSort = 240;

    protected string $view = 'filament.pages.completion-progress';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return CompletionMonitoring::allowed(Auth::guard('web')->user());
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $periods = $this->periods();
        $selection = request()->integer('period');
        $this->form->fill(['period_id' => isset($periods[$selection]) ? $selection : array_key_first($periods)]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('followUp')->label('Daftar Penilai Belum Selesai')->icon('heroicon-o-user-group')->color('gray')
                ->visible(fn (): bool => ReviewerAccountResource::canAccess() && in_array($this->selectedPeriod()?->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && $this->selectedPeriod()?->ends_at > now())
                ->url(fn (): string => ReviewerAccountResource::getUrl(parameters: ['filters' => [
                    'assessment_period_id' => ['value' => $this->data['period_id'] ?? null],
                    'completion' => ['value' => 'incomplete'],
                ]])),
            Action::make('readiness')->label('Kesiapan Penugasan')->icon('heroicon-o-clipboard-document-check')
                ->url(fn (): string => AssessmentReadiness::getUrl(['period' => $this->data['period_id'] ?? null])),
            Action::make('processResults')->label('Pengolahan Hasil')->color('gray')->icon('heroicon-o-arrow-right')
                ->visible(fn (): bool => ProcessResults::canAccess() && in_array($this->selectedPeriod()?->status, [PeriodStatus::Closed, PeriodStatus::Processing, PeriodStatus::Finalized, PeriodStatus::Published], true))
                ->url(fn (): string => ProcessResults::urlForPeriod($this->selectedPeriod())),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Periode penilaian')
                ->description('Ringkasan dan grafik mengikuti periode. Filter tabel hanya membatasi daftar penugasan.')
                ->schema([
                    Select::make('period_id')
                        ->helperText('Tampilkan progres pengisian periode terpilih.')
                        ->hintIcon('heroicon-o-information-circle', 'Memilih periode mengganti konteks rekap unit, kategori dan daftar penugasan. Data diambil dari status penugasan, tanpa membuka isi jawaban. Tidak mengubah jadwal atau hasil.')->label('Pilih periode')->options(fn (): array => $this->periods())
                        ->searchable()->preload()->live()->required()
                        ->afterStateUpdated(fn () => $this->resetTable()),
                ]),
        ]);
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table->stackedOnMobile()
            ->heading('Status Penugasan')
            ->description('Akun pseudonim dan status pengisian; identitas penerima dan jawaban tidak ditampilkan.')
            ->query(function (): Builder {
                abort_unless(static::canAccess(), 403);
                $period = $this->selectedPeriod();

                return $period
                    ? app(CompletionMonitoring::class)->assignments(Auth::guard('web')->user(), $period)->with(['reviewerAccount:id,username', 'participant', 'period'])
                    : AssessmentAssignment::query()->whereRaw('1 = 0');
            })
            ->columns([
                TextColumn::make('reviewerAccount.username')->label('Akun Penilai')->searchable()->sortable(),
                TextColumn::make('participant.identity_snapshot.name')->label('Pegawai')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('participant', fn (Builder $people): Builder => $people->where('identity_snapshot->name', 'like', '%'.$search.'%')))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(PeriodEmployee::select('identity_snapshot->name')->whereColumn('period_employees.id', 'assessment_assignments.period_employee_id'), $direction))
                    ->wrap(),
                TextColumn::make('participant.identity_snapshot.unit')->label('Unit Organisasi')->wrap()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('participant', fn (Builder $people): Builder => $people->where('identity_snapshot->unit', 'like', '%'.$search.'%'))),
                TextColumn::make('reviewer_category_id')->label('Kategori')->state(fn (AssessmentAssignment $record): string => $record->categoryLabel())->badge()->color('gray'),
                TextColumn::make('status')->label('Status')->badge()->sortable()
                    ->formatStateUsing(fn (AssignmentStatus $state): string => $state->label())
                    ->color(fn (AssignmentStatus $state): string => match ($state) {
                        AssignmentStatus::Pending => 'gray',
                        AssignmentStatus::Draft => 'warning',
                        AssignmentStatus::Completed => 'success',
                    }),
            ])
            ->filters([
                SelectFilter::make('progress')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring status pengisian.')->hintIcon('heroicon-o-information-circle', 'Belum dimulai, draf dan selesai mengikuti status penugasan. Filter tabel tidak mengubah jumlah penugasan atau rekap keseluruhan.'))->label('Status pengisian')
                    ->options(['incomplete' => 'Belum Selesai (termasuk draf)', 'pending' => 'Belum Diisi', 'draft' => 'Draf', 'completed' => 'Selesai'])
                    ->default(match (request()->query('progress', 'incomplete')) {
                        'all' => null,
                        'completed' => 'completed',
                        default => 'incomplete',
                    })
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'incomplete' => $query->where('status', '!=', AssignmentStatus::Completed->value),
                        'pending', 'draft', 'completed' => $query->where('status', $data['value']),
                        default => $query,
                    }),
                SelectFilter::make('unit')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring berdasarkan unit peserta.')->hintIcon('heroicon-o-information-circle', 'Menggunakan unit pada snapshot peserta periode, bukan unit penerima akun. Kosong berarti seluruh unit pada tabel.'))->label('Unit Organisasi')->searchable()
                    ->options(fn (): array => $this->selectedPeriod() ? Auth::guard('web')->user()->limitParticipantUnits($this->selectedPeriod()->participants()->getQuery())->get(['organizational_unit_id', 'identity_snapshot'])
                        ->mapWithKeys(fn (PeriodEmployee $person): array => [$person->organizational_unit_id => $person->identity_snapshot['unit']])->sort()->all() : [])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(filled($data['value'] ?? null), fn (Builder $assignments): Builder => $assignments->whereHas('participant', fn (Builder $people): Builder => $people->where('organizational_unit_id', $data['value'])))),
                SelectFilter::make('reviewer_category_id')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring kategori penilai.')->hintIcon('heroicon-o-information-circle', 'Menampilkan penugasan kategori terpilih saja. Tidak mengubah pembobotan, mapping atau isi penilaian.'))->label('Kategori Penilai')->searchable()
                    ->options(fn (): array => collect($this->selectedPeriod()?->frozenCategories(Auth::guard('web')->user()) ?? [])->map(fn (array $category): string => $category['name'])->all()),
            ])
            ->deferFilters(false)
            ->poll('60s')
            ->defaultSort('id')
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('Tidak ada penugasan')
            ->emptyStateDescription('Pilih periode atau sesuaikan pencarian dan filter.');
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        return ['period' => $this->selectedPeriod()];
    }

    private function periods(): array
    {
        abort_unless(static::canAccess(), 403);

        return WorkspacePeriod::operational()->visibleTo(Auth::guard('web')->user())->pluck('name', 'id')->all();
    }

    private function selectedPeriod(): ?AssessmentPeriod
    {
        abort_unless(static::canAccess(), 403);
        $id = $this->data['period_id'] ?? null;

        return is_numeric($id) ? AssessmentPeriod::visibleTo(Auth::guard('web')->user())->where('status', '!=', PeriodStatus::Draft->value)->find((int) $id) : null;
    }
}
