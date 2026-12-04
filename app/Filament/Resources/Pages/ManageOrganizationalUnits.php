<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\OrganizationalUnitResource;
use App\Models\OrganizationalUnit;
use Filament\Actions\Action;

class ManageOrganizationalUnits extends ManageMasterData
{
    protected static string $resource = OrganizationalUnitResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            Action::make('employees')->label('Kelola Pegawai')->color('gray')->icon('heroicon-o-arrow-right')
                ->visible(fn (): bool => EmployeeResource::canAccess() && OrganizationalUnit::where('active', true)->exists())
                ->url(EmployeeResource::getUrl()),
        ];
    }
}
