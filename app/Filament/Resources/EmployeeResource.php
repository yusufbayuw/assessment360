<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManageEmployees;
use App\Models\Employee;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class EmployeeResource extends MasterDataResource
{
    protected static ?string $model = Employee::class;

    protected static ?string $modelLabel = 'Pegawai';

    protected static ?int $navigationSort = 30;

    protected static ?string $pluralModelLabel = 'Pegawai';

    protected static function fields(): array
    {
        return [
            TextInput::make('employee_number')
                ->helperText('Nomor pegawai yang tetap dan unik.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 50 karakter dan tidak boleh sama dengan pegawai lain. Digunakan sebagai rujukan impor dan identifikasi penerima akun internal; nol di depan perlu dipertahankan.')->label('Nomor Pegawai')->required()->maxLength(50)->unique(ignoreRecord: true),
            TextInput::make('full_name')
                ->helperText('Nama lengkap sesuai data kepegawaian.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 255 karakter. Digunakan pada pilihan peserta, penerima akun dan laporan sesuai kewenangan. Perubahan nama tidak mengganti identitas peserta pada snapshot periode lama.')->label('Nama Lengkap')->required()->maxLength(255),
            Select::make('organizational_unit_id')
                ->helperText('Unit tempat pegawai bertugas.')
                ->hintIcon('heroicon-o-information-circle', 'Pilih unit aktif; relasi lama dapat dipertahankan saat edit. Unit memengaruhi cakupan peserta, mapping unit dan analitik. Perubahan berlaku untuk konfigurasi baru, bukan snapshot periode yang sudah dijadwalkan.')->label('Unit Organisasi')->relationship('organizationalUnit', 'name', modifyQueryUsing: fn (Builder $query, ?Employee $record): Builder => $query->where(fn (Builder $options) => $options->where('active', true)->orWhere('id', $record?->organizational_unit_id ?? 0)))->searchable()->preload()->required()->exists('organizational_units', 'id'),
            Select::make('position_id')
                ->helperText('Jabatan pegawai saat ini.')
                ->hintIcon('heroicon-o-information-circle', 'Pilih jabatan aktif; relasi lama dapat dipertahankan saat edit. Jabatan menentukan kecocokan aturan instrumen dan hierarki mapping saat periode dibekukan.')->label('Jabatan')->relationship('position', 'name', modifyQueryUsing: fn (Builder $query, ?Employee $record): Builder => $query->where(fn (Builder $options) => $options->where('active', true)->orWhere('id', $record?->position_id ?? 0)))->searchable()->preload()->required()->exists('positions', 'id'),
            Select::make('supervisor_id')
                ->hintIcon('heroicon-o-information-circle', 'Hanya ditampilkan untuk relasi atasan langsung lama. Boleh dipertahankan atau dikosongkan; tidak boleh memilih diri sendiri atau membentuk siklus. Periode baru menggunakan hierarki jabatan, sedangkan snapshot lama tetap mengikuti konfigurasinya.')->label('Atasan Langsung (relasi lama)')
                ->relationship('supervisor', 'full_name', modifyQueryUsing: fn (Builder $query, ?Employee $record): Builder => $query
                    ->whereKeyNot($record?->id ?? 0)->where(fn (Builder $options) => $options->where('active', true)->orWhere('id', $record?->supervisor_id ?? 0)))
                ->searchable()->preload()->exists('employees', 'id')
                ->visible(fn (?Employee $record): bool => $record?->supervisor_id !== null)
                ->helperText('Relasi lama dipertahankan atau dapat dilepas secara eksplisit. Untuk penilaian baru gunakan hierarki jabatan.'),
            TextInput::make('employment_status')
                ->helperText('Status administratif, misalnya Tetap atau Kontrak.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 80 karakter. Merupakan informasi kepegawaian; kelayakan peserta atau penerbitan akun ditentukan status aktif dan konfigurasi periode, bukan teks status ini.')->label('Status Kepegawaian')->required()->maxLength(80),
            FileUpload::make('photo_path')
                ->helperText('Opsional, foto JPG, PNG atau WebP.')
                ->hintIcon('heroicon-o-information-circle', 'Maksimal 2 MB, disimpan pada penyimpanan privat. Foto tidak menentukan kelayakan peserta maupun skor penilaian.')->label('Foto')->disk('local')->directory('employee-photos')->visibility('private')
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])->maxSize(2048)->preventFilePathTampering()->previewable(false),
        ];
    }

    protected static function columns(): array
    {
        return [
            TextColumn::make('employee_number')->label('Nomor Pegawai')->searchable()->sortable(),
            TextColumn::make('full_name')->label('Nama Lengkap')->searchable()->sortable(),
            TextColumn::make('organizationalUnit.name')->label('Unit Organisasi')->searchable()->sortable(),
            TextColumn::make('position.name')->label('Jabatan')->searchable()->sortable(),
            TextColumn::make('supervisor.full_name')->label('Atasan Langsung (lama)')->searchable()->sortable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('employment_status')->label('Status Kepegawaian')->searchable()->sortable(),
        ];
    }

    public static function table(Table $table): Table
    {
        return parent::table($table)->pushFilters([
            SelectFilter::make('organizational_unit_id')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring berdasarkan unit master pegawai.')->hintIcon('heroicon-o-information-circle', 'Menggunakan unit pegawai saat ini, bukan snapshot periode. Kosong menampilkan seluruh unit.'))->label('Unit Organisasi')->relationship('organizationalUnit', 'name')->searchable(),
            SelectFilter::make('position_id')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring berdasarkan jabatan master pegawai.')->hintIcon('heroicon-o-information-circle', 'Menggunakan jabatan saat ini. Tidak mengubah hubungan jabatan atau mapping pada periode.'))->label('Jabatan')->relationship('position', 'name')->searchable(),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageEmployees::route('/')];
    }
}
