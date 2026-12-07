<x-filament-panels::page>
    <x-filament::section heading="Templat XLSX">
        <div class="assessment-admin-actions">
            @foreach(\App\Filament\Pages\ImportData::types() as $kind => $label)
                <x-filament::button :href="route('admin.import-template', $kind)" tag="a" color="gray">{{ $label }}</x-filament::button>
            @endforeach
        </div>
    </x-filament::section>
    <x-filament::section heading="Unggah Data" description="Gunakan templat XLSX, lalu validasi sebelum menyimpan.">
    <form wire:submit="previewImport" class="assessment-admin-form">
        {{ $this->form }}
        @foreach(['file', 'rows'] as $field)
            @error($field)<p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>@enderror
        @endforeach
        <x-filament::button type="submit">Validasi dan Pratinjau</x-filament::button>
    </form>
    </x-filament::section>
    @if($previewRows)
        {{ $this->table }}
    @endif
</x-filament-panels::page>
