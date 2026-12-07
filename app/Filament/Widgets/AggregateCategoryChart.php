<?php

namespace App\Filament\Widgets;

use App\Enums\ResultStatus;
use App\Models\AggregateResult;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

class AggregateCategoryChart extends ChartWidget
{
    protected ?string $heading = 'Hasil per Kategori';

    protected ?string $pollingInterval = null;

    #[Locked]
    public int $resultId;

    protected function getData(): array
    {
        $result = AggregateResult::published()->findOrFail($this->resultId);
        Gate::authorize('view', $result);
        $categories = collect($result->report['categories'])->where('status', ResultStatus::Valid->value)->values();

        return [
            'datasets' => [['label' => 'Skor Kategori', 'data' => $categories->pluck('score')->all(), 'backgroundColor' => '#087e75']],
            'labels' => $categories->map(fn (array $category): string => $category['name'].($category['attributable_self'] ? ' (diri)' : (($category['anonymous'] ?? true) ? '' : ' (tidak anonim)')))->all(),
        ];
    }

    protected function getOptions(): array
    {
        return ['scales' => ['y' => ['min' => 0, 'max' => 100]]];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
