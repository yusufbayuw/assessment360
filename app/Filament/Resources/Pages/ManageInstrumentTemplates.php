<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\InstrumentTemplateResource;
use App\Filament\Resources\InstrumentVersionResource;
use Filament\Actions\Action;

class ManageInstrumentTemplates extends ManageConfiguration
{
    protected static string $resource = InstrumentTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            Action::make('versions')->label('Kembali ke Instrumen Penilaian')->color('gray')->icon('heroicon-o-arrow-left')
                ->visible(fn (): bool => InstrumentVersionResource::canAccess())
                ->url(InstrumentVersionResource::getUrl()),
        ];
    }
}
