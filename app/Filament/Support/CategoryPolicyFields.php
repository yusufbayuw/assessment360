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
        $select = Select::make('reviewer_category_id')
            ->helperText('Pilih kategori penilai yang aktif.')
            ->hintIcon('heroicon-o-information-circle', 'Setiap kategori hanya boleh muncul sekali. Memilih atau mengganti kategori mengisi ulang default bobot, minimum dan anonimitas. Sesuaikan kembali sebelum menyimpan; satu konfigurasi hanya dapat memiliki satu kategori diri.')->label('Kategori')->required()->distinct()->searchable()->preload()->live()
            ->options(fn (): array => ReviewerCategory::where('active', true)->orderBy('name')->pluck('name', 'id')->all())
            ->afterStateUpdated(function (mixed $state, Set $set): void {
                $category = self::category($state);
                if ($category !== null) {
                    $set('relationship_policy', RelationshipPolicyFields::defaults($category->relationship_policy));
                    foreach ($category->policyDefaults() as $field => $value) {
                        $set($field, $value);
                    }
                }
            });
        $weight = TextInput::make('weight')
            ->hintIcon('heroicon-o-information-circle', 'Bobot 0–100 persen; total kategori wajib 100. Kategori berbobot nol tidak memengaruhi agregat. Jika kategori berbobot positif tidak mempunyai skor valid, skor agregat tidak tersedia; sistem tidak menganggapnya nol atau membagi ulang bobot kategori.')->label('Bobot (%)')->numeric()->minValue(0)->maxValue(100)->required()->live(debounce: 300)
            ->helperText('Menentukan kontribusi kategori terhadap skor akhir. Bobot 0 tidak memengaruhi skor. Total harus 100%.');
        if ($participant) {
            $select->extraAttributes(['data-testid' => 'participant-category-field']);
            $weight->extraInputAttributes(['data-testid' => 'participant-category-weight']);
        }

        return Repeater::make('categories')
            ->hintIcon('heroicon-o-information-circle', 'Isi 1–30 kategori unik dengan total bobot 100 persen. Pada template, perubahan digunakan oleh konfigurasi yang belum dibekukan; pada override peserta, konfigurasi ini menggantikan default peserta tersebut. Seluruh kategori dan aturan yang berlaku dibekukan saat jadwal disahkan.')->label($label)->columnSpanFull()
            ->minItems(1)->maxItems(30)->addActionLabel('Tambah kategori penilai')->columns(['default' => 1, 'md' => 2])->live()
            ->helperText('Minimum penilai juga merupakan batas rilis skor, termasuk kategori anonim. Konfigurasi dibekukan saat periode dijadwalkan.')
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
                TextInput::make('minimum')
                    ->hintIcon('heroicon-o-information-circle', 'Bilangan bulat 1–1.000 (diri selalu 1). Jika pengiriman kurang dari minimum, hasil kosong atau disembunyikan. Jika pengiriman cukup tetapi respons valid tidak cukup, skor tidak tersedia. Untuk anonim dengan minimum kecil, identitas dapat disimpulkan.')->label('Penilai Minimum')->integer()->minValue(1)
                    ->maxValue(fn (Get $get): int => self::isSelf($get('reviewer_category_id')) ? 1 : 1000)
                    ->default(CategoryPrivacy::DEFAULT_THRESHOLD)->required()->live(debounce: 300)
                    ->helperText(fn (Get $get): string => self::isSelf($get('reviewer_category_id'))
                        ? 'Penilaian diri selalu satu orang.' : 'Skor kategori hanya tersedia jika jumlah respons valid mencapai minimum ini.'),
                Select::make('instrument_version_id')
                    ->hintIcon('heroicon-o-information-circle', 'Versi di sini didahulukan dari aturan jabatan/kategori pada periode. Jika kosong, sistem memakai aturan periode yang cocok. Kategori berbobot positif memerlukan versi yang valid; perubahan versi setelah dibekukan memerlukan konfigurasi periode baru.')->label('Versi Instrumen (opsional)')->searchable()->preload()
                    ->helperText('Pilih versi jika kategori selalu memakai instrumen ini. Jika kosong, gunakan aturan instrumen per jabatan dan kategori di periode.')
                    ->options(fn (): array => InstrumentVersion::with('instrumentTemplate')->orderByDesc('id')->get()
                        ->mapWithKeys(fn (InstrumentVersion $version): array => [$version->id => $version->instrumentTemplate->name.' v'.$version->version])->all()),
                Toggle::make('anonymous')
                    ->helperText('Tentukan anonimitas kategori ini.')
                    ->hintIcon('heroicon-o-information-circle', 'Tidak berlaku untuk penilaian diri. Minimum rilis tetap berlaku meskipun anonimitas dimatikan. Anonim dengan satu atau dua penilai tetap berisiko membuka identitas secara tidak langsung. Aplikasi tidak menyediakan jawaban individual yang ditautkan kepada penilai.')->label('Anonimitas')->default(true)->live()
                    ->hidden(fn (Get $get): bool => self::isSelf($get('reviewer_category_id')))
                    ->dehydratedWhenHidden()
                    ->dehydrateStateUsing(fn (Get $get, mixed $state): bool => ! self::isSelf($get('reviewer_category_id')) && (bool) $state),
                ...RelationshipPolicyFields::fields(fn (Get $get): bool => self::isSelf($get('reviewer_category_id'))),
                Text::make(fn (Get $get): string => self::notice($get))->columnSpanFull()
                    ->color(fn (Get $get): string => self::isSelf($get('reviewer_category_id')) ? 'gray'
                        : (! $get('anonymous') || (int) $get('minimum') < 3 ? 'warning' : 'gray')),
            ]);
    }

    private static function notice(Get $get): string
    {
        if (self::isSelf($get('reviewer_category_id'))) {
            return 'Penilaian diri tidak anonim. Minimum penilai: 1.';
        }
        $minimum = (int) $get('minimum');
        if (! $get('anonymous')) {
            return 'Tidak anonim: skor kelompok kecil dapat mengungkap penilaian seseorang. Minimum penilai: '.$minimum.'.';
        }

        return 'Minimum penilai: '.$minimum.'.'.match ($minimum) {
            1 => ' Perhatian: identitas disembunyikan, tetapi skor berasal dari satu orang dan identitasnya dapat disimpulkan.',
            2 => ' Perhatian: dua penilai dapat lebih mudah saling menyimpulkan skor.',
            default => '',
        };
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
