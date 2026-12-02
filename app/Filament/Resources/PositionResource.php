<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManagePositions;
use App\Models\Position;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;

class PositionResource extends MasterDataResource
{
    protected static ?string $model = Position::class;

    protected static ?string $modelLabel = 'Jabatan';

    protected static function fields(): array
    {
        return [
            TextInput::make('code')->label('Kode')->required()->maxLength(50)->unique(ignoreRecord: true),
            TextInput::make('name')->label('Nama')->required()->maxLength(255),
            TextInput::make('category')->label('Kategori')->required()->maxLength(100),
            TextInput::make('level')->label('Tingkat')->integer()->minValue(0)->maxValue(65535)->required(),
        ];
    }

    protected static function columns(): array
    {
        return [
            TextColumn::make('code')->label('Kode')->searchable()->sortable(),
            TextColumn::make('name')->label('Nama')->searchable()->sortable(),
            TextColumn::make('category')->label('Kategori')->searchable()->sortable(),
            TextColumn::make('level')->label('Tingkat')->sortable(),
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ManagePositions::route('/')];
    }
}
