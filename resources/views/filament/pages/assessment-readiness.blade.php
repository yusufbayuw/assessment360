<x-filament-panels::page>
    <x-filament::section heading="Periksa kesiapan" description="Bedakan kekurangan penugasan dari penilaian yang masih dapat diselesaikan. Tidak membaca isi jawaban.">
        {{ $this->form }}
    </x-filament::section>
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        @foreach(['people' => $active ? 'Pegawai kurang penilai' : 'Pegawai di bawah minimum', 'missing' => $active ? 'Tambahan minimal' : 'Kekurangan pengiriman', 'waiting' => 'Kelompok menunggu', 'complete' => 'Minimum pengiriman tercapai'] as $key => $label)
            <x-filament::section compact><p class="text-sm text-gray-500">{{ $label }}</p><p class="text-2xl font-semibold">{{ number_format($summary[$key], 0, ',', '.') }}</p></x-filament::section>
        @endforeach
    </div>
    @if($active && \App\Filament\Pages\MapReviewers::canAccess())
        <x-filament::callout color="info" heading="Tindakan perbaikan" description="Klik nama pegawai pada kelompok yang kekurangan penilai untuk membuka mapping dengan periode, peserta dan kategori terpilih. Periksa akun dicabut atau kedaluwarsa di Daftar Akun Penilai."/>
    @endif
    {{ $this->table }}
</x-filament-panels::page>
