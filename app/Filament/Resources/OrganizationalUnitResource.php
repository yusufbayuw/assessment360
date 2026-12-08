<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManageOrganizationalUnits;
use App\Models\OrganizationalUnit;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;

class OrganizationalUnitResource extends MasterDataResource
{
    protected static ?string $model = OrganizationalUnit::class;

    protected static ?string $modelLabel = 'Unit Organisasi';

    protected static ?int $navigationSort = 10;

    protected static function fields(): array
    {
        return [
            TextInput::make('code')
                ->helperText('Kode unik unit, misalnya SD-01.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib dan unik, maksimal 50 karakter. Digunakan sebagai pengenal unit pada data master dan impor Excel. Jangan mengganti kode tanpa menyesuaikan berkas rujukan.')->label('Kode')->required()->maxLength(50)->unique(ignoreRecord: true),
            TextInput::make('name')
                ->helperText('Nama unit yang mudah dikenali.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 255 karakter. Nama digunakan pada pilihan unit dan laporan. Identitas peserta yang sudah dibekukan tidak ikut diperbarui.')->label('Nama')->required()->maxLength(255),
            Select::make('parent_id')
                ->helperText('Kosongkan jika unit berada di tingkat teratas.')
                ->hintIcon('heroicon-o-information-circle', 'Pilih unit induk aktif; relasi tidak boleh membentuk siklus. Hierarki digunakan saat periode menyertakan subunit. Mengubah induk tidak mengubah cakupan peserta yang sudah dibekukan.')->label('Unit Induk')
                ->relationship('parent', 'name', modifyQueryUsing: fn (Builder $query, ?OrganizationalUnit $record): Builder => $query
                    ->whereKeyNot($record?->id ?? 0)->where(fn (Builder $options) => $options->where('active', true)->orWhere('id', $record?->parent_id ?? 0)))
                ->searchable()->preload()->exists('organizational_units', 'id'),
            TextInput::make('type')
                ->helperText('Jenis unit, misalnya Pendidikan atau Kantor.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 80 karakter. Merupakan keterangan jenis unit, bukan pengaturan role, bobot atau aturan penilaian.')->label('Jenis Unit')->required()->maxLength(80),
        ];
    }

    protected static function columns(): array
    {
        return [
            TextColumn::make('code')->label('Kode')->searchable()->sortable(),
            TextColumn::make('name')->label('Nama')->searchable()->sortable(),
            TextColumn::make('parent.name')->label('Unit Induk')->searchable()->sortable(),
            TextColumn::make('type')->label('Jenis Unit')->searchable()->sortable(),
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ManageOrganizationalUnits::route('/')];
    }
}
