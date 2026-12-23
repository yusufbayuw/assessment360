<?php

namespace App\Filament\Support;

use App\Services\Assessment\ReviewerRelationshipPolicy;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;

/** Reuse the same native controls in category defaults and policy overrides. */
final class RelationshipPolicyFields
{
    public static function fields(Closure $self): array
    {
        return [
            Select::make('relationship_policy.type')->label('Aturan hubungan penilai')
                ->options(ReviewerRelationshipPolicy::TYPES)->default('manual')->required()->live()
                ->afterStateHydrated(fn (Select $component, mixed $state) => $component->state($state ?? 'manual'))
                ->helperText('Manual mempertahankan perilaku lama. Aturan struktural memakai snapshot peserta periode, bukan master terbaru.')
                ->hidden($self),
            Toggle::make('relationship_policy.cross_unit')->label('Izinkan lintas unit')->default(false)
                ->helperText('Atasan langsung dapat berada di luar peserta jika ID atasannya tercatat saat periode dibekukan. Relasi lain memerlukan snapshot penilai.')
                ->visible(fn (Get $get): bool => ! $self($get) && in_array($get('relationship_policy.type'), ['direct_supervisor', 'direct_subordinate', 'position_supervisor', 'position_subordinate', 'same_position'], true)),
            Toggle::make('relationship_policy.allow_exception')->label('Izinkan pengecualian oleh Administrator Sistem')->default(false)
                ->helperText('Hanya untuk hubungan yang tidak cocok; alasan wajib dicatat. Tidak melewati batas maksimum atau penilaian diri.')
                ->visible(fn (Get $get): bool => ! $self($get) && filled($get('relationship_policy.type')) && $get('relationship_policy.type') !== 'manual'),
            TextInput::make('relationship_policy.target')->label('Target penilai (opsional)')->integer()->minValue(1)->maxValue(1000)
                ->helperText('Sasaran per peserta dan kategori, bukan syarat rilis skor. Kosong berarti tanpa target tambahan.')
                ->hidden($self),
            TextInput::make('relationship_policy.maximum')->label('Maksimum penugasan (opsional)')->integer()->minValue(1)->maxValue(1000)
                ->helperText('Batas keras jumlah penugasan, termasuk terkirim dan akun dicabut. Minimum ≤ target ≤ maksimum jika diisi.')
                ->hidden($self),
        ];
    }

    public static function defaults(?array $policy): array
    {
        return $policy ?? ['type' => 'manual', 'cross_unit' => false, 'allow_exception' => false, 'target' => null, 'maximum' => null];
    }
}
