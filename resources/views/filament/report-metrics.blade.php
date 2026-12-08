@php($indicators = collect($metrics['indicators'])->groupBy(fn ($metric, $code) => \Illuminate\Support\Str::before((string) $code, '.')))
<div class="space-y-3">
    @foreach($metrics['dimensions'] as $code => $dimension)
        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="flex items-baseline justify-between gap-3 font-semibold">
                <span>{{ $dimension['label'] }}</span><span class="tabular-nums shrink-0">{{ number_format($dimension['score'], 2, ',', '.') }}</span>
            </div>
            @if($indicators->has($code))
                <dl class="mt-2 space-y-1 border-t border-gray-200 pt-2 text-sm dark:border-gray-700">
                    @foreach($indicators->get($code) as $indicator)
                        <div class="flex justify-between gap-3"><dt>{{ $indicator['label'] }}</dt><dd class="tabular-nums shrink-0">{{ number_format($indicator['score'], 2, ',', '.') }}</dd></div>
                    @endforeach
                </dl>
            @endif
        </div>
    @endforeach
    @php($other = $indicators->except(array_keys($metrics['dimensions'])))
    @if($other->isNotEmpty())
        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <p class="font-semibold">Indikator lain</p>
            <dl class="mt-2 space-y-1 text-sm">
                @foreach($other->flatten(1) as $indicator)
                    <div class="flex justify-between gap-3"><dt>{{ $indicator['label'] }}</dt><dd class="tabular-nums shrink-0">{{ number_format($indicator['score'], 2, ',', '.') }}</dd></div>
                @endforeach
            </dl>
        </div>
    @endif
</div>
