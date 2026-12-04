<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\InstrumentTemplateResource;
use App\Filament\Resources\InstrumentVersionResource;
use App\Models\InstrumentTemplate;
use Filament\Actions\Action;

class ManageInstrumentTemplates extends ManageConfiguration
{
    protected static string $resource = InstrumentTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            Action::make('versions')->label('Kelola Versi Instrumen')->color('gray')->icon('heroicon-o-arrow-right')
                ->visible(fn (): bool => InstrumentVersionResource::canAccess() && InstrumentTemplate::query()->exists())
                ->url(InstrumentVersionResource::getUrl()),
        ];
    }
}
