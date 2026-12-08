<x-filament-panels::page>
    {{ $this->form }}

    @if($period)
        @include('filament.result-summary')
        @livewire(\App\Filament\Widgets\PublishedUnitChart::class, ['periodId' => $period->id], key('published-units-'.$period->id))
    @endif

    {{ $this->table }}
</x-filament-panels::page>
