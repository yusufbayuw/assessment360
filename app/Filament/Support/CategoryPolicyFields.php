<?php

namespace App\Filament\Support;

use App\Models\InstrumentVersion;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use App\Services\Assessment\CategoryPrivacy;
use App\Services\Assessment\ScoringConfiguration;
use Closure;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Validation\ValidationException;

/** One schema for template and participant overrides; the domain revalidates every save. */
final class CategoryPolicyFields
{
    public static function summary(): Text
    {
        return Text::make(fn (Get $get): string => 'Total bobot: '.self::formatTotal($get('categories')).'% / 100%. Bobot penilaian diri boleh diatur.')
            ->columnSpanFull()
            ->color(fn (Get $get): string => abs(self::totalWeight($get('categories')) - 100) < 0.00001 ? 'success' : 'warning');
    }

    public static function repeater(string $label, bool $participant = false): Repeater
    {
        $select = Select::make('reviewer_category_id')->label('Kategori')->required()->distinct()->searchable()->preload()->live()
            ->options(fn (): array => ReviewerCategory::where('active', true)->orderBy('name')->pluck('name', 'id')->all())
            ->afterStateUpdated(function (mixed $state, Set $set): void {
                $category = self::category($state);
                if ($category !== null) {
                    foreach ($category->policyDefaults() as $field => $value) {
                        $set($field, $value);
                    }
                }
            });
        $weight = TextInput::make('weight')->label('Bobot (%)')->numeric()->minValue(0)->maxValue(100)->required()->live(debounce: 300)
            ->helperText('Jumlah bobot seluruh kategori harus 100%.');
        if ($participant) {
            $select->extraAttributes(['data-testid' => 'participant-category-field']);
            $weight->extraInputAttributes(['data-testid' => 'participant-category-weight']);
        }

        return Repeater::make('categories')->label($label)->columnSpanFull()
            ->minItems(1)->maxItems(30)->addActionLabel('Tambah kategori penilai')->columns(['default' => 1, 'md' => 2])->live()
            ->helperText('Minimum efektif adalah nilai terbesar antara minimum penilai dan ambang anonimitas. Konfigurasi dibekukan saat periode dijadwalkan.')
            ->rule(fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_array($value)) {
                    return;
                }
                try {
                    ScoringConfiguration::snapshot(new ScoringPolicy([
                        'missing_policy' => 'strict', 'categories' => array_values($value),
                    ]));
                } catch (ValidationException $exception) {
                    $fail($exception->validator->errors()->first());
                }
            })->schema([
                $select,
                $weight,
                TextInput::make('minimum')->label('Penilai Minimum')->integer()->minValue(1)
                    ->maxValue(fn (Get $get): int => self::isSelf($get('reviewer_category_id')) ? 1 : 1000)
                    ->default(CategoryPrivacy::DEFAULT_THRESHOLD)->required()->live(debounce: 300)
                    ->helperText(fn (Get $get): string => self::isSelf($get('reviewer_category_id'))
                        ? 'Penilaian diri selalu satu orang.' : 'Jumlah minimum respons valid.'),
                Select::make('instrument_version_id')->label('Versi Instrumen (opsional)')->searchable()->preload()
                    ->helperText($participant ? 'Jika kosong, gunakan aturan instrumen default jabatan dan kategori.' : null)
                    ->options(fn (): array => InstrumentVersion::with('instrumentTemplate')->orderByDesc('id')->get()
                        ->mapWithKeys(fn (InstrumentVersion $version): array => [$version->id => $version->instrumentTemplate->name.' v'.$version->version])->all()),
                Toggle::make('anonymous')->label('Anonimitas')->default(true)->live()
                    ->hidden(fn (Get $get): bool => self::isSelf($get('reviewer_category_id')))
                    ->dehydratedWhenHidden()
                    ->dehydrateStateUsing(fn (Get $get, mixed $state): bool => ! self::isSelf($get('reviewer_category_id')) && (bool) $state)
                    ->afterStateUpdated(function (Set $set, mixed $state): void {
                        $set('anonymity_threshold', $state ? CategoryPrivacy::DEFAULT_THRESHOLD : null);
                    }),
                TextInput::make('anonymity_threshold')->label('Ambang anonimitas')->integer()
                    ->minValue(CategoryPrivacy::LOWEST_ANONYMOUS_THRESHOLD)->maxValue(1000)
                    ->default(CategoryPrivacy::DEFAULT_THRESHOLD)->live(debounce: 300)
                    ->visible(fn (Get $get): bool => ! self::isSelf($get('reviewer_category_id')) && (bool) $get('anonymous'))
                    ->required(fn (Get $get): bool => ! self::isSelf($get('reviewer_category_id')) && (bool) $get('anonymous'))
                    ->helperText('Default 3; minimum 2. Ambang lebih rendah meningkatkan risiko identifikasi.'),
                Text::make(fn (Get $get): string => self::notice($get))->columnSpanFull()
                    ->color(fn (Get $get): string => self::isSelf($get('reviewer_category_id')) ? 'gray'
                        : (! $get('anonymous') || (int) $get('anonymity_threshold') < 3 ? 'warning' : 'gray')),
            ]);
    }

    private static function notice(Get $get): string
    {
        if (self::isSelf($get('reviewer_category_id'))) {
            return 'Penilaian diri tidak anonim. Minimum efektif: 1.';
        }
        $minimum = (int) $get('minimum');
        if (! $get('anonymous')) {
            return 'Tidak anonim: skor kelompok kecil dapat mengungkap penilaian seseorang. Minimum efektif: '.$minimum.'.';
        }
        $threshold = (int) $get('anonymity_threshold');

        return 'Minimum efektif: '.max($minimum, $threshold).'.'.($threshold === 2 ? ' Perhatian: dua penilai dapat lebih mudah saling menyimpulkan skor.' : '');
    }

    private static function category(mixed $id): ?ReviewerCategory
    {
        return is_int($id) || (is_string($id) && ctype_digit($id))
            ? ReviewerCategory::find($id) : null;
    }

    private static function isSelf(mixed $id): bool
    {
        return self::category($id)?->is_self ?? false;
    }

    private static function totalWeight(mixed $categories): float
    {
        return collect(is_array($categories) ? $categories : [])->sum(fn ($item): float => is_array($item) && is_numeric($item['weight'] ?? null) ? (float) $item['weight'] : 0.0);
    }

    private static function formatTotal(mixed $categories): string
    {
        return rtrim(rtrim(number_format(self::totalWeight($categories), 5, '.', ''), '0'), '.');
    }
}
