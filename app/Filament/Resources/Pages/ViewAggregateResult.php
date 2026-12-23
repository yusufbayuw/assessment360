<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Pages\ReportFiles;
use App\Filament\Resources\AggregateResultResource;
use App\Filament\Support\ReadOnlyPresentation;
use App\Services\Assessment\PublishedAnalytics;
use App\Services\Assessment\ReportCatalog;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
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
        ];
    }

    public function reportSummary(Schema $schema): Schema
    {
        $this->authorizeAccess();

        return $schema->components(fn (): array => ReadOnlyPresentation::summary(app(ReportCatalog::class)->summary(Auth::guard('web')->user(), 'individual', ['result_id' => $this->getRecord()->id])));
    }

    public function reportDetails(Schema $schema): Schema
    {
        $this->authorizeAccess();

        return $schema->components(fn (): array => ReadOnlyPresentation::report($this->getRecord()->report, app(PublishedAnalytics::class)->historical(Auth::guard('web')->user(), $this->getRecord())));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportIndividual')->label('Ekspor Laporan')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => app(ReportCatalog::class)->available(Auth::guard('web')->user(), 'individual'))
                ->url(fn (): string => ReportFiles::getUrl(['type' => 'individual', 'result' => $this->record->id, 'format' => 'pdf'])),
        ];
    }
}
