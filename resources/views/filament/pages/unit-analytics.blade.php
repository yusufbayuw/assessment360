<x-filament-panels::page>
    @if($period)
        <form method="get" class="flex flex-wrap items-end gap-3">
            <label class="grid gap-1">
                <span class="text-sm font-medium">Periode</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select name="period">
                        @foreach($periods as $option)<option value="{{ $option->id }}" @selected($option->id === $period->id)>{{ $option->name }}</option>@endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            <x-filament::button type="submit" color="gray">Tampilkan</x-filament::button>
        </form>
        <x-filament::section heading="Rekap Unit Organisasi">
            <dl class="space-y-3">
                @foreach($summaries as $row)
                    <div class="flex justify-between gap-3">
                        <dt>{{ $row['unit'] }}</dt>
                        <dd>{{ $row['score'] === null ? \App\Enums\ResultStatus::from($row['status'])->label() : number_format($row['score'], 2, ',', '.') }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-filament::section>
    @else
        <x-filament::section>Belum ada hasil yang dipublikasikan.</x-filament::section>
    @endif
</x-filament-panels::page>
