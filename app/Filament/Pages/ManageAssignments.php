<?php

namespace App\Filament\Pages;

use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Models\AssessmentAssignment;
use App\Models\PeriodEmployee;
use App\Models\ReviewerAccount;
use App\Services\Assessment\AdministrativeMasterData;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\WorkspacePeriod;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ManageAssignments extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Penugasan yang Sudah Dibuat';

    protected static string|\UnitEnum|null $navigationGroup = 'Pelaksanaan';

    protected static ?int $navigationSort = 235;

    protected string $view = 'filament.pages.manage-assignments';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Gate::allows('create', AssessmentAssignment::class);
    }

    public function mount(): void
    {
        Gate::authorize('create', AssessmentAssignment::class);
        $periods = $this->periods();
        $period = request()->integer('period');
        $reviewer = request()->integer('reviewer');
        $this->form->fill([
            'period_id' => isset($periods[$period]) ? $period : array_key_first($periods),
            'reviewer_id' => $reviewer && ReviewerAccount::where('assessment_period_id', $period)->whereKey($reviewer)->exists() ? $reviewer : null,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)->components([
            Select::make('period_id')
                ->helperText('Pilih periode untuk melihat dan mengoreksi penugasan.')
                ->hintIcon('heroicon-o-information-circle', 'Pergantian periode menghapus pilihan akun sebelumnya dan menyegarkan tabel. Koreksi hanya tersedia pada periode yang mengizinkan perubahan dan untuk penugasan yang belum terkirim.')->label('Periode')->options(fn (): array => $this->periods())->searchable()->preload()->live()
                ->afterStateUpdated(function (Set $set): void {
                    $set('reviewer_id', null);
                    $this->resetTable();
                }),
            Select::make('reviewer_id')
                ->helperText('Opsional, saring berdasarkan akun pada periode ini.')
                ->hintIcon('heroicon-o-information-circle', 'Mempersempit daftar penugasan berdasarkan username akun. Kosong berarti seluruh penugasan periode. Ini filter, bukan penggantian penilai.')->label('Akun Penilai (opsional)')->searchable()->preload()->live()
                ->options(fn (Get $get): array => ReviewerAccount::where('assessment_period_id', $get('period_id'))->orderBy('username')->pluck('username', 'id')->all())
                ->afterStateUpdated(fn () => $this->resetTable()),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('map')->label('Tambah Penugasan')->icon('heroicon-o-plus')
                ->url(fn (): string => MapReviewers::getUrl(['period' => $this->data['period_id'] ?? null, 'reviewer' => $this->data['reviewer_id'] ?? null])),
        ];
    }

    public function table(Table $table): Table
    {
        Gate::authorize('create', AssessmentAssignment::class);

        return $table->stackedOnMobile()
            ->query(function (): Builder {
                Gate::authorize('create', AssessmentAssignment::class);

                return AssessmentAssignment::query()
                    ->where('assessment_period_id', $this->data['period_id'] ?? null)
                    ->when(filled($this->data['reviewer_id'] ?? null), fn (Builder $query) => $query->where('reviewer_account_id', $this->data['reviewer_id']))
                    ->with(['period', 'participant', 'reviewerAccount:id,username']);
            })
            ->heading('Daftar Penugasan')
            ->description('Koreksi penugasan belum terkirim. Draf yang diganti atau dibatalkan akan dibuang tanpa membaca isinya.')
            ->columns([
                TextColumn::make('reviewerAccount.username')->label('Akun Penilai')->searchable()->sortable(),
                TextColumn::make('participant.identity_snapshot.name')->label('Pegawai yang Dinilai')->wrap()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('participant', fn (Builder $person): Builder => $person->where('identity_snapshot->name', 'like', '%'.$search.'%'))),
                TextColumn::make('participant.identity_snapshot.unit')->label('Unit')->wrap(),
                TextColumn::make('reviewer_category_id')->label('Kategori')->state(fn (AssessmentAssignment $record): string => $record->categoryLabel()),
                TextColumn::make('status')->label('Status')->badge()->sortable()
                    ->formatStateUsing(fn (AssignmentStatus $state): string => $state->label())
                    ->color(fn (AssignmentStatus $state): string => match ($state) {
                        AssignmentStatus::Pending => 'gray', AssignmentStatus::Draft => 'warning', AssignmentStatus::Completed => 'success',
                    }),
            ])
            ->filters([
                SelectFilter::make('status')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring tahap pengisian.')->hintIcon('heroicon-o-information-circle', 'Draf dan belum dimulai dapat dikoreksi sesuai periode; penugasan selesai tidak dapat dibatalkan atau diganti. Filter tidak menjalankan koreksi.'))->label('Status')->options(collect(AssignmentStatus::cases())->mapWithKeys(fn (AssignmentStatus $status): array => [$status->value => $status->label()])->all()),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('replace')->label('Koreksi Penugasan')->icon('heroicon-o-pencil-square')
                        ->visible(fn (AssessmentAssignment $record): bool => $this->correctable($record))
                        ->fillForm(fn (AssessmentAssignment $record): array => [
                            ...$record->only(['reviewer_account_id', 'period_employee_id', 'reviewer_category_id']), 'revision' => $record->revision,
                        ])
                        ->schema(fn (AssessmentAssignment $record): array => [
                            Select::make('reviewer_account_id')
                                ->helperText('Pilih akun pengganti yang masih dapat digunakan.')
                                ->hintIcon('heroicon-o-information-circle', 'Akun harus berasal dari periode yang sama dan belum dicabut atau kedaluwarsa. Penggantian membuat penugasan dengan ID baru, tidak memindahkan isi draf lama. Pasangan penilai–pegawai yang sudah ada tidak boleh diduplikasi.')->label('Akun Penilai Pengganti')->required()->searchable()->preload()
                                ->options(fn (): array => ReviewerAccount::where('assessment_period_id', $record->assessment_period_id)->whereNull('revoked_at')
                                    ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderBy('username')->pluck('username', 'id')->all()),
                            Select::make('period_employee_id')
                                ->helperText('Pilih peserta tujuan koreksi.')
                                ->hintIcon('heroicon-o-information-circle', 'Hanya peserta yang dibekukan dalam periode. Jika peserta diganti, pilih kategori yang sesuai dengan konfigurasi peserta baru. Draf lama dibuang, penilai harus mengisi ulang.')->label('Pegawai yang Dinilai')->required()->searchable()->preload()->live()
                                ->options(fn (): array => $record->period->participants()->get()->mapWithKeys(fn (PeriodEmployee $person): array => [$person->id => $person->identity_snapshot['name'].' · '.$person->identity_snapshot['unit']])->all()),
                            Select::make('reviewer_category_id')
                                ->helperText('Pilih kategori yang berlaku bagi peserta tujuan.')
                                ->hintIcon('heroicon-o-information-circle', 'Kategori harus tersedia pada konfigurasi beku peserta dan memiliki versi instrumen. Penilaian diri wajib memakai akun internal milik peserta; kategori non-diri tidak boleh untuk pasangan diri sendiri.')->label('Kategori')->required()->searchable()->preload()
                                ->options(function (Get $get) use ($record): array {
                                    $participant = $record->period->participants()->find($get('period_employee_id'));

                                    return collect($participant?->scoringConfiguration($record->period)['categories'] ?? [])->map(fn (array $category): string => $category['name'])->all();
                                }),
                            TextInput::make('exception_reason')->label('Alasan pengecualian hubungan (opsional)')
                                ->helperText('Hanya Administrator Sistem jika kebijakan mengizinkan. Maksimum tetap berlaku.')
                                ->maxLength(500)->visible(fn (): bool => Auth::guard('web')->user()?->hasPermission('system') ?? false),
                            ...$this->correctionFields(),
                        ])->modalDescription('Penugasan lama diganti dengan ID baru. Draf lama dibuang; penilai harus mengisi ulang. Penilaian terkirim tidak dapat diubah.')
                        ->action(fn (AssessmentAssignment $record, array $data) => $this->correct($record, $data, true)),
                    Action::make('cancel')->label('Batalkan Penugasan')->color('danger')->icon('heroicon-o-trash')
                        ->visible(fn (AssessmentAssignment $record): bool => $this->correctable($record))
                        ->fillForm(fn (AssessmentAssignment $record): array => ['revision' => $record->revision])
                        ->schema($this->correctionFields())->modalDescription('Batalkan penugasan dan buang draf yang belum dikirim. Tidak menghapus akun penilai atau penilaian terkirim.')
                        ->action(fn (AssessmentAssignment $record, array $data) => $this->correct($record, $data, false)),
                ])->label('Koreksi')->button()->color('gray')->visible(fn (AssessmentAssignment $record): bool => $this->correctable($record)),
            ])
            ->defaultSort('id', 'desc')->paginated([10, 25, 50, 100])->emptyStateHeading('Belum ada penugasan pada pilihan ini');
    }

    private function correctionFields(): array
    {
        return [
            Hidden::make('revision')->required(),
            Select::make('reason')
                ->helperText('Catat alasan koreksi atau pembatalan.')
                ->hintIcon('heroicon-o-information-circle', 'Alasan wajib untuk audit perubahan penugasan. Tidak memberikan hak mengubah penilaian terkirim. Jika penugasan sudah berubah, konfirmasi ditolak dan perlu dimuat ulang.')->label('Alasan')->options(fn (): array => AdministrativeMasterData::options('assignment'))->required(),
            Checkbox::make('confirmed')
                ->helperText('Centang setelah memahami bahwa draf akan dibuang.')
                ->hintIcon('heroicon-o-information-circle', 'Konfirmasi mengizinkan penghapusan draf belum terkirim saat koreksi atau pembatalan. Akun penilai dan penilaian yang sudah terkirim tidak dihapus. Tindakan ini tidak dapat mengembalikan isi draf lama.')->label('Saya memahami draf yang belum dikirim akan dibuang.')->accepted()->required(),
        ];
    }

    private function correctable(AssessmentAssignment $record): bool
    {
        return static::canAccess() && $record->status !== AssignmentStatus::Completed
            && in_array($record->period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true)
            && $record->period->ends_at > now();
    }

    private function correct(AssessmentAssignment $record, array $data, bool $replace): void
    {
        Gate::authorize('create', AssessmentAssignment::class);
        app(AssignmentMapping::class)->correct(
            Auth::guard('web')->user(), $record->id, (int) $data['revision'], $data['reason'],
            $replace ? array_intersect_key($data, array_flip(['reviewer_account_id', 'period_employee_id', 'reviewer_category_id', 'exception_reason'])) : null,
        );
        $this->resetTable();
        Notification::make()->success()->title($replace ? 'Penugasan diperbarui' : 'Penugasan dibatalkan')->send();
    }

    private function periods(): array
    {
        Gate::authorize('create', AssessmentAssignment::class);

        return WorkspacePeriod::operational()->pluck('name', 'id')->all();
    }
}
