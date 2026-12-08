<x-filament-panels::page>
    <x-filament::section heading="Pilih penugasan" description="SDM dan Administrator Sistem dapat mengganti atau membatalkan penugasan selama periode aktif dan belum terkirim.">
        {{ $this->form }}
    </x-filament::section>
    <x-filament::callout color="warning" heading="Kerahasiaan penilaian" description="Penugasan selesai tidak dapat dikoreksi. Sistem tidak menyediakan hubungan antara identitas penilai dan jawaban terkirim." />
    {{ $this->table }}
</x-filament-panels::page>
