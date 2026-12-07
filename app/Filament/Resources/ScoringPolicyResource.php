<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManageScoringPolicies;
use App\Models\AuditEntry;
use App\Models\InstrumentVersion;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use App\Services\Assessment\ScoringConfiguration;
use Closure;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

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
            Text::make(fn (Get $get): string => 'Total bobot: '.self::formatTotal($get('categories')).'% / 100%. Penilaian diri berbobot 0% dan minimal 1 penilai.')
                ->columnSpanFull()
                ->color(fn (Get $get): string => abs(self::totalWeight($get('categories')) - 100) < 0.00001 ? 'success' : 'warning'),
            Repeater::make('categories')->label('Bobot dan Ambang Kategori')->columnSpanFull()
                ->minItems(1)->maxItems(30)->addActionLabel('Tambah kategori penilai')->columns(['default' => 1, 'md' => 2])->live()
                ->helperText('Total bobot kategori selain penilaian diri harus 100%. Penilaian diri hanya untuk refleksi.')
                ->rule(fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                    // Validate the whole repeater at its actual mounted form path.
                    // The same domain validation still runs on every model save.
                    if (! is_array($value)) {
                        return;
                    }
                    try {
                        ScoringConfiguration::snapshot(new ScoringPolicy([
                            'missing_policy' => 'strict',
                            'categories' => array_values($value),
                        ]));
                    } catch (ValidationException $exception) {
                        $fail($exception->validator->errors()->first());
                    }
                })->schema([
                    Select::make('reviewer_category_id')->label('Kategori')->required()->distinct()->searchable()->preload()->live()
                        ->options(fn (): array => ReviewerCategory::where('active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                            if (self::isSelfCategory($state)) {
                                $set('weight', 0);
                                $set('minimum', 1);
                            } elseif ((int) $get('minimum') < 3) {
                                $set('minimum', 3);
                            }
                        }),
                    TextInput::make('weight')->label('Bobot (%)')->numeric()->minValue(0)
                        ->maxValue(fn (Get $get): int => self::isSelfCategory($get('reviewer_category_id')) ? 0 : 100)->required()->live(onBlur: true)
                        ->helperText(fn (Get $get): string => self::isSelfCategory($get('reviewer_category_id')) ? 'Wajib 0%: refleksi, bukan skor agregat.' : 'Total seluruh bobot kategori harus 100%.'),
                    TextInput::make('minimum')->label('Penilai Minimum')->integer()
                        ->minValue(fn (Get $get): int => self::isSelfCategory($get('reviewer_category_id')) ? 1 : 3)
                        ->maxValue(fn (Get $get): int => self::isSelfCategory($get('reviewer_category_id')) ? 1 : 1000)
                        ->default(3)->required()
                        ->helperText(fn (Get $get): string => self::isSelfCategory($get('reviewer_category_id')) ? 'Penilaian diri: 1 penilai.' : 'Minimal 3 penilai berbeda untuk menjaga anonimitas.'),
                    Select::make('instrument_version_id')->label('Versi Instrumen (opsional)')->searchable()->preload()
                        ->options(fn (): array => InstrumentVersion::with('instrumentTemplate')->orderByDesc('id')->get()
                            ->mapWithKeys(fn (InstrumentVersion $version): array => [$version->id => $version->instrumentTemplate->name.' v'.$version->version])->all()),
                ]),
        ]);
    }

    private static function isSelfCategory(mixed $id): bool
    {
        return (is_int($id) || (is_string($id) && ctype_digit($id)))
            && ReviewerCategory::whereKey($id)->where('is_self', true)->exists();
    }

    private static function totalWeight(mixed $categories): float
    {
        return collect(is_array($categories) ? $categories : [])->sum(fn ($item): float => is_array($item) && is_numeric($item['weight'] ?? null) ? (float) $item['weight'] : 0.0);
    }

    private static function formatTotal(mixed $categories): string
    {
        return rtrim(rtrim(number_format(self::totalWeight($categories), 5, '.', ''), '0'), '.');
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Nama')->searchable()->sortable(),
            TextColumn::make('missing_policy')->label('Jawaban Opsional Kosong')->badge()->sortable()
                ->formatStateUsing(fn (string $state): string => $state === 'strict' ? 'Tahan skor' : 'Hitung nilai yang tersedia'),
        ])->recordActions([
            EditAction::make()->databaseTransaction()
                ->mutateRecordDataUsing(function (array $data): array {
                    foreach ($data['categories'] ?? [] as $key => $item) {
                        if (self::isSelfCategory($item['reviewer_category_id'] ?? null)) {
                            $data['categories'][$key]['minimum'] = 1;
                        }
                    }

                    return $data;
                })
                ->after(fn (ScoringPolicy $record) => AuditEntry::record('scoring.policy_updated', $record, Auth::guard('web')->user())),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageScoringPolicies::route('/')];
    }
}
