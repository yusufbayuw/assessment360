<?php

namespace App\Filament\Resources\Pages;

use App\Enums\PeriodStatus;
use App\Filament\Resources\AssessmentPeriodResource;
use App\Filament\Support\CategoryPolicyFields;
use App\Filament\Support\ReadOnlyPresentation;
use App\Models\AssessmentPeriod;
use App\Models\Employee;
use App\Models\OrganizationalUnit;
use App\Models\PeriodEmployee;
use App\Models\Position;
use App\Models\ScoringPolicy;
use App\Models\User;
use App\Services\Assessment\ParticipantPlans;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ScoringConfiguration;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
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

        $draft = $period->status === PeriodStatus::Draft;

        return ['period' => $period, 'draft' => $draft];
    }

    public function readinessSummary(Schema $schema): Schema
    {
        return $schema->components(function (): array {
            $period = $this->period();

            return $period->status === PeriodStatus::Draft ? ReadOnlyPresentation::readiness(app(PeriodLifecycle::class)->configurationReadiness($this->actor(), $period)) : [];
        });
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
                SelectFilter::make('organizational_unit_id')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring peserta berdasarkan unit.')->hintIcon('heroicon-o-information-circle', 'Membatasi daftar konfigurasi peserta yang terlihat. Tidak mengubah cakupan atau override peserta.'))->label('Unit')->options(fn (): array => OrganizationalUnit::orderBy('name')->pluck('name', 'id')->all())->searchable()->preload(),
                SelectFilter::make('position_id')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring peserta berdasarkan jabatan.')->hintIcon('heroicon-o-information-circle', 'Membatasi daftar konfigurasi peserta yang terlihat. Tidak memilih versi instrumen atau mengubah jabatan.'))->label('Jabatan')->options(fn (): array => Position::orderBy('name')->pluck('name', 'id')->all())->searchable()->preload(),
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
                    ->schema(fn (PeriodEmployee $record): array => ReadOnlyPresentation::frozenConfiguration($record->scoringConfiguration($period)))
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
            return ['template_id' => $plan->source_policy_id, ...$plan->configuration, 'categories' => ScoringConfiguration::formRows($plan->configuration['categories'])];
        }
        if ($period->scoring_policy_id !== null) {
            $data = app(ParticipantPlans::class)->template($this->actor(), $period->scoring_policy_id);

            return ['template_id' => $period->scoring_policy_id, ...$data, 'categories' => ScoringConfiguration::formRows($data['categories'])];
        }

        return ['template_id' => null, 'missing_policy' => 'strict', 'categories' => []];
    }

    private function fields(): array
    {
        return [
            Select::make('template_id')
                ->hintIcon('heroicon-o-information-circle', 'Memilih template menyalin kategori, bobot, minimum, anonimitas dan kebijakan jawaban ke form override. Anda dapat mengubah hasil salinan sebelum simpan; ini bukan tautan dinamis ke template. Override peserta menggantikan konfigurasi default periode.')->label('Salin dari template (opsional)')->searchable()->preload()->live()
                ->extraAttributes(['data-testid' => 'participant-template-field'])
                ->options(fn (): array => ScoringPolicy::orderBy('name')->pluck('name', 'id')->all())
                ->helperText('Kosongkan untuk membuat konfigurasi bebas. Mengganti template akan menyalin ulang bobot dan kategori.')
                ->afterStateUpdated(function (Set $set, mixed $state): void {
                    if (filled($state)) {
                        $data = app(ParticipantPlans::class)->template($this->actor(), (int) $state);
                        $set('missing_policy', $data['missing_policy']);
                        $set('categories', ScoringConfiguration::formRows($data['categories']));
                    }
                }),
            Select::make('missing_policy')
                ->helperText('Tentukan perlakuan jawaban opsional peserta ini.')
                ->hintIcon('heroicon-o-information-circle', 'Tahan skor membuat indikator tidak lengkap jika pertanyaan aktif berbobot positif kosong. Hitung dari yang tersedia melewati jawaban opsional kosong dan menimbang ulang jawaban yang tersedia. Berlaku untuk override peserta yang dipilih, bukan seluruh periode.')->label('Jawaban Opsional Kosong')->required()->default('strict')
                ->options(['strict' => 'Tahan skor', 'omit_optional' => 'Hitung dari pertanyaan yang tersedia']),
            CategoryPolicyFields::summary(),
            CategoryPolicyFields::repeater('Kategori, Bobot, dan Instrumen', participant: true),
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
