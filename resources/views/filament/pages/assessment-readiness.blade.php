<x-filament-panels::page>
    <x-filament::section heading="Periksa kesiapan" description="Bedakan kekurangan penugasan dari penilaian yang masih dapat diselesaikan. Tidak membaca isi jawaban.">
        {{ $this->form }}
    </x-filament::section>
    {{ $this->statistics }}
    @if($active && \App\Filament\Pages\MapReviewers::canAccess())
        <x-filament::callout color="info" heading="Tindakan perbaikan" description="Klik nama pegawai pada kelompok yang kekurangan penilai untuk membuka mapping dengan periode, peserta dan kategori terpilih. Periksa akun dicabut atau kedaluwarsa di Daftar Akun Penilai."/>
    @endif
    {{ $this->table }}
</x-filament-panels::page>
