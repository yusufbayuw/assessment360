<x-filament-panels::page>
    <form wire:submit="save" class="assessment-admin-form">
        {{ $this->form }}
        @if ($this->settingsConflict)
            <x-filament::callout color="warning" icon="heroicon-o-exclamation-triangle" heading="Draf belum tersimpan" description="Pengaturan telah disimpan di sesi lain. Tinjau atau catat perubahan Anda sebelum memuat ulang." role="status">
                <x-slot name="footer">
                    {{ $this->reloadSettingsAction }}
                </x-slot>
            </x-filament::callout>
        @endif
        <x-filament::button type="submit" icon="heroicon-o-check">Simpan Pengaturan</x-filament::button>
    </form>
</x-filament-panels::page>
