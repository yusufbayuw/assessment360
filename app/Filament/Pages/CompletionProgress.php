<?php

namespace App\Filament\Pages;

use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Filament\Widgets\MonitoringOverview;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\CompletionMonitoring;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

class CompletionProgress extends Page
{
    protected static ?string $title = 'Monitoring Pengisian';

    protected static string|\UnitEnum|null $navigationGroup = 'Pelaksanaan';

    protected string $view = 'filament.pages.completion-progress';

    #[Locked]
    public ?int $periodId = null;

    public static function canAccess(): bool
    {
        return CompletionMonitoring::allowed(Auth::guard('web')->user());
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $selection = request()->integer('period');
        $this->periodId = $selection ?: AssessmentPeriod::where('status', '!=', PeriodStatus::Draft->value)->latest('starts_at')->value('id');
    }

    protected function getHeaderWidgets(): array
    {
        return $this->periodId === null ? [] : [MonitoringOverview::make(['periodId' => $this->periodId])];
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $periods = AssessmentPeriod::where('status', '!=', PeriodStatus::Draft->value)->latest('starts_at')->get(['id', 'name']);
        $period = $periods->contains('id', $this->periodId) ? AssessmentPeriod::find($this->periodId) : null;
        $actor = Auth::guard('web')->user();
        $monitoring = app(CompletionMonitoring::class);
        $progress = request()->query('progress', 'incomplete');
        if (! in_array($progress, ['incomplete', 'completed', 'all'], true)) {
            $progress = 'incomplete';
        }

        return [
            'periods' => $periods,
            'period' => $period,
            'summary' => $period ? $monitoring->summary($actor, $period) : null,
            'progress' => $progress,
            'assignments' => $period ? $monitoring->assignments($actor, $period)
                ->when($progress === 'incomplete', fn ($query) => $query->where('status', '!=', AssignmentStatus::Completed->value))
                ->when($progress === 'completed', fn ($query) => $query->where('status', AssignmentStatus::Completed->value))
                ->with(['reviewerAccount', 'participant', 'period'])->orderBy('id')->paginate(25)->withQueryString() : null,
        ];
    }
}
