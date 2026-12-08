<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Pages\ReportFiles;
use App\Filament\Resources\AggregateResultResource;
use App\Services\Assessment\PublishedAnalytics;
use App\Services\Assessment\ReportCatalog;
use Filament\Actions\Action;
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

        return [
            'result' => $record,
            'report' => $record->report,
            'summary' => app(ReportCatalog::class)->summary(Auth::guard('web')->user(), 'individual', ['result_id' => $record->id]),
            'history' => app(PublishedAnalytics::class)->historical(Auth::guard('web')->user(), $record),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportIndividual')->label('Ekspor Laporan')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => ReportFiles::canAccess())
                ->url(fn (): string => ReportFiles::getUrl(['type' => 'individual', 'result' => $this->record->id, 'format' => 'pdf'])),
        ];
    }
}
