<x-filament-panels::page>
    <x-filament::section heading="Templat XLSX">
        <div class="flex flex-wrap gap-3">
            @foreach(\App\Filament\Pages\ImportData::types() as $kind => $label)
                <x-filament::button :href="route('admin.import-template', $kind)" tag="a" color="gray">{{ $label }}</x-filament::button>
            @endforeach
        </div>
    </x-filament::section>
    <form wire:submit="previewImport" class="space-y-4">
        {{ $this->form }}
        @foreach(['file', 'rows'] as $field)
            @error($field)<p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>@enderror
        @endforeach
        <x-filament::button type="submit">Validasi dan Pratinjau</x-filament::button>
    </form>
    @if($previewRows)
        <x-filament::section heading="Pratinjau Impor">
            <p class="mb-3 text-sm">{{ count($previewRows) }} dari {{ $previewCount }} baris ditampilkan.</p>
            <div class="overflow-x-auto">
                <table class="w-full text-start text-sm">
                    <tbody>
                        @foreach($previewRows as $row)
                            <tr class="border-t border-gray-200 dark:border-gray-700">
                                @foreach($row as $value)<td class="p-2">{{ $value }}</td>@endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-filament::button wire:click="applyImport" wire:confirm="Terapkan semua baris yang divalidasi?" class="mt-4">Konfirmasi Impor</x-filament::button>
        </x-filament::section>
    @endif
</x-filament-panels::page>
