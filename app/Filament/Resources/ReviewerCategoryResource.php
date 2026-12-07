<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManageReviewerCategories;
use App\Models\ReviewerCategory;
use App\Services\Assessment\CategoryPrivacy;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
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
            Toggle::make('is_self')->label('Penilaian Diri')->default(false)->live()
                ->afterStateUpdated(function (Set $set, mixed $state): void {
                    $set('default_minimum', $state ? 1 : CategoryPrivacy::DEFAULT_THRESHOLD);
                    $set('anonymous', ! $state);
                    $set('anonymity_threshold', $state ? null : CategoryPrivacy::DEFAULT_THRESHOLD);
                }),
            TextInput::make('default_weight')->label('Default bobot (%)')->numeric()->minValue(0)->maxValue(100)->default(0)->required(),
            TextInput::make('default_minimum')->label('Default minimum penilai')->integer()->minValue(1)
                ->maxValue(fn (Get $get): int => $get('is_self') ? 1 : 1000)
                ->default(CategoryPrivacy::DEFAULT_THRESHOLD)->required()->live(debounce: 300),
            Toggle::make('anonymous')->label('Default anonimitas')->default(true)->live()
                ->hidden(fn (Get $get): bool => (bool) $get('is_self'))
                ->afterStateUpdated(fn (Set $set, mixed $state) => $set('anonymity_threshold', $state ? CategoryPrivacy::DEFAULT_THRESHOLD : null)),
            TextInput::make('anonymity_threshold')->label('Default ambang anonimitas')->integer()
                ->minValue(CategoryPrivacy::LOWEST_ANONYMOUS_THRESHOLD)->maxValue(1000)->default(CategoryPrivacy::DEFAULT_THRESHOLD)
                ->visible(fn (Get $get): bool => ! $get('is_self') && (bool) $get('anonymous'))
                ->required(fn (Get $get): bool => ! $get('is_self') && (bool) $get('anonymous'))->live(debounce: 300),
            Text::make(fn (Get $get): string => $get('is_self') ? 'Penilaian diri selalu tidak anonim dan satu penilai.'
                : (! $get('anonymous') ? 'Tidak anonim: kelompok kecil dapat mengungkap skor seseorang.'
                    : ((int) $get('anonymity_threshold') === 2 ? 'Ambang 2 meningkatkan risiko saling menyimpulkan skor.' : 'Ambang default 3 dapat disesuaikan.')))
                ->color('warning')->columnSpanFull(),
            Text::make('Default digunakan saat memilih kategori baru. Template dan peserta yang sudah disimpan tidak diubah.')->columnSpanFull(),
        ];
    }

    protected static function columns(): array
    {
        return [
            TextColumn::make('code')->label('Kode')->searchable()->sortable(),
            TextColumn::make('name')->label('Nama')->searchable()->sortable(),
            IconColumn::make('is_self')->label('Penilaian Diri')->boolean()->sortable(),
            TextColumn::make('default_weight')->label('Bobot default')->numeric(decimalPlaces: 2)->suffix('%')->sortable(),
            TextColumn::make('default_minimum')->label('Minimum')->sortable(),
            IconColumn::make('anonymous')->label('Anonim')->boolean()->sortable(),
            TextColumn::make('anonymity_threshold')->label('Ambang')->placeholder('—')->sortable(),
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ManageReviewerCategories::route('/')];
    }
}
