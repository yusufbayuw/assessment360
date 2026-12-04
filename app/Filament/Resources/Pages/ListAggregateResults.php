<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\AggregateResultResource;
use App\Filament\Resources\DevelopmentPlanResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListAggregateResults extends ListRecords
{
    protected static string $resource = AggregateResultResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('developmentPlans')->label('Tindak Lanjut Pengembangan')->color('gray')->icon('heroicon-o-arrow-right')
                ->visible(fn (): bool => DevelopmentPlanResource::canAccess() && AggregateResultResource::getEloquentQuery()->exists())
                ->url(DevelopmentPlanResource::getUrl()),
        ];
    }
}
