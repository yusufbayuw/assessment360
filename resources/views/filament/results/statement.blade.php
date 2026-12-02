<x-filament-panels::page>
    <div {{ (new \Illuminate\View\ComponentAttributeBag)->grid(['default' => 1, 'md' => 2])->class(['fi-wi']) }}>
        <x-filament::section heading="Pegawai">
            <p class="text-xl font-semibold">{{ $result->participant->identity_snapshot['name'] }}</p>
            <p class="mt-1 text-sm">{{ $result->participant->identity_snapshot['position'] }} · {{ $result->participant->identity_snapshot['unit'] }}</p>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ $result->period->name }}</p>
        </x-filament::section>
        <x-filament::section heading="Skor Agregat">
            <p class="text-xl font-semibold">{{ $report['overall']['score'] === null ? '—' : number_format($report['overall']['score'], 2, ',', '.') }}</p>
            <x-filament::badge :color="$report['overall']['status'] === 'valid' ? 'success' : 'gray'">{{ \App\Enums\ResultStatus::from($report['overall']['status'])->label() }}</x-filament::badge>
            @if($report['self_gap'] !== null)
                <p class="mt-2 text-sm">Selisih penilaian diri terhadap agregat {{ number_format($report['self_gap'], 2, ',', '.') }} poin</p>
            @endif
        </x-filament::section>
    </div>
    @if($report['overall']['dimensions'])
        <x-filament::section heading="Dimensi dan Indikator">
            <dl class="grid gap-3 md:grid-cols-2">
                @foreach($report['overall']['dimensions'] as $metric)
                    <div><dt class="font-medium">{{ $metric['label'] }}</dt><dd>{{ number_format($metric['score'], 2, ',', '.') }}</dd></div>
                @endforeach
                @foreach($report['overall']['indicators'] as $metric)
                    <div><dt class="text-sm">{{ $metric['label'] }}</dt><dd>{{ number_format($metric['score'], 2, ',', '.') }}</dd></div>
                @endforeach
            </dl>
            @if($high && $low)
                <p class="mt-4 text-sm">Dimensi terkuat <strong>{{ $high['label'] }}</strong>. Prioritas pengembangan <strong>{{ $low['label'] }}</strong>.</p>
            @endif
        </x-filament::section>
    @endif
    <x-filament::section heading="Perbandingan Kategori Penilai">
        <div {{ (new \Illuminate\View\ComponentAttributeBag)->grid(['default' => 1, 'md' => 2])->class(['fi-wi']) }}>
            @foreach($report['categories'] as $category)
                <x-filament::section :heading="$category['name']" compact>
                    @if($category['attributable_self'])<p class="text-sm">Penilaian diri dapat dikaitkan dengan pegawai.</p>@endif
                    <p class="mt-1 text-sm">{{ $category['score'] === null ? \App\Enums\ResultStatus::from($category['status'])->label() : number_format($category['score'], 2, ',', '.') }}</p>
                    @if($category['dimensions'])
                        <details class="mt-2 text-sm">
                            <summary class="cursor-pointer">Lihat dimensi dan indikator</summary>
                            <dl class="mt-2 space-y-1">
                                @foreach([$category['dimensions'], $category['indicators']] as $metrics)
                                    @foreach($metrics as $metric)
                                        <div class="flex justify-between gap-2"><dt>{{ $metric['label'] }}</dt><dd>{{ number_format($metric['score'], 2, ',', '.') }}</dd></div>
                                    @endforeach
                                @endforeach
                            </dl>
                        </details>
                    @endif
                </x-filament::section>
            @endforeach
        </div>
    </x-filament::section>
    @if($history->isNotEmpty())
        <x-filament::section heading="Riwayat yang Sebanding">
            <dl class="space-y-2 text-sm">
                @foreach($history as $earlier)
                    <div class="flex justify-between">
                        <dt>{{ $earlier->period->name }}</dt>
                        <dd>{{ number_format($earlier->report['overall']['score'], 2, ',', '.') }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-filament::section>
    @endif
</x-filament-panels::page>
