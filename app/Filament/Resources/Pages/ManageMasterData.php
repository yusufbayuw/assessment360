<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Pages\ImportData;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\OrganizationalUnitResource;
use App\Filament\Resources\PositionResource;
use App\Filament\Resources\ReviewerCategoryResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

abstract class ManageMasterData extends ManageRecords
{
    protected function getHeaderActions(): array
    {
        $kind = match (static::getResource()) {
            OrganizationalUnitResource::class => 'units',
            PositionResource::class => 'positions',
            EmployeeResource::class => 'employees',
            ReviewerCategoryResource::class => 'categories',
            default => null,
        };

        return [
            CreateAction::make()->databaseTransaction(),
            Action::make('importExcel')->label('Impor Excel')->color('gray')->icon('heroicon-o-arrow-up-tray')
                ->visible(fn (): bool => $kind !== null && array_key_exists($kind, ImportData::types()))
                ->url(fn (): string => ImportData::getUrl(['kind' => $kind])),
        ];
    }
}
