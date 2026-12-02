<x-filament-panels::page>
    <x-filament::section>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="p-3 text-start">Izin</th>
                        @foreach ($roles as $role)
                            <th class="p-3 text-start">{{ $role->label() }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($permissions as $permission => $label)
                        <tr class="border-t border-gray-200 dark:border-gray-700">
                            <th scope="row" class="p-3 text-start font-medium">{{ $label }}</th>
                            @foreach ($roles as $role)
                                <td class="p-3">{{ $role->allows($permission) ? 'Ya' : '—' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
