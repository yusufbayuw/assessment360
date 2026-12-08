<div class="space-y-3">
    @php($blocked = false)
    @foreach($readiness['checks'] as $key => $label)
        @php($passed = in_array($key, $readiness['passed'], true))
        <div class="flex items-start justify-between gap-3">
            <span>{{ $label }}</span>
            <x-filament::badge :color="$passed ? 'success' : ($blocked ? 'gray' : 'warning')">{{ $passed ? 'Siap' : ($blocked ? 'Belum diperiksa' : 'Perlu diperbaiki') }}</x-filament::badge>
        </div>
        @if(!$passed) @php($blocked = true) @endif
    @endforeach
    @if($readiness['ready'])
        <x-filament::callout color="success" heading="Konfigurasi siap dijadwalkan" description="Pemeriksaan konfigurasi saat ini lulus. Akun dan penugasan dapat disiapkan setelah periode dijadwalkan."/>
    @else
        <x-filament::callout color="warning" heading="Perbaiki konfigurasi terlebih dahulu" :description="$readiness['message']"/>
        <p class="text-sm text-gray-500 dark:text-gray-400">Pemeriksaan berhenti pada kendala pertama. Perbaiki bagian terkait, lalu periksa kembali.</p>
    @endif
    <p class="text-sm text-gray-500 dark:text-gray-400">Pemeriksaan ini tidak mengubah data. Sistem memvalidasi ulang ketika periode dijadwalkan.</p>
</div>
