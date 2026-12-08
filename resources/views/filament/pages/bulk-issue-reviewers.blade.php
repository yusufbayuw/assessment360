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
                <p>Tidak ada akun baru yang perlu diterbitkan pada pilihan ini.</p>
            @else
                <form method="post" action="{{ route('admin.letters.issue-internal-many') }}" class="assessment-admin-form">
                    @csrf
                    <input type="hidden" name="period_id" value="{{ $previewPeriod }}">
                    <input type="hidden" name="request_id" value="{{ $requestId }}">
                    <div class="max-h-80 overflow-y-auto rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                        <ul class="grid gap-2 sm:grid-cols-2">
                            @foreach($preview as $person)
                                <li>
                                    <input type="hidden" name="employee_ids[]" value="{{ $person['id'] }}">
                                    <span class="font-medium">{{ $person['full_name'] }}</span>
                                    <span class="block text-sm text-gray-500">{{ $person['employee_number'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                    <div class="grid gap-1 min-w-0">
                        <label class="grid gap-1">
                            <span class="text-sm font-medium">Batas akses khusus (opsional)</span>
                            <x-filament::input.wrapper><x-filament::input aria-describedby="bulk-expiry-help" name="expires_at" type="datetime-local"/></x-filament::input.wrapper>
                        </label>
                        <x-field-guidance hint="Kosongkan untuk mengikuti tenggat periode." detail="Jika diisi, batas ini berlaku untuk setiap akun baru pada batch. Harus setelah sekarang dan waktu mulai, paling lambat tenggat periode. Akun yang telah ada tidak ikut diubah." id="bulk-expiry-help" label="Batas akses khusus (opsional)" />
                    </div>
                    @include('filament.pages.reviewer-credential-format')
                    <label class="flex items-start gap-3"><x-filament::input.checkbox name="confirmed" value="1" required aria-describedby="bulk-confirm-help"/><span>Saya menyetujui penerbitan akun baru dan akan menjaga kerahasiaan dokumen.</span></label>
                    <x-field-guidance hint="Centang untuk menerbitkan akun pada pratinjau." detail="Sistem memeriksa ulang penerima saat konfirmasi. Akun lama tidak direset dan penugasan tidak dibuat otomatis. Unduh dokumen dan simpan secara rahasia." id="bulk-confirm-help" label="Konfirmasi penerbitan" />
                    <x-filament::button type="submit" icon="heroicon-o-document-arrow-down">Terbitkan dan Unduh</x-filament::button>
                </form>
            @endif
        </x-filament::section>
    @endif
    <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\IssueReviewerAccounts::getUrl(['period' => $data['period_id'] ?? null])">Kembali ke Penerbitan Akun</x-filament::button>
</x-filament-panels::page>
