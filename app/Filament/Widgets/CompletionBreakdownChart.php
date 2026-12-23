<?php

namespace App\Filament\Widgets;

use App\Enums\PeriodStatus;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\CompletionMonitoring;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

class CompletionBreakdownChart extends ChartWidget
{
    protected ?string $pollingInterval = '60s';

    #[Locked]
    public int $periodId;

    #[Locked]
    public string $group = 'units';

    public static function canView(): bool
    {
        return CompletionMonitoring::allowed(Auth::guard('web')->user());
    }

    public function getHeading(): ?string
    {
        return $this->group === 'units' ? 'Progres per Unit' : 'Progres per Kategori';
    }

    protected function getData(): array
    {
        abort_unless(static::canView(), 403);
        abort_unless(in_array($this->group, ['units', 'categories'], true), 404);
        $period = AssessmentPeriod::visibleTo(Auth::guard('web')->user())->where('status', '!=', PeriodStatus::Draft->value)->findOrFail($this->periodId);
        $rows = collect(app(CompletionMonitoring::class)->summary(Auth::guard('web')->user(), $period)[$this->group]);

        return [
            'labels' => $rows->pluck('name')->all(),
            'datasets' => [
                ['label' => 'Selesai', 'data' => $rows->pluck('complete')->all(), 'backgroundColor' => '#16a34a'],
                ['label' => 'Belum selesai', 'data' => $rows->map(fn (array $row): int => max(0, $row['total'] - $row['complete']))->all(), 'backgroundColor' => '#94a3b8'],
            ],
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return [
            'indexAxis' => 'y',
            'scales' => ['x' => ['stacked' => true, 'beginAtZero' => true, 'ticks' => ['precision' => 0]], 'y' => ['stacked' => true]],
        ];
    }
}
