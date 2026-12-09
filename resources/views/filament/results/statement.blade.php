<x-filament-panels::page>
    {{ $this->reportSummary }}
    @if($report['overall']['dimensions'] || collect($report['categories'])->contains('status', \App\Enums\ResultStatus::Valid->value))
        <div class="grid gap-4 lg:grid-cols-2">
            @if($report['overall']['dimensions'])
                @livewire(\App\Filament\Widgets\AggregateDimensionChart::class, ['resultId' => $result->id], key('individual-dimensions-'.$result->id))
            @endif
            @if(collect($report['categories'])->contains('status', \App\Enums\ResultStatus::Valid->value))
                @livewire(\App\Filament\Widgets\AggregateCategoryChart::class, ['resultId' => $result->id], key('individual-categories-'.$result->id))
            @endif
        </div>
    @endif
    {{ $this->reportDetails }}
</x-filament-panels::page>
