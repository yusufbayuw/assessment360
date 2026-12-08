<?php

namespace App\Filament\Widgets;

use App\Models\AggregateResult;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

class AggregateDimensionChart extends ChartWidget
{
    protected ?string $heading = 'Profil Dimensi';

    protected ?string $pollingInterval = null;

    #[Locked]
    public int $resultId;

    protected function getData(): array
    {
        $result = AggregateResult::published()->findOrFail($this->resultId);
        Gate::authorize('view', $result);
        $dimensions = array_values($result->report['overall']['dimensions']);

        return [
            'datasets' => [[
                'label' => 'Skor Dimensi', 'data' => array_column($dimensions, 'score'),
                'backgroundColor' => 'rgba(8,126,117,0.22)', 'borderColor' => '#087e75',
            ]],
            'labels' => array_column($dimensions, 'label'),
        ];
    }

    protected function getOptions(): array
    {
        return ['scales' => [
            'x' => ['display' => false, 'grid' => ['display' => false]],
            'y' => ['display' => false, 'grid' => ['display' => false]],
            'r' => ['min' => 0, 'max' => 100, 'ticks' => ['stepSize' => 20]],
        ]];
    }

    protected function getType(): string
    {
        return 'radar';
    }
}
