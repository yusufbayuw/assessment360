<x-filament-panels::page>
    <x-filament::section heading="Surat Penugasan Rahasia" description="Terbitkan atau atur ulang kredensial melalui unduhan langsung PDF atau Excel yang rahasia.">
        @if($errors->any())
            <x-filament::callout color="danger" heading="Periksa pilihan">{{ $errors->first() }}</x-filament::callout>
        @endif

        @if($batch)
            <div class="assessment-admin-form">
                {{ $this->batchSummary }}
                @if($operation === 'reset')
                    <x-filament::callout color="warning" heading="Konfirmasi Reset Kata Sandi Massal" description="Seluruh kata sandi lama dan sesi aktif akun yang dipilih akan dinonaktifkan. Simpan surat baru secara rahasia. Cetak ulang dapat dilakukan selama akun berlaku." />
                @else
                    @if($batch->count() > 1)
                        <x-filament::callout color="info" heading="Surat individual ZIP" description="ZIP berisi satu PDF per penerima (2–25 akun dengan kredensial aktif). Ekstrak secara lokal dan serahkan hanya surat yang sesuai kepada masing-masing penerima; jangan bagikan seluruh ZIP." />
                    @endif
                    <x-filament::callout color="warning" heading="Kredensial rahasia" description="Lihat, salin, atau unduh kata sandi aktif jika salinan terenkripsi tersedia. Akun lama memerlukan reset terlebih dahulu. Akses dicatat pada log audit; tidak mengubah kata sandi atau sesi." />
                    @if($batch->count() === 1 && !($availableCredentials[$batch->first()->id] ?? false) && app(\App\Services\Assessment\ReviewerLetterSecrets::class)->eligible($batch->first()))
                        <x-filament::button tag="a" color="warning" icon="heroicon-o-key" :href="\App\Filament\Pages\IssueReviewerAccounts::getUrl(['account' => $batch->first()->id])">Reset dan Unduh</x-filament::button>
                    @endif
                @endif
                {{ $this->confirmationForm }}
                <div class="assessment-admin-actions">
                    @if($operation === 'reset')
                        <x-filament::button wire:click="submitConfirmation" wire:loading.attr="disabled" color="danger" icon="heroicon-o-arrow-path">Reset dan Unduh</x-filament::button>
                    @else
                        @if($batch->count() === 1)
                            <x-filament::button wire:click="submitConfirmation('view')" wire:loading.attr="disabled" icon="heroicon-o-eye">Lihat / Salin Kredensial</x-filament::button>
                        @endif
                        <x-filament::button wire:click="submitConfirmation('pdf')" wire:loading.attr="disabled" icon="heroicon-o-printer">Unduh Surat PDF</x-filament::button>
                        <x-filament::button wire:click="submitConfirmation('xlsx')" wire:loading.attr="disabled" color="gray" icon="heroicon-o-arrow-down-tray">Unduh Excel Rahasia</x-filament::button>
                        @if($batch->count() >= 2 && $batch->count() <= \App\Services\Assessment\AssignmentLetters::ZIP_MAX_ACCOUNTS && !in_array(false, $availableCredentials, true))
                            <x-filament::button wire:click="submitConfirmation('zip')" wire:loading.attr="disabled" color="gray" icon="heroicon-o-archive-box-arrow-down">Unduh Surat Individual ZIP</x-filament::button>
                        @endif
                    @endif
                    <x-filament::button tag="a" color="gray" :href="\App\Filament\Resources\ReviewerAccountResource::getUrl()">Batal</x-filament::button>
                </div>
                @include('filament.credential-post', ['postId' => 'credential-confirmation-post', 'postUrl' => route('admin.letters.batch')])
            </div>
        @elseif($account)
            <div class="assessment-admin-form">
                <x-filament::callout color="warning" heading="Atur ulang kata sandi" :description="$account->username.' — sesi yang masih aktif akan berakhir dan surat baru akan diunduh.'" />
                {{ $this->confirmationForm }}
                <x-filament::button wire:click="submitConfirmation" wire:loading.attr="disabled" color="danger" icon="heroicon-o-arrow-path">Atur Ulang dan Unduh</x-filament::button>
                @include('filament.credential-post', ['postId' => 'credential-confirmation-post', 'postUrl' => route('admin.letters.reset', $account)])
            </div>
        @elseif($periods->isNotEmpty())
            <form wire:submit="prepareIssue" class="assessment-admin-form">
                @if($period)
                    <x-filament::button tag="a" icon="heroicon-o-user-group" :href="\App\Filament\Pages\BulkIssueReviewers::getUrl(['period' => $period->id])">Terbitkan Akun Internal Massal</x-filament::button>
                @else
                    <x-filament::callout color="warning" heading="Pilih Periode yang Berlaku" description="Pilih periode yang masih terbuka atau terjadwal sebelum menerbitkan akun."/>
                @endif
                <p class="text-sm text-gray-600 dark:text-gray-400">Format akun baru: <strong>{{ $usernamePrefix }}-XXXXXXXX</strong> (8 karakter acak). Awalan mengikuti pengaturan saat penerbitan.</p>
                {{ $this->form }}
                @if($period)
                    <x-filament::callout color="info" heading="Distribusi rahasia" description="Kata sandi tersimpan sebagai hash untuk login dan salinan terenkripsi untuk cetak ulang selama akun berlaku. Excel berisi daftar kredensial, bukan surat bertemplat. Simpan dan bagikan secara rahasia."/>
                    @if($this->preview !== null)
                        {{ $this->previewSummary }}
                    @endif
                    <div><x-filament::button type="submit" wire:loading.attr="disabled" icon="heroicon-o-document-arrow-down">{{ $this->preview !== null ? 'Konfirmasi dan Unduh Surat Rahasia' : 'Terbitkan dan Unduh Surat Rahasia' }}</x-filament::button></div>
                @endif
            </form>
            @include('filament.credential-post', ['postId' => 'credential-issue-post', 'postUrl' => route('admin.letters.issue')])
        @else
            <x-filament::empty-state heading="Belum ada periode yang dapat menerima akun" description="Jadwalkan periode sebelum menerbitkan akun penilai." icon="heroicon-o-calendar-days" />
        @endif
    </x-filament::section>
</x-filament-panels::page>
