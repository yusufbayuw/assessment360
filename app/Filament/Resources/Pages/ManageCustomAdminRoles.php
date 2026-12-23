<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Pages\RolePermissions;
use App\Filament\Resources\CustomAdminRoleResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCustomAdminRoles extends ManageRecords
{
    protected static string $resource = CustomAdminRoleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('builtInRoles')->label('Peran Bawaan')->color('gray')->url(RolePermissions::getUrl()),
            CreateAction::make()->label('Tambah Peran')->databaseTransaction(),
        ];
    }
}
