<x-filament-panels::page>
    <x-filament::section heading="Pilih penerima akun" description="Pilih pegawai berdasarkan peserta periode, unit, jabatan, atau pilihan nama. Akun yang sudah ada dilewati tanpa mengubah password. Maksimal 100 akun per batch; ulangi pratinjau untuk batch berikutnya.">
        {{ $this->form }}
        <div class="mt-4"><x-filament::button wire:click="previewRecipients" wire:loading.attr="disabled" icon="heroicon-o-eye">Pratinjau Penerima</x-filament::button></div>
    </x-filament::section>
    @if($errors->any())
        <x-filament::callout color="danger" heading="Periksa pilihan">{{ $errors->first() }}</x-filament::callout>
    @endif
    @if($previewPeriod !== null)
        <x-filament::section heading="Konfirmasi batch" :description="count($preview).' akun baru · '.$existingCount.' pegawai sudah memiliki akun (termasuk yang dicabut).'">
            @if($preview === [])
                <x-filament::empty-state heading="Tidak ada akun baru yang perlu diterbitkan pada pilihan ini." icon="heroicon-o-user-group" compact />
            @else
                <form wire:submit="confirmIssuance" class="assessment-admin-form">
                    {{ $this->previewSummary }}
                    {{ $this->confirmationForm }}
                    <x-filament::button type="submit" wire:loading.attr="disabled" icon="heroicon-o-document-arrow-down">Terbitkan dan Unduh</x-filament::button>
                </form>
                @include('filament.credential-post', ['postId' => 'credential-bulk-post', 'postUrl' => route('admin.letters.issue-internal-many')])
            @endif
        </x-filament::section>
    @endif
    <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\IssueReviewerAccounts::getUrl(['period' => $data['period_id'] ?? null])">Kembali ke Penerbitan Akun</x-filament::button>
</x-filament-panels::page>
