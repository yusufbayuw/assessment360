<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManageDevelopmentPlans;
use App\Models\AuditEntry;
use App\Models\DevelopmentPlan;
use App\Models\Employee;
use App\Models\PeriodEmployee;
use App\Services\Assessment\AdministrativeMasterData;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class DevelopmentPlanResource extends Resource
{
    protected static ?string $model = DevelopmentPlan::class;

    protected static ?string $modelLabel = 'Tindak Lanjut Pengembangan';

    protected static string|\UnitEnum|null $navigationGroup = 'Hasil dan Evaluasi';

    protected static ?int $navigationSort = 340;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('period_employee_id')
                ->helperText('Pilih pegawai dengan hasil pada periode terkait.')
                ->hintIcon('heroicon-o-information-circle', 'Menghubungkan rencana dengan peserta dan periode penilaian yang dipilih. Pilihan dikunci saat edit agar riwayat tindak lanjut tidak berpindah ke pegawai lain.')->label('Pegawai dan Periode')->required()->disabledOn('edit')->searchable()
                ->unique('development_plans', 'period_employee_id', ignoreRecord: true)
                ->getSearchResultsUsing(fn (string $search): array => PeriodEmployee::whereHas('period', fn ($query) => $query->released())
                    ->where('identity_snapshot->name', 'like', '%'.$search.'%')->with('period')->limit(50)->get()
                    ->mapWithKeys(fn (PeriodEmployee $person): array => [$person->id => static::label($person)])->all())
                ->getOptionLabelUsing(fn ($value): ?string => ($person = PeriodEmployee::with('period')->find($value)) ? static::label($person) : null),
            TextInput::make('title')
                ->helperText('Judul singkat rencana pengembangan.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 255 karakter. Gunakan judul yang spesifik dan mudah ditelusuri; bukan predikat kinerja otomatis.')->label('Judul Rencana')->required()->maxLength(255),
            Textarea::make('objective')
                ->helperText('Tujuan dan hasil pengembangan yang diharapkan.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 5.000 karakter. Diisi berdasarkan pertimbangan SDM atas hasil penilaian dan kebutuhan nyata; tidak mengubah skor yang sudah dipublikasikan.')->label('Tujuan Pengembangan')->required()->maxLength(5000),
            Select::make('responsible_employee_id')
                ->label('Penanggung Jawab (opsional)')->searchable()
                ->helperText('Pilih pegawai aktif yang mengoordinasikan rencana. Tidak memberikan akses sistem.')
                ->getSearchResultsUsing(fn (string $search): array => Employee::where('active', true)
                    ->where(fn (Builder $query): Builder => $query->where('full_name', 'like', '%'.$search.'%')->orWhere('employee_number', 'like', '%'.$search.'%'))
                    ->orderBy('full_name')->limit(50)->get()->mapWithKeys(fn (Employee $employee): array => [$employee->id => $employee->full_name.' · '.$employee->employee_number])->all())
                ->getOptionLabelUsing(fn ($value, ?DevelopmentPlan $record): ?string => $record && (int) $record->responsible_employee_id === (int) $value
                    ? $record->responsible_name : Employee::whereKey($value)->where('active', true)->value('full_name')),
            DatePicker::make('target_date')
                ->helperText('Tanggal target penyelesaian rencana.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib. Berfungsi sebagai tanggal sasaran tindak lanjut, bukan tenggat penilaian. Tidak otomatis menyelesaikan atau mengubah status rencana.')->label('Target Penyelesaian')->required(),
            Select::make('status')
                ->helperText('Tahap pelaksanaan rencana keseluruhan.')
                ->hintIcon('heroicon-o-information-circle', 'Pilih status sesuai kondisi aktual. Status rencana dicatat terpisah dari status aktivitas dan hasil penilaian; tidak otomatis mengubah skor.')->label('Status')->options(DevelopmentPlan::STATUSES)->default('planned')->required(),
            Repeater::make('activities')
                ->helperText('Daftar kegiatan untuk mencapai tujuan.')
                ->hintIcon('heroicon-o-information-circle', 'Tambahkan 1–30 aktivitas. Setiap aktivitas memerlukan jenis, uraian, target dan status. Gunakan untuk tindak lanjut manusia, bukan perhitungan ulang hasil.')->label('Aktivitas dan Pelatihan')->minItems(1)->maxItems(30)->columns(2)->schema([
                    Select::make('type')
                        ->helperText('Pilih jenis kegiatan pengembangan.')
                        ->hintIcon('heroicon-o-information-circle', 'Pilihan dikelola Administrator Sistem. Jenis historis tetap dapat dilihat; tidak otomatis mendaftarkan peserta pada pelatihan.')->label('Jenis')->options(fn (?DevelopmentPlan $record): array => $record?->activityTypeOptions() ?? AdministrativeMasterData::options('development'))->required(),
                    TextInput::make('activity')
                        ->helperText('Uraikan kegiatan yang akan dilakukan.')
                        ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 255 karakter. Buat tindakan yang konkret dan dapat dievaluasi.')->label('Aktivitas')->required()->maxLength(255),
                    DatePicker::make('target')
                        ->helperText('Tanggal target aktivitas ini.')
                        ->hintIcon('heroicon-o-information-circle', 'Wajib. Target tiap aktivitas dapat berbeda dari target rencana; sistem menyimpan tanggal sebagai acuan pemantauan, bukan pengiriman penilaian.')->label('Target Aktivitas')->required(),
                    Select::make('status')
                        ->helperText('Status pelaksanaan aktivitas ini.')
                        ->hintIcon('heroicon-o-information-circle', 'Pilih status aktual kegiatan. Perubahan status aktivitas tidak mengubah skor penilaian atau secara otomatis mengesahkan penyelesaian rencana keseluruhan.')->label('Status')->options(DevelopmentPlan::STATUSES)->default('planned')->required(),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->with('participant.period'))->columns([
            TextColumn::make('participant.identity_snapshot.name')->label('Pegawai')->wrap()
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('participant', fn (Builder $people): Builder => $people->where('identity_snapshot->name', 'like', '%'.$search.'%'))),
            TextColumn::make('participant.period.name')->label('Periode')->searchable()->sortable()->description(fn (DevelopmentPlan $record): ?string => $record->participant->period->isReleased() ? null : $record->participant->period->result_validity->label()),
            TextColumn::make('title')->label('Rencana')->searchable()->sortable()->wrap(),
            TextColumn::make('responsible_name')->label('Penanggung Jawab')->placeholder('Belum ditetapkan')->searchable()->wrap(),
            TextColumn::make('target_date')->label('Target')->date()->sortable(),
            TextColumn::make('status')->label('Status')->badge()->formatStateUsing(fn (string $state): string => DevelopmentPlan::STATUSES[$state])
                ->color(fn (string $state): string => match ($state) {
                    'completed' => 'success',
                    'in_progress' => 'info',
                    'cancelled' => 'danger',
                    default => 'gray',
                }),
        ])->filters([
            SelectFilter::make('status')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring status rencana pengembangan.')->hintIcon('heroicon-o-information-circle', 'Menggunakan status rencana keseluruhan, bukan status tiap kegiatan. Filter tidak menandai rencana selesai.'))->label('Status')->options(DevelopmentPlan::STATUSES),
        ])->recordActions([
            EditAction::make()->databaseTransaction()
                ->after(fn (DevelopmentPlan $record) => AuditEntry::record('development.updated', $record, Auth::guard('web')->user(), ['responsible_employee_id' => $record->responsible_employee_id])),
        ])->defaultSort('target_date');
    }

    public static function getPages(): array
    {
        return ['index' => ManageDevelopmentPlans::route('/')];
    }

    private static function label(PeriodEmployee $person): string
    {
        return $person->identity_snapshot['name'].' · '.$person->period->name;
    }
}
