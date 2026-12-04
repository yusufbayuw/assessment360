<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManageReviewerCategories;
use App\Models\ReviewerCategory;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;

class ReviewerCategoryResource extends MasterDataResource
{
    protected static ?string $model = ReviewerCategory::class;

    protected static ?string $modelLabel = 'Kategori Penilai';

    protected static ?int $navigationSort = 40;

    protected static function fields(): array
    {
        return [
            TextInput::make('code')->label('Kode')->required()->maxLength(50)->unique(ignoreRecord: true),
            TextInput::make('name')->label('Nama')->required()->maxLength(255),
            Toggle::make('is_self')->label('Penilaian Diri')->default(false),
        ];
    }

    protected static function columns(): array
    {
        return [
            TextColumn::make('code')->label('Kode')->searchable()->sortable(),
            TextColumn::make('name')->label('Nama')->searchable()->sortable(),
            IconColumn::make('is_self')->label('Penilaian Diri')->boolean()->sortable(),
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ManageReviewerCategories::route('/')];
    }
}
