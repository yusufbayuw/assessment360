<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\AssessmentPeriodResource;
use App\Models\AssessmentPeriod;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageAssessmentPeriods extends ManageRecords
{
    protected static string $resource = AssessmentPeriodResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->using(fn (array $data): AssessmentPeriod => AssessmentPeriodResource::persist($data))];
    }
}
