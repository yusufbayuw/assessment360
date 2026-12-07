<?php

namespace App\Filament\Resources\Pages;

use App\Enums\PeriodStatus;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Models\AssessmentPeriod;
use App\Models\Employee;
use App\Models\InstrumentVersion;
use App\Models\OrganizationalUnit;
use App\Models\PeriodEmployee;
use App\Models\Position;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use App\Models\User;
use App\Services\Assessment\ParticipantPlans;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

class ConfigureParticipants extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = AssessmentPeriodResource::class;

    protected static ?string $title = 'Konfigurasi Peserta Penilaian';

    protected string $view = 'filament.pages.configure-participants';

    #[Locked]
    public int $periodId;

    public function mount(int $period): void
    {
        $this->periodId = $period;
        $this->period();
    }

    public function hydrate(): void
    {
        $this->period();
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    public function period(): AssessmentPeriod
    {
        $period = AssessmentPeriod::findOrFail($this->periodId);
        Gate::forUser($this->actor())->authorize('view', $period);

        return $period;
    }

    protected function getViewData(): array
    {
        $period = $this->period();

        return ['period' => $period, 'draft' => $period->status === PeriodStatus::Draft];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')->label('Kembali ke Periode')->color('gray')
                ->url(AssessmentPeriodResource::getUrl()),
        ];
    }

    public function table(Table $table): Table
    {
        $period = $this->period();
        $isDraft = $period->status === PeriodStatus::Draft;
        if (! $isDraft) {
            return $this->frozenTable($table, $period);
        }
        $eligible = app(ParticipantPlans::class)->eligible($period)->select('employees.id');
        $query = Employee::query()->with([
            'organizationalUnit', 'position',
            'participantPlans' => fn ($query) => $query->where('assessment_period_id', $period->id),
        ]);
        $query->where(fn (Builder $query) => $query->whereIn('employees.id', $eligible)
            ->orWhereHas('participantPlans', fn (Builder $plans) => $plans->where('assessment_period_id', $period->id)));

        return $table->stackedOnMobile()->query($query)
            ->heading($period->name)
            ->description('Pilih peserta melalui filter unit atau jabatan, gunakan tindakan massal, atau atur setiap peserta secara manual.')
            ->columns([
                TextColumn::make('employee_number')->label('Nomor Pegawai')->searchable()->sortable(),
                TextColumn::make('full_name')->label('Nama')->searchable()->sortable(),
                TextColumn::make('organizationalUnit.name')->label('Unit')->sortable()->searchable(),
                TextColumn::make('position.name')->label('Jabatan')->sortable()->searchable(),
                TextColumn::make('configuration')->label('Konfigurasi')->badge()
                    ->state(fn (Employee $record): string => $record->participantPlans->isNotEmpty() ? 'Khusus peserta' : ($period->scoring_policy_id === null ? 'Belum diatur' : 'Default periode'))
                    ->color(fn (string $state): string => match ($state) {
                        'Belum diatur' => 'warning',
                        'Khusus peserta', 'Dibekukan' => 'success',
                        default => 'gray',
                    }),
            ])->filters([
                SelectFilter::make('organizational_unit_id')->label('Unit')->options(fn (): array => OrganizationalUnit::orderBy('name')->pluck('name', 'id')->all())->searchable()->preload(),
                SelectFilter::make('position_id')->label('Jabatan')->options(fn (): array => Position::orderBy('name')->pluck('name', 'id')->all())->searchable()->preload(),
            ])->recordActions([
                Action::make('configure')->label('Atur')->icon('heroicon-o-adjustments-horizontal')
                    ->visible(fn (): bool => $this->editable())
                    ->fillForm(fn (Employee $record): array => $this->initialData($record))
                    ->schema(fn (): array => $this->fields())
                    ->modalHeading('Konfigurasi khusus peserta')
                    ->modalSubmitActionLabel('Simpan konfigurasi')
                    ->action(fn (Employee $record, array $data) => $this->save([$record->id], $data)),
                Action::make('reset')->label('Kembali ke default')->color('gray')
                    ->visible(fn (Employee $record): bool => $this->editable() && $record->participantPlans->isNotEmpty())
                    ->requiresConfirmation()->modalDescription('Hapus override peserta. Jika tidak ada template default, peserta perlu dikonfigurasi ulang.')
                    ->action(fn (Employee $record) => $this->resetPlans([$record->id])),
            ])->toolbarActions([
                BulkAction::make('configureSelected')->label('Terapkan konfigurasi')->icon('heroicon-o-adjustments-horizontal')
                    ->visible(fn (): bool => $this->editable())
                    ->fillForm(fn (): array => $this->initialData())
                    ->schema(fn (): array => $this->fields())
                    ->modalHeading('Terapkan pada semua peserta yang dipilih')
                    ->modalDescription('Konfigurasi ini menggantikan override seluruh peserta terpilih. Template tidak wajib dan isi dapat disesuaikan.')
                    ->modalSubmitActionLabel('Terapkan')->action(fn (Collection $records, array $data) => $this->save($records->modelKeys(), $data))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('resetSelected')->label('Reset ke default')->visible(fn (): bool => $this->editable())
                    ->requiresConfirmation()
                    ->action(fn (Collection $records) => $this->resetPlans($records->modelKeys()))->deselectRecordsAfterCompletion(),
            ])->defaultSort('full_name')->paginated([10, 25, 50, 100])->defaultPaginationPageOption(25);
    }

    private function frozenTable(Table $table, AssessmentPeriod $period): Table
    {
        return $table->stackedOnMobile()->query($period->participants()->getQuery())
            ->heading($period->name)
            ->columns([
                TextColumn::make('identity_snapshot.number')->label('Nomor Pegawai')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('identity_snapshot->number', 'like', '%'.$search.'%')),
                TextColumn::make('identity_snapshot.name')->label('Nama')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('identity_snapshot->name', 'like', '%'.$search.'%')),
                TextColumn::make('identity_snapshot.unit')->label('Unit'),
                TextColumn::make('identity_snapshot.position')->label('Jabatan'),
            ])->recordActions([
                Action::make('frozen')->label('Lihat konfigurasi beku')
                    ->modalHeading('Konfigurasi penilaian yang dibekukan')
                    ->modalContent(fn (PeriodEmployee $record) => view('filament.participant-configuration', ['configuration' => $record->scoringConfiguration($period)]))
                    ->modalSubmitAction(false),
            ])->paginated([10, 25, 50, 100])->defaultPaginationPageOption(25);
    }

    private function editable(): bool
    {
        return Gate::forUser($this->actor())->allows('update', $this->period());
    }

    private function initialData(?Employee $record = null): array
    {
        $period = $this->period();
        $plan = $record === null ? null : $period->participantPlans()->where('employee_id', $record->id)->first();
        if ($plan !== null) {
            return ['template_id' => $plan->source_policy_id, ...$plan->configuration];
        }
        if ($period->scoring_policy_id !== null) {
            return ['template_id' => $period->scoring_policy_id, ...app(ParticipantPlans::class)->template($this->actor(), $period->scoring_policy_id)];
        }

        return ['template_id' => null, 'missing_policy' => 'strict', 'categories' => []];
    }

    private function fields(): array
    {
        return [
            Select::make('template_id')->label('Salin dari template (opsional)')->searchable()->preload()->live()
                ->extraAttributes(['data-testid' => 'participant-template-field'])
                ->options(fn (): array => ScoringPolicy::orderBy('name')->pluck('name', 'id')->all())
                ->helperText('Kosongkan untuk membuat konfigurasi bebas. Mengganti template akan menyalin ulang bobot dan kategori.')
                ->afterStateUpdated(function (Set $set, mixed $state): void {
                    if (filled($state)) {
                        $data = app(ParticipantPlans::class)->template($this->actor(), (int) $state);
                        $set('missing_policy', $data['missing_policy']);
                        $set('categories', $data['categories']);
                    }
                }),
            Select::make('missing_policy')->label('Jawaban Opsional Kosong')->required()->default('strict')
                ->options(['strict' => 'Tahan skor', 'omit_optional' => 'Hitung dari pertanyaan yang tersedia']),
            Repeater::make('categories')->label('Kategori, Bobot, dan Instrumen')->minItems(1)->maxItems(30)->columns(2)->addActionLabel('Tambah kategori penilai')->schema([
                Select::make('reviewer_category_id')->label('Kategori')->required()->distinct()->searchable()->preload()
                    ->extraAttributes(['data-testid' => 'participant-category-field'])
                    ->options(fn (): array => ReviewerCategory::where('active', true)->orderBy('name')->pluck('name', 'id')->all()),
                TextInput::make('weight')->label('Bobot (%)')->numeric()->minValue(0)->maxValue(100)->required()
                    ->extraInputAttributes(['data-testid' => 'participant-category-weight']),
                TextInput::make('minimum')->label('Minimum penilai')->integer()->minValue(1)->maxValue(1000)->default(3)->required()
                    ->helperText('Minimal 3 untuk kategori anonim. Penilaian diri berbobot 0 dan minimum 1.'),
                Select::make('instrument_version_id')->label('Versi Instrumen')->searchable()->preload()
                    ->helperText('Kosongkan hanya jika aturan instrumen default untuk jabatan dan kategori sudah tersedia.')
                    ->options(fn (): array => InstrumentVersion::with('instrumentTemplate')->orderByDesc('id')->get()
                        ->mapWithKeys(fn (InstrumentVersion $version): array => [$version->id => $version->instrumentTemplate->name.' v'.$version->version])->all()),
            ])->columnSpanFull(),
        ];
    }

    private function save(array $ids, array $data): void
    {
        $count = app(ParticipantPlans::class)->save($this->actor(), $this->periodId, $ids, $data, filled($data['template_id'] ?? null) ? (int) $data['template_id'] : null);
        Notification::make()->success()->title("Konfigurasi {$count} peserta tersimpan")->send();
    }

    private function resetPlans(array $ids): void
    {
        $count = app(ParticipantPlans::class)->reset($this->actor(), $this->periodId, $ids);
        Notification::make()->success()->title("Override {$count} peserta dihapus")->send();
    }

    private function actor(): User
    {
        return Auth::guard('web')->user();
    }
}
