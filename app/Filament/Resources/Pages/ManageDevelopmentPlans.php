<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\DevelopmentPlanResource;
use App\Models\AggregateResult;
use App\Models\AuditEntry;
use App\Models\DevelopmentPlan;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ManageDevelopmentPlans extends ManageRecords
{
    protected static string $resource = DevelopmentPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->databaseTransaction()
            ->mountUsing(function (Schema $schema, array $arguments): void {
                $schema->fill();
                $id = filter_var($arguments['participant'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $actor = Auth::guard('web')->user();
                if (! $id || ! Gate::allows('create', DevelopmentPlan::class)) {
                    return;
                }

                $result = AggregateResult::published()->visibleTo($actor)->where('period_employee_id', $id)->first();
                if (! $result || ! Gate::allows('view', $result) || DevelopmentPlan::where('period_employee_id', $id)->exists()) {
                    return;
                }

                $schema->fillPartially(['period_employee_id' => $id], ['period_employee_id']);
            })
            ->mutateDataUsing(fn (array $data): array => [...$data, 'created_by' => Auth::guard('web')->id()])
            ->after(fn (DevelopmentPlan $record) => AuditEntry::record('development.created', $record, Auth::guard('web')->user(), ['responsible_employee_id' => $record->responsible_employee_id]))];
    }
}
