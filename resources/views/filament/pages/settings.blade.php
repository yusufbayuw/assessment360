<x-filament-panels::page>
    <form wire:submit="save" class="assessment-admin-form">
        {{ $this->form }}
        <x-filament::button type="submit" icon="heroicon-o-check">Simpan Pengaturan</x-filament::button>
    </form>
</x-filament-panels::page>
