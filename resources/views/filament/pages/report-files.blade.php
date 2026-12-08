<x-filament-panels::page>
    <x-filament::section heading="Buat Dokumen" description="Ekspor diproses dalam antrean. Unduh setelah status siap.">
        <form wire:submit="requestExport" class="assessment-admin-form">
            {{ $this->form }}
            <x-filament::button type="submit" icon="heroicon-o-document-arrow-down">Buat Ekspor</x-filament::button>
        </form>
    </x-filament::section>

    @if($hasDelayedExports)
        <x-filament::callout color="warning" heading="Ekspor membutuhkan waktu lebih lama" description="Dokumen masih dalam antrean. Tidak perlu mengirim ulang. Jika terus tertunda, hubungi administrator; gunakan Buat Ulang setelah status gagal atau kedaluwarsa." />
    @endif
    {{ $this->table }}
</x-filament-panels::page>
