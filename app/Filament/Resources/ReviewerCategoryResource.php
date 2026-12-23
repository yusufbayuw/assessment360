<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManageReviewerCategories;
use App\Filament\Support\RelationshipPolicyFields;
use App\Models\ReviewerCategory;
use App\Services\Assessment\CategoryPrivacy;
use App\Services\Assessment\ReviewerRelationshipPolicy;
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
            TextInput::make('code')
                ->helperText('Kode unik kategori penilai.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib dan unik, maksimal 50 karakter. Digunakan sebagai pengenal kategori pada impor dan konfigurasi. Contoh: PEER untuk rekan sejawat.')->label('Kode')->required()->maxLength(50)->unique(ignoreRecord: true),
            TextInput::make('name')
                ->helperText('Nama hubungan penilai terhadap peserta.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 255 karakter. Nama kategori digunakan dalam konfigurasi, penugasan dan laporan. Nilai yang sudah dibekukan pada periode tidak ditulis ulang.')->label('Nama')->required()->maxLength(255),
            Toggle::make('is_self')
                ->helperText('Aktifkan hanya untuk penilaian diri sendiri.')
                ->hintIcon('heroicon-o-information-circle', 'Mengaktifkan penilaian diri menetapkan minimum 1 dan anonimitas mati. Penugasan diri memerlukan akun internal milik pegawai yang dinilai. Template hanya boleh memiliki satu kategori penilaian diri.')->label('Penilaian Diri')->default(false)->live()
                ->afterStateUpdated(function (Set $set, mixed $state): void {
                    $set('default_minimum', $state ? 1 : CategoryPrivacy::DEFAULT_THRESHOLD);
                    $set('anonymous', ! $state);
                    $set('relationship_policy', RelationshipPolicyFields::defaults(null));
                }),
            TextInput::make('default_weight')
                ->helperText('Bobot awal saat kategori ditambahkan ke template.')
                ->hintIcon('heroicon-o-information-circle', 'Angka 0–100 persen. Hanya nilai awal untuk konfigurasi baru; dapat disesuaikan dalam template atau override peserta. Jumlah seluruh bobot kategori pada konfigurasi harus 100 persen.')->label('Default bobot (%)')->numeric()->minValue(0)->maxValue(100)->default(0)->required(),
            TextInput::make('default_minimum')
                ->helperText('Minimum awal respons penilai.')
                ->hintIcon('heroicon-o-information-circle', 'Bilangan bulat 1–1.000; penilaian diri selalu 1. Nilai ini menjadi default pada konfigurasi baru. Kurang dari minimum pengiriman membuat skor tidak dirilis; respons valid juga harus mencapai minimum.')->label('Default minimum penilai')->integer()->minValue(1)
                ->maxValue(fn (Get $get): int => $get('is_self') ? 1 : 1000)
                ->default(CategoryPrivacy::DEFAULT_THRESHOLD)->required()->live(debounce: 300),
            Toggle::make('anonymous')
                ->helperText('Default kerahasiaan kategori baru.')
                ->hintIcon('heroicon-o-information-circle', 'Anonimitas tidak menjamin identitas mustahil disimpulkan. Minimum 1 atau 2 meningkatkan risiko inferensi. Penilaian diri tidak anonim. Perubahan default tidak mengubah template dan snapshot yang sudah disimpan.')->label('Default anonimitas')->default(true)->live()
                ->hidden(fn (Get $get): bool => (bool) $get('is_self')),
            Text::make(fn (Get $get): string => $get('is_self') ? 'Penilaian diri selalu tidak anonim dan satu penilai.'
                : (! $get('anonymous') ? 'Tidak anonim: skor kelompok kecil dapat dikaitkan dengan penilai.'
                    : ((int) $get('default_minimum') === 1 ? 'Anonim dengan satu penilai: identitas tidak ditampilkan, tetapi skor berasal dari satu orang dan identitasnya dapat disimpulkan.'
                        : ((int) $get('default_minimum') === 2 ? 'Dua penilai meningkatkan risiko saling menyimpulkan skor.' : 'Minimum penilai juga menentukan batas rilis skor.'))))
                ->color('warning')->columnSpanFull(),
            ...RelationshipPolicyFields::fields(fn (Get $get): bool => (bool) $get('is_self')),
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
            TextColumn::make('relationship_policy.type')->label('Aturan hubungan')
                ->formatStateUsing(fn (?string $state): string => ReviewerRelationshipPolicy::TYPES[$state ?? 'manual'])
                ->placeholder(fn (ReviewerCategory $record): string => $record->is_self ? 'Diri sendiri' : 'Manual')->toggleable(),
            IconColumn::make('anonymous')->label('Anonim')->boolean()->sortable(),
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ManageReviewerCategories::route('/')];
    }
}
