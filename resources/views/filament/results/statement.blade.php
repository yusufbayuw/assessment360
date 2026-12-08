<x-filament-panels::page>
    @include('filament.result-summary')
    @if($report['overall']['dimensions'] || collect($report['categories'])->contains('status', \App\Enums\ResultStatus::Valid->value))
        <div class="grid gap-4 lg:grid-cols-2">
            @if($report['overall']['dimensions'])
                @livewire(\App\Filament\Widgets\AggregateDimensionChart::class, ['resultId' => $result->id], key('individual-dimensions-'.$result->id))
            @endif
            @if(collect($report['categories'])->contains('status', \App\Enums\ResultStatus::Valid->value))
                @livewire(\App\Filament\Widgets\AggregateCategoryChart::class, ['resultId' => $result->id], key('individual-categories-'.$result->id))
            @endif
        </div>
    @endif
    @if($report['overall']['dimensions'] || $report['overall']['indicators'])
        <x-filament::section heading="Dimensi dan Indikator">
            @include('filament.report-metrics', ['metrics' => $report['overall']])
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
                    @if($category['dimensions'] || $category['indicators'])
                        <details class="mt-2 text-sm">
                            <summary class="cursor-pointer">Lihat dimensi dan indikator</summary>
                            <div class="mt-2">@include('filament.report-metrics', ['metrics' => $category])</div>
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
