<x-filament-panels::page>
    <x-filament::section heading="Konfigurasi Penilaian per Peserta" :description="$period->name">
        <div class="assessment-admin-prose">
        @if ($draft)
            <p>Template default: {{ $period->scoringPolicy?->name ?? 'Tidak digunakan' }}. Pilih template untuk mempercepat pengaturan atau atur kategori, bobot, minimum penilai, dan instrumen sendiri. Konfigurasi khusus menggantikan default sepenuhnya.</p>
            <p>Total bobot harus 100%. Minimum penilai dan mode anonimitas dapat diatur per kategori. Seluruh konfigurasi dibekukan ketika periode dijadwalkan.</p>
        @else
            <p>Periode telah dibekukan. Konfigurasi penilaian historis tersedia dalam mode baca saja.</p>
        @endif
        </div>
    </x-filament::section>
    @if($draft)
        <x-filament::section heading="Kesiapan Konfigurasi" compact>
            @include('filament.configuration-readiness')
        </x-filament::section>
    @endif
    {{ $this->table }}
</x-filament-panels::page>
