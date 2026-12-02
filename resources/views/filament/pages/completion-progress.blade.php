<x-filament-panels::page>
    <form method="get" class="flex flex-wrap items-end gap-3">
        <label class="grid gap-1">
            <span class="text-sm font-medium">Periode</span>
            <x-filament::input.wrapper>
                <x-filament::input.select name="period">
                    @foreach($periods as $option)<option value="{{ $option->id }}" @selected($option->id === $period?->id)>{{ $option->name }}</option>@endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <label class="grid gap-1">
            <span class="text-sm font-medium">Status Pengisian</span>
            <x-filament::input.wrapper>
                <x-filament::input.select name="progress">
                    <option value="incomplete" @selected($progress === 'incomplete')>Belum Selesai</option>
                    <option value="completed" @selected($progress === 'completed')>Selesai</option>
                    <option value="all" @selected($progress === 'all')>Semua</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <x-filament::button type="submit" color="gray">Tampilkan</x-filament::button>
    </form>
    @if($period)
        <div class="grid gap-4 md:grid-cols-2">
            @foreach(['units' => 'Pengisian per Unit', 'categories' => 'Pengisian per Kategori'] as $group => $heading)
                <x-filament::section :heading="$heading">
                    <dl class="space-y-2 text-sm">
                        @foreach($summary[$group] as $row)
                            <div class="flex justify-between gap-2"><dt>{{ $row['name'] }}</dt><dd>{{ $row['complete'] }} / {{ $row['total'] }}</dd></div>
                        @endforeach
                    </dl>
                </x-filament::section>
            @endforeach
        </div>
        <x-filament::section heading="Status Penugasan">
            <div class="overflow-x-auto">
                <table class="w-full text-start text-sm">
                    <thead><tr><th class="p-2 text-start">Akun Penilai</th><th class="p-2 text-start">Pegawai</th><th class="p-2 text-start">Kategori</th><th class="p-2 text-start">Status</th></tr></thead>
                    <tbody>
                        @forelse($assignments as $assignment)
                            <tr class="border-t border-gray-200 dark:border-gray-700">
                                <td class="p-2">{{ $assignment->reviewerAccount->username }}</td>
                                <td class="p-2">{{ $assignment->participant->identity_snapshot['name'] }}</td>
                                <td class="p-2">{{ $assignment->categoryLabel() }}</td>
                                <td class="p-2">{{ $assignment->status->label() }}</td>
                            </tr>
                        @empty
                            <tr><td class="p-2" colspan="4">Tidak ada penugasan dengan status ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $assignments->links() }}
        </x-filament::section>
    @else
        <x-filament::section>Belum ada periode yang dijadwalkan.</x-filament::section>
    @endif
</x-filament-panels::page>
