<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManagePositions;
use App\Models\Position;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;

class PositionResource extends MasterDataResource
{
    protected static ?string $model = Position::class;

    protected static ?string $modelLabel = 'Jabatan';

    protected static ?int $navigationSort = 20;

    protected static function fields(): array
    {
        return [
            TextInput::make('code')
                ->helperText('Kode unik jabatan, misalnya GURU.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib dan unik, maksimal 50 karakter. Digunakan untuk rujukan jabatan pada data master dan impor. Pertahankan kode agar rujukan konsisten.')->label('Kode')->required()->maxLength(50)->unique(ignoreRecord: true),
            TextInput::make('name')
                ->helperText('Nama jabatan dalam struktur organisasi.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 255 karakter. Jabatan dipakai untuk pengelompokan pegawai dan aturan instrumen. Identitas jabatan dalam periode yang sudah dibekukan tidak berubah.')->label('Nama')->required()->maxLength(255),
            TextInput::make('category')
                ->helperText('Kelompok jabatan, misalnya Pendidik atau Staf.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 100 karakter. Kategori adalah keterangan pengelompokan jabatan; pemilihan instrumen tetap berdasarkan jabatan dan kategori penilai pada konfigurasi periode.')->label('Kategori')->required()->maxLength(100),
            Select::make('parent_id')
                ->hintIcon('heroicon-o-information-circle', 'Pilih jabatan induk aktif atau kosongkan untuk tingkat teratas. Relasi tidak boleh membentuk siklus. Mapping hierarki periode baru menggunakan jabatan induk langsung di unit yang sama, bukan otomatis menetapkan penilai saat data jabatan disimpan.')->label('Jabatan Induk')
                ->relationship('parent', 'name', modifyQueryUsing: fn (Builder $query, ?Position $record): Builder => $query
                    ->whereKeyNot($record?->id ?? 0)->where(fn (Builder $options) => $options->where('active', true)->orWhere('id', $record?->parent_id ?? 0)))
                ->searchable()->preload()->exists('positions', 'id')
                ->helperText('Tingkat hierarki dihitung dari rantai jabatan induk. Tidak menentukan penilai otomatis.'),
        ];
    }

    protected static function columns(): array
    {
        return [
            TextColumn::make('code')->label('Kode')->searchable()->sortable(),
            TextColumn::make('name')->label('Nama')->searchable()->sortable(),
            TextColumn::make('category')->label('Kategori')->searchable()->sortable(),
            TextColumn::make('parent.name')->label('Jabatan Induk')->searchable()->sortable(),
            TextColumn::make('hierarchy_depth')->label('Tingkat Hierarki')->state(fn (Position $record): int => $record->hierarchyDepth()),
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ManagePositions::route('/')];
    }
}
