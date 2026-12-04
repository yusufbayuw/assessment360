<div class="space-y-3">
    @if ($blockers === [])
        <x-filament::badge color="success">Tidak ada referensi penghalang</x-filament::badge>
        <p>Data akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.</p>
    @else
        <x-filament::badge color="danger">Penghapusan diblokir</x-filament::badge>
        <p>Data masih digunakan oleh:</p>
        @foreach ($blockers as $label => $count)
            <p>{{ $label }}: <strong>{{ $count }}</strong> data</p>
        @endforeach
        <p>Relasi dan histori tetap dipertahankan. Identitas penerima akun penilai tidak ditampilkan.</p>
    @endif
</div>
