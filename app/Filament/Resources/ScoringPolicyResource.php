<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManageScoringPolicies;
use App\Filament\Support\CategoryPolicyFields;
use App\Models\AuditEntry;
use App\Models\ScoringPolicy;
use App\Services\Assessment\ScoringConfiguration;
use Filament\Actions\EditAction;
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
            TextInput::make('name')
                ->helperText('Nama template pembobotan yang unik.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib dan unik, maksimal 255 karakter. Template dapat menjadi konfigurasi default beberapa periode. Periode yang sudah dijadwalkan memakai snapshot beku, bukan perubahan template ini.')->label('Nama')->maxLength(255)->unique(ignoreRecord: true)->required(),
            Select::make('missing_policy')
                ->helperText('Tentukan perlakuan jawaban opsional yang kosong.')
                ->hintIcon('heroicon-o-information-circle', 'Tahan skor (strict) membuat indikator tidak lengkap bila pertanyaan aktif berbobot positif tidak dijawab. Hitung dari yang tersedia melewati pertanyaan opsional kosong dan menimbang ulang jawaban yang tersedia. Tidak Berlaku diperlakukan terpisah; minimum respons kategori tetap berlaku.')->label('Jawaban Opsional Kosong')->required()->default('strict')
                ->options(['strict' => 'Tahan skor', 'omit_optional' => 'Hitung dari pertanyaan yang tersedia']),
            CategoryPolicyFields::summary(),
            CategoryPolicyFields::repeater('Bobot dan Minimum Penilai'),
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
                ->mutateRecordDataUsing(function (array $data): array {
                    $data['categories'] = ScoringConfiguration::formRows($data['categories'] ?? []);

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
