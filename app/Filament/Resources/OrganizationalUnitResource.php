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
            TextInput::make('code')->label('Kode')->required()->maxLength(50)->unique(ignoreRecord: true),
            TextInput::make('name')->label('Nama')->required()->maxLength(255),
            Select::make('parent_id')->label('Unit Induk')
                ->relationship('parent', 'name', modifyQueryUsing: fn (Builder $query, ?OrganizationalUnit $record): Builder => $query
                    ->whereKeyNot($record?->id ?? 0)->where(fn (Builder $options) => $options->where('active', true)->orWhere('id', $record?->parent_id ?? 0)))
                ->searchable()->preload()->exists('organizational_units', 'id'),
            TextInput::make('type')->label('Jenis Unit')->required()->maxLength(80),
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
