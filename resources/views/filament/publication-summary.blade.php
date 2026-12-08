<div class="space-y-3">
    <p><strong>{{ $summary['snapshots'] }} dari {{ $summary['participants'] }}</strong> hasil pegawai telah difinalisasi.</p>
    <div class="space-y-2 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
        @foreach(\App\Enums\ResultStatus::cases() as $status)
            @if($status === \App\Enums\ResultStatus::Valid || $summary['counts'][$status->value] > 0)
                <div class="flex items-center justify-between gap-3">
                    <span>{{ $status->label() }}</span>
                    <x-filament::badge :color="$status === \App\Enums\ResultStatus::Valid ? 'success' : 'gray'">{{ $summary['counts'][$status->value] }}</x-filament::badge>
                </div>
            @endif
        @endforeach
        @if($summary['unknown'] > 0)
            <p>Status hasil tidak dikenal: {{ $summary['unknown'] }}. Hubungi administrator.</p>
        @endif
    </div>
    @if($summary['snapshots'] !== $summary['participants'])
        <x-filament::callout color="danger" heading="Snapshot belum lengkap" description="Publikasi tidak dapat dilakukan. Hubungi administrator."/>
    @elseif($summary['counts']['valid'] < $summary['participants'])
        <x-filament::callout color="warning" heading="Ada hasil tanpa skor valid" description="Status tersebut tetap tercatat tanpa skor; publikasi tidak akan mengubahnya menjadi nilai nol."/>
    @endif
    @if($period->publish_not_before?->isFuture())
        <x-filament::callout color="warning" heading="Waktu publikasi belum tiba" :description="$period->publish_not_before->timezone(\App\Models\ApplicationSetting::current()->timezone)->translatedFormat('d M Y, H:i T')" />
    @endif
    <p class="text-sm text-gray-500 dark:text-gray-400">Ringkasan jumlah hasil, bukan daftar skor atau jawaban individu. Kategori tidak anonim atau minimum anonim 1–2 meningkatkan risiko identifikasi. Jika hanya satu orang menilai, skor adalah skor individu walaupun identitasnya disembunyikan. Pastikan penilai telah diberi informasi sebelum publikasi.</p>
</div>
