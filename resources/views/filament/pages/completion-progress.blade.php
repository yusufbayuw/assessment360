<x-filament-panels::page>
    {{ $this->form }}

    @if($period)
        @livewire(\App\Filament\Widgets\MonitoringOverview::class, ['periodId' => $period->id], key('monitoring-overview-'.$period->id))

        <x-filament::grid :default="1" :lg="2" class="gap-6">
            @livewire(\App\Filament\Widgets\CompletionBreakdownChart::class, ['periodId' => $period->id, 'group' => 'units'], key('monitoring-units-'.$period->id))
            @livewire(\App\Filament\Widgets\CompletionBreakdownChart::class, ['periodId' => $period->id, 'group' => 'categories'], key('monitoring-categories-'.$period->id))
        </x-filament::grid>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
