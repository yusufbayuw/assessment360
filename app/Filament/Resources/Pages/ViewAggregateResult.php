<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Pages\ReportFiles;
use App\Filament\Resources\AggregateResultResource;
use App\Filament\Resources\DevelopmentPlanResource;
use App\Filament\Support\ReadOnlyPresentation;
use App\Models\DevelopmentPlan;
use App\Services\Assessment\PublishedAnalytics;
use App\Services\Assessment\ReportCatalog;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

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
        $plan = DevelopmentPlanResource::canAccess()
            ? DevelopmentPlan::where('period_employee_id', $this->getRecord()->period_employee_id)->first()
            : null;

        return [
            Action::make('developmentFollowup')
                ->label($plan ? 'Kelola Tindak Lanjut' : 'Buat Tindak Lanjut')
                ->icon($plan ? 'heroicon-o-academic-cap' : 'heroicon-o-plus')
                ->visible(fn (): bool => DevelopmentPlanResource::canAccess() && ($plan
                    ? Gate::allows('update', $plan)
                    : Gate::allows('create', DevelopmentPlan::class)))
                ->url(fn (): string => DevelopmentPlanResource::getUrl(parameters: $plan
                    ? ['tableAction' => 'edit', 'tableActionRecord' => $plan->getKey()]
                    : ['action' => 'create', 'actionArguments' => ['participant' => $this->getRecord()->period_employee_id]])),

            Action::make('exportIndividual')->label('Ekspor Laporan')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => app(ReportCatalog::class)->available(Auth::guard('web')->user(), 'individual'))
                ->url(fn (): string => ReportFiles::getUrl(['type' => 'individual', 'result' => $this->record->id, 'format' => 'pdf'])),
        ];
    }
}
