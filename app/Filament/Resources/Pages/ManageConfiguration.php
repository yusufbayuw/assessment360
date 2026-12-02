<?php

namespace App\Filament\Resources\Pages;

use App\Models\AuditEntry;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

abstract class ManageConfiguration extends ManageRecords
{
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->databaseTransaction()
                ->after(fn (Model $record) => AuditEntry::record('configuration.created', $record, Auth::guard('web')->user())),
        ];
    }
}
