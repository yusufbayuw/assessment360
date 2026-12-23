<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\DevelopmentPlanResource;
use App\Models\AuditEntry;
use App\Models\DevelopmentPlan;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\Auth;

class ManageDevelopmentPlans extends ManageRecords
{
    protected static string $resource = DevelopmentPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->databaseTransaction()
            ->mutateDataUsing(fn (array $data): array => [...$data, 'created_by' => Auth::guard('web')->id()])
            ->after(fn (DevelopmentPlan $record) => AuditEntry::record('development.created', $record, Auth::guard('web')->user(), ['responsible_employee_id' => $record->responsible_employee_id]))];
    }
}
