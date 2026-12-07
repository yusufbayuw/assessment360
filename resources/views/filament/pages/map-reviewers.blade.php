<x-filament-panels::page>
    <x-filament::section heading="Susun Penugasan" description="Pilih cara mapping, lalu tinjau pasangan sebelum konfirmasi.">
        <form wire:submit="previewMapping" class="assessment-admin-form">
            {{ $this->form }}
            @error('rows')<p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>@enderror
            <x-filament::button type="submit" icon="heroicon-o-eye">Pratinjau Mapping</x-filament::button>
        </form>
    </x-filament::section>

    @if($preview)
        {{ $this->table }}
    @endif
</x-filament-panels::page>
