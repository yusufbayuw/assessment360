<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\AggregateResultResource;
use App\Filament\Widgets\AggregateCategoryChart;
use App\Filament\Widgets\AggregateDimensionChart;
use App\Services\Assessment\PublishedAnalytics;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;

class ViewAggregateResult extends ViewRecord
{
    protected static string $resource = AggregateResultResource::class;

    protected string $view = 'filament.results.statement';

    protected function getViewData(): array
    {
        $this->authorizeAccess();
        $record = $this->getRecord();
        $dimensions = collect($record->report['overall']['dimensions'])->sortByDesc('score');

        return [
            'result' => $record,
            'report' => $record->report,
            'high' => $dimensions->count() > 1 ? $dimensions->first() : null,
            'low' => $dimensions->count() > 1 && $dimensions->first()['score'] > $dimensions->last()['score'] ? $dimensions->last() : null,
            'history' => app(PublishedAnalytics::class)->historical(Auth::guard('web')->user(), $record),
        ];
    }

    protected function getFooterWidgets(): array
    {
        return [
            AggregateDimensionChart::make(['resultId' => $this->record->id]),
            AggregateCategoryChart::make(['resultId' => $this->record->id]),
        ];
    }
}
