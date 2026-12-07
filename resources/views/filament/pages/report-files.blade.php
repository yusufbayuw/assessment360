<x-filament-panels::page>
    <x-filament::section heading="Buat Dokumen" description="Ekspor diproses dalam antrean. Unduh setelah status siap.">
        <form wire:submit="requestExport" class="assessment-admin-form">
            {{ $this->form }}
            <x-filament::button type="submit" icon="heroicon-o-document-arrow-down">Buat Ekspor</x-filament::button>
        </form>
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
