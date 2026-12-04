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
            TextInput::make('employee_number')->label('Nomor Pegawai')->required()->maxLength(50)->unique(ignoreRecord: true),
            TextInput::make('full_name')->label('Nama Lengkap')->required()->maxLength(255),
            Select::make('organizational_unit_id')->label('Unit Organisasi')->relationship('organizationalUnit', 'name', modifyQueryUsing: fn (Builder $query, ?Employee $record): Builder => $query->where(fn (Builder $options) => $options->where('active', true)->orWhere('id', $record?->organizational_unit_id ?? 0)))->searchable()->preload()->required()->exists('organizational_units', 'id'),
            Select::make('position_id')->label('Jabatan')->relationship('position', 'name', modifyQueryUsing: fn (Builder $query, ?Employee $record): Builder => $query->where(fn (Builder $options) => $options->where('active', true)->orWhere('id', $record?->position_id ?? 0)))->searchable()->preload()->required()->exists('positions', 'id'),
            Select::make('supervisor_id')->label('Atasan Langsung (relasi lama)')
                ->relationship('supervisor', 'full_name', modifyQueryUsing: fn (Builder $query, ?Employee $record): Builder => $query
                    ->whereKeyNot($record?->id ?? 0)->where(fn (Builder $options) => $options->where('active', true)->orWhere('id', $record?->supervisor_id ?? 0)))
                ->searchable()->preload()->exists('employees', 'id')
                ->visible(fn (?Employee $record): bool => $record?->supervisor_id !== null)
                ->helperText('Relasi lama dipertahankan atau dapat dilepas secara eksplisit. Untuk penilaian baru gunakan hierarki jabatan.'),
            TextInput::make('employment_status')->label('Status Kepegawaian')->required()->maxLength(80),
            FileUpload::make('photo_path')->label('Foto')->disk('local')->directory('employee-photos')->visibility('private')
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
            SelectFilter::make('organizational_unit_id')->label('Unit Organisasi')->relationship('organizationalUnit', 'name')->searchable(),
            SelectFilter::make('position_id')->label('Jabatan')->relationship('position', 'name')->searchable(),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageEmployees::route('/')];
    }
}
