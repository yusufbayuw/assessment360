<x-filament-panels::page>
    <x-filament::section heading="Buat Dokumen">
        <form wire:submit="requestExport" class="space-y-4">
            {{ $this->form }}
            <x-filament::button type="submit">Buat Ekspor</x-filament::button>
        </form>
    </x-filament::section>
    <div wire:poll.15s>
        {{ $this->table }}
    </div>
</x-filament-panels::page>
