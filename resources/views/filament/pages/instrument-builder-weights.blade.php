@php($total = array_sum(array_column($items, 'weight')))
<div class="assessment-builder-item assessment-builder-weights space-y-2 rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
    <p class="font-medium">Bobot {{ match($level) { 'dimension' => 'seluruh dimensi', 'indicator' => 'indikator dalam dimensi ini', 'question' => 'pertanyaan dalam indikator ini' } }}</p>
    <div class="assessment-builder-meta flex flex-wrap items-center gap-2">
        <x-filament::badge color="gray">{{ \App\Services\Assessment\InstrumentBuilderState::MODES[$mode] }}</x-filament::badge>
        <x-filament::badge :color="abs($total - 100) < 0.00001 ? 'success' : 'warning'">{{ round($total, 5) }}%</x-filament::badge>
        <x-filament::button size="xs" color="gray" wire:click="mountAction('weightMode', { level: '{{ $level }}', dimension: {{ $d }}, indicator: {{ $i }} })">Atur Bobot</x-filament::button>
    </div>
    <p class="text-gray-500">Total kelompok bernilai harus 100%. Kelompok tanpa skor boleh 0%. Mode manual: edit bobot masing-masing item pada Pengaturan Lanjutan.</p>
</div>
