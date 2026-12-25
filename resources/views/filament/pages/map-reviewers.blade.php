<x-filament-panels::page>
    <x-filament::section heading="Susun Penugasan" description="Pilih cara menentukan penilai, lalu tinjau pasangan sebelum konfirmasi.">
        <form wire:submit="previewMapping" class="assessment-admin-form">
            {{ $this->form }}
            @error('rows')<p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>@enderror
            <x-filament::button type="submit" icon="heroicon-o-eye">Pratinjau Penugasan</x-filament::button>
        </form>
    </x-filament::section>

    @if($selfSummary !== null)
        <x-filament::section heading="Pratinjau penilaian diri" :description="count($preview).' penugasan baru · '.$selfSummary['already'].' sudah ada'">
            <p class="text-sm">{{ $selfSummary['missing'] }} peserta belum memiliki akun internal. {{ $selfSummary['inactive'] }} peserta memiliki akun tidak aktif. {{ $selfSummary['not_configured'] }} peserta tidak memiliki instrumen penilaian diri.</p>
            @if($selfSummary['missing'] > 0 && \App\Filament\Pages\BulkIssueReviewers::canAccess())
                <div class="mt-3"><x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\BulkIssueReviewers::getUrl(['period' => $previewPeriod])">Terbitkan Akun Internal</x-filament::button></div>
            @endif
            @if($selfSummary['inactive'] > 0 && \App\Filament\Resources\ReviewerAccountResource::canAccess())
                <div class="mt-3"><x-filament::button tag="a" color="gray" :href="\App\Filament\Resources\ReviewerAccountResource::getUrl(parameters: ['filters' => ['assessment_period_id' => ['value' => $previewPeriod], 'credential_status' => ['value' => 'inactive']]])">Periksa Akses Akun</x-filament::button></div>
            @endif
            @if($selfSummary['remaining'] > 0)
                <p class="mt-2 text-sm">Masih ada {{ $selfSummary['remaining'] }} penugasan. Konfirmasi batch ini, lalu buat pratinjau ulang.</p>
            @endif
            @if($preview === [])
                <x-filament::empty-state heading="Tidak ada penugasan diri baru yang dapat dibuat." icon="heroicon-o-user-group" compact :contained="false" />
            @endif
        </x-filament::section>
    @endif

    @if($preview)
        {{ $this->table }}
    @endif
</x-filament-panels::page>
