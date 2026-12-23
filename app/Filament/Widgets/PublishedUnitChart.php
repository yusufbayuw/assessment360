<?php

namespace App\Filament\Widgets;

use App\Enums\PeriodStatus;
use App\Enums\ResultStatus;
use App\Models\AggregateResult;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\PublishedAnalytics;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

class PublishedUnitChart extends ChartWidget
{
    protected ?string $heading = 'Perbandingan Skor Unit yang Dapat Ditampilkan';

    protected ?string $pollingInterval = null;

    #[Locked]
    public int $periodId;

    public static function canView(): bool
    {
        return Gate::allows('viewAny', AggregateResult::class);
    }

    protected function getData(): array
    {
        Gate::authorize('viewAny', AggregateResult::class);
        $period = AssessmentPeriod::visibleTo(Auth::guard('web')->user())->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value])->findOrFail($this->periodId);
        $rows = app(PublishedAnalytics::class)->unitSummaries(Auth::guard('web')->user(), $period)->where('status', ResultStatus::Valid->value)->values();

        return [
            'labels' => $rows->pluck('unit')->all(),
            'datasets' => [['label' => 'Skor agregat', 'data' => $rows->pluck('score')->all(), 'backgroundColor' => '#087e75']],
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return ['indexAxis' => 'y', 'scales' => ['x' => ['min' => 0, 'max' => 100]]];
    }
}
