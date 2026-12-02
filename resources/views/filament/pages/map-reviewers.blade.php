<x-filament-panels::page>
    <form wire:submit="previewMapping" class="space-y-5">
        {{ $this->form }}
        @error('rows')<p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>@enderror
        <x-filament::button type="submit">Pratinjau Mapping</x-filament::button>
    </form>

    @if($preview)
        <x-filament::section heading="Pratinjau Penugasan">
            <div class="max-h-96 overflow-auto">
                <table class="w-full text-sm">
                    <thead><tr class="text-start"><th class="p-2">Akun</th><th class="p-2">Pegawai</th><th class="p-2">Kategori</th><th class="p-2">Versi</th><th class="p-2">Status</th></tr></thead>
                    <tbody>
                        @foreach($preview as $row)
                            <tr class="border-t border-gray-200 dark:border-gray-700">
                                <td class="p-2">{{ $row['username'] }}</td>
                                <td class="p-2">{{ $row['employee'] }}</td>
                                <td class="p-2">{{ $row['category'] }}</td>
                                <td class="p-2">{{ $row['version'] }}</td>
                                <td class="p-2">{{ $row['existing'] ? 'Sudah Ada' : 'Baru' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-filament::button wire:click="confirmMapping" wire:confirm="Terapkan pasangan pada pratinjau?" class="mt-4">Konfirmasi Mapping</x-filament::button>
        </x-filament::section>
    @endif
</x-filament-panels::page>
