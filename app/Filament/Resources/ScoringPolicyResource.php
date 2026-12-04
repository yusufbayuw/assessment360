<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManageScoringPolicies;
use App\Models\AuditEntry;
use App\Models\InstrumentVersion;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class ScoringPolicyResource extends Resource
{
    protected static ?string $model = ScoringPolicy::class;

    protected static ?string $modelLabel = 'Template Pembobotan';

    protected static ?int $navigationSort = 130;

    protected static string|\UnitEnum|null $navigationGroup = 'Persiapan Penilaian';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Nama')->maxLength(255)->unique(ignoreRecord: true)->required(),
            Select::make('missing_policy')->label('Jawaban Opsional Kosong')->required()->default('strict')
                ->options(['strict' => 'Tahan skor', 'omit_optional' => 'Hitung dari pertanyaan yang tersedia']),
            Repeater::make('categories')->label('Bobot dan Ambang Kategori')->minItems(1)->maxItems(30)->columns(2)->schema([
                Select::make('reviewer_category_id')->label('Kategori')->required()->distinct()->searchable()
                    ->options(fn (): array => ReviewerCategory::where('active', true)->orderBy('name')->pluck('name', 'id')->all()),
                TextInput::make('weight')->label('Bobot (%)')->numeric()->minValue(0)->maxValue(100)->required(),
                TextInput::make('minimum')->label('Penilai Minimum')->integer()->minValue(1)->maxValue(1000)->default(3)->required()
                    ->helperText('Kategori anonim minimal 3; penilaian diri 1.'),
                Select::make('instrument_version_id')->label('Versi Instrumen (opsional)')->searchable()->preload()
                    ->options(fn (): array => InstrumentVersion::with('instrumentTemplate')->orderByDesc('id')->get()
                        ->mapWithKeys(fn (InstrumentVersion $version): array => [$version->id => $version->instrumentTemplate->name.' v'.$version->version])->all()),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Nama')->searchable()->sortable(),
            TextColumn::make('missing_policy')->label('Jawaban Opsional Kosong')->badge()->sortable()
                ->formatStateUsing(fn (string $state): string => $state === 'strict' ? 'Tahan skor' : 'Hitung nilai yang tersedia'),
        ])->recordActions([
            EditAction::make()->databaseTransaction()
                ->after(fn (ScoringPolicy $record) => AuditEntry::record('scoring.policy_updated', $record, Auth::guard('web')->user())),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageScoringPolicies::route('/')];
    }
}
