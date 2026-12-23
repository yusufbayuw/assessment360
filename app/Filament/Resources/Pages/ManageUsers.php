<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\UserResource;
use App\Models\AuditEntry;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\Auth;

class ManageUsers extends ManageRecords
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->databaseTransaction()
                ->after(fn (User $record) => AuditEntry::record('user.created', $record, Auth::guard('web')->user(), ['role' => $record->roleLabel(), 'scope_unit_id' => $record->scope_unit_id, 'include_subunits' => $record->scope_include_subunits])),
        ];
    }
}
