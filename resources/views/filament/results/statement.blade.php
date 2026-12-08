<x-filament-panels::page>
    @include('filament.result-summary')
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
        </x-filament::section>
    @endif
    <x-filament::section heading="Perbandingan Kategori Penilai">
        <div {{ (new \Illuminate\View\ComponentAttributeBag)->grid(['default' => 1, 'md' => 2])->class(['fi-wi']) }}>
            @foreach($report['categories'] as $category)
                <x-filament::section :heading="$category['name']" compact>
                    @if($category['attributable_self'])
                        <p class="text-sm">Penilaian diri dapat dikaitkan dengan pegawai.</p>
                    @elseif(!($category['anonymous'] ?? true))
                        <p class="text-sm text-amber-600 dark:text-amber-400">Tidak anonim. Skor kelompok kecil dapat dikaitkan dengan penilai.</p>
                    @elseif(isset($category['anonymity_threshold']))
                        <p class="text-sm">Anonim · identitas penilai tidak ditampilkan.</p>
                        @php($minimum = \App\Services\Assessment\CategoryPrivacy::reportMinimum($category))
                        @if($minimum === 1)
                            <p class="text-sm text-amber-600 dark:text-amber-400">Minimum 1: skor dapat berasal dari satu orang dan identitasnya dapat disimpulkan.</p>
                        @elseif($minimum === 2)
                            <p class="text-sm text-amber-600 dark:text-amber-400">Minimum 2 memiliki risiko identifikasi lebih tinggi.</p>
                        @endif
                    @endif
                    @if(isset($category['weight']))
                        <p class="text-sm">Bobot {{ $category['weight'] }}% · minimum {{ \App\Services\Assessment\CategoryPrivacy::reportMinimum($category) }} respons valid.</p>
                    @endif
                    <p class="mt-1 text-sm font-medium">{{ $category['score'] === null ? \App\Enums\ResultStatus::from($category['status'])->label() : number_format($category['score'], 2, ',', '.').' / 100' }}</p>
                    @if($category['score'] === null)
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ \App\Enums\ResultStatus::from($category['status'])->explanation() }}</p>
                    @endif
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
