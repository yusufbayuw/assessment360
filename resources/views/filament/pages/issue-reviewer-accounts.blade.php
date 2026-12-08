<x-filament-panels::page>
    <x-filament::section heading="Surat Penugasan Rahasia" description="Terbitkan atau atur ulang kredensial melalui unduhan langsung PDF atau Excel yang rahasia.">
        @if($errors->any())
            <ul class="mb-4 list-inside list-disc text-danger-600 dark:text-danger-400" role="alert">
                @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif

        @if($batch)
            <form method="post" action="{{ route('admin.letters.batch') }}" class="assessment-admin-form">
                @csrf
                <input type="hidden" name="operation" value="{{ $operation }}">
                <input type="hidden" name="request_id" value="{{ $requestId }}">
                <div class="assessment-admin-prose">
                    <p class="font-semibold">{{ $operation === 'reset' ? 'Konfirmasi Reset Kata Sandi Massal' : ($batch->count() === 1 ? 'Cetak Ulang Surat Rahasia' : 'Cetak Ulang Surat Massal') }}</p>
                    <p>Periode: {{ $batch->first()->period->name }} · {{ $batch->count() }} akun dipilih.</p>
                    <ul class="grid gap-2 sm:grid-cols-2">
                        @foreach($batch as $selected)
                            <li class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                                <input type="hidden" name="account_ids[]" value="{{ $selected->id }}">
                                <span>{{ $selected->username }}</span>
                                @if($operation === 'print')
                                    <span class="block text-sm text-gray-500">{{ ($availableCredentials[$selected->id] ?? false) ? 'Salinan kredensial tersedia' : 'Kata sandi tidak tersedia atau akun tidak aktif' }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
                @if($operation === 'reset')
                    <x-filament::callout color="warning" heading="Perubahan kredensial" description="Seluruh kata sandi lama dan sesi aktif akun yang dipilih akan dinonaktifkan. Simpan surat baru secara rahasia. Cetak ulang dapat dilakukan selama akun berlaku." />
                    @include('filament.pages.reviewer-credential-format')
                    <label class="flex items-start gap-3">
                        <x-filament::input.checkbox name="confirmed" value="1" required aria-describedby="reset-confirm-help" />
                        <span class="text-sm">Saya memahami dampak reset dan menyetujui penerbitan kredensial baru untuk semua akun di atas.</span>
                    </label>
                    <x-field-guidance hint="Centang untuk menyetujui reset seluruh akun terpilih." detail="Reset mengganti password dan menonaktifkan sesi lama. Penugasan dan respons terkirim tetap ada. Distribusikan kredensial baru hanya kepada penerima." id="reset-confirm-help" label="Konfirmasi" />
                    <div class="assessment-admin-actions">
                        <x-filament::button type="submit" color="danger" icon="heroicon-o-arrow-path">Reset dan Unduh</x-filament::button>
                        <x-filament::button tag="a" color="gray" :href="\App\Filament\Resources\ReviewerAccountResource::getUrl()">Batal</x-filament::button>
                    </div>
                @else
                    @if($batch->count() > 1)
                        <p class="text-sm text-gray-500">ZIP berisi satu PDF per penerima (2–25 akun dengan kredensial aktif). Pilih batch lebih kecil bila diperlukan. Ekstrak secara lokal dan serahkan hanya surat yang sesuai kepada masing-masing penerima; jangan bagikan seluruh ZIP.</p>
                    @endif
                    <x-filament::callout color="warning" heading="Kredensial rahasia" description="Lihat, salin, atau unduh kata sandi aktif jika salinan terenkripsi tersedia. Akun lama memerlukan reset terlebih dahulu. Akses dicatat pada log audit; tidak mengubah kata sandi atau sesi." />
                    @if($batch->count() === 1 && !($availableCredentials[$batch->first()->id] ?? false) && app(\App\Services\Assessment\ReviewerLetterSecrets::class)->eligible($batch->first()))
                        <x-filament::button tag="a" color="warning" icon="heroicon-o-key" :href="\App\Filament\Pages\IssueReviewerAccounts::getUrl(['account' => $batch->first()->id])">Reset dan Unduh</x-filament::button>
                    @endif
                    <label class="flex items-start gap-3">
                        <x-filament::input.checkbox name="confirmed" value="1" required aria-describedby="reprint-confirm-help" />
                        <span class="text-sm">Saya berwenang mengunduh kredensial dan akan menyerahkan surat hanya kepada penerima yang bersangkutan.</span>
                    </label>
                    <x-field-guidance hint="Centang jika berwenang mengakses kredensial." detail="Cetak ulang atau lihat/salin tidak mereset password. Akses tercatat di audit. Dokumen berisi data rahasia; jangan membagikan batch kepada penerima individual." id="reprint-confirm-help" label="Konfirmasi" />
                    <div class="assessment-admin-actions">
                        @if($batch->count() === 1)
                            <x-filament::button type="submit" name="format" value="view" icon="heroicon-o-eye">Lihat / Salin Kredensial</x-filament::button>
                        @endif
                        <x-filament::button type="submit" name="format" value="pdf" icon="heroicon-o-printer">Unduh Surat PDF</x-filament::button>
                        <x-filament::button type="submit" name="format" value="xlsx" color="gray" icon="heroicon-o-arrow-down-tray">Unduh Excel Rahasia</x-filament::button>
                        @if($batch->count() >= 2 && $batch->count() <= \App\Services\Assessment\AssignmentLetters::ZIP_MAX_ACCOUNTS && !in_array(false, $availableCredentials, true))
                            <x-filament::button type="submit" name="format" value="zip" color="gray" icon="heroicon-o-archive-box-arrow-down">Unduh Surat Individual ZIP</x-filament::button>
                        @endif
                        <x-filament::button tag="a" color="gray" :href="\App\Filament\Resources\ReviewerAccountResource::getUrl()">Batal</x-filament::button>
                    </div>
                @endif
            </form>
        @elseif($account)
            <form method="post" action="{{ route('admin.letters.reset', $account) }}" class="assessment-admin-form">
                @csrf
                <p>Atur ulang kata sandi <strong>{{ $account->username }}</strong>. Sesi yang masih aktif akan berakhir dan surat baru akan diunduh.</p>
                @include('filament.pages.reviewer-credential-format')
                <x-filament::button type="submit" color="danger" icon="heroicon-o-arrow-path">Atur Ulang dan Unduh</x-filament::button>
            </form>
        @elseif($period)
            <x-filament::button tag="a" icon="heroicon-o-user-group" :href="\App\Filament\Pages\BulkIssueReviewers::getUrl(['period' => $period->id])">Terbitkan Akun Internal Massal</x-filament::button>
            <form method="get" class="assessment-period-picker">
                <div class="grid gap-1 min-w-0">
                    <label class="grid gap-1">
                        <span class="text-sm font-medium">Periode Penilaian</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select aria-describedby="issue-period-help" name="period">
                                @foreach($periods as $option)
                                    <option value="{{ $option->id }}" @selected($option->is($period))>{{ $option->name }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                    <x-field-guidance hint="Pilih periode yang masih dapat menerima akun baru." detail="Akun terikat satu periode terjadwal/terbuka yang belum berakhir. Tombol Pilih Periode hanya mengganti konteks form; belum menerbitkan akun." id="issue-period-help" label="Periode Penilaian" />
                </div>
                <x-filament::button type="submit" color="gray">Pilih Periode</x-filament::button>
            </form>
            <form method="post" action="{{ route('admin.letters.issue') }}" class="assessment-admin-form"
                x-data="{ planned: [], category: '', confirmed: false, selectedCategory: '' }"
                x-on:change="confirmed = false; planned = []"
                x-on:submit="if (!confirmed && $refs.targets?.selectedOptions.length) { $event.preventDefault(); planned = Array.from($refs.targets.selectedOptions, option => option.text); category = $refs.category.selectedOptions[0].text; confirmed = true; }">
                @csrf
                <p class="text-sm text-gray-600 dark:text-gray-400">Format akun baru: <strong>{{ $usernamePrefix }}-XXXXXXXX</strong> (8 karakter acak). Awalan mengikuti pengaturan saat penerbitan.</p>
                <input type="hidden" name="period_id" value="{{ $period->id }}">
                <input type="hidden" name="request_id" value="{{ $requestId }}">
                <div class="grid gap-4 md:grid-cols-2">
                    <div class="grid gap-1 min-w-0">
                        <label class="grid gap-1">
                            <span class="text-sm font-medium">Jenis Penerima</span>
                            <x-filament::input.wrapper>
                                <x-filament::input.select aria-describedby="issue-type-help" name="type" required>
                                    @foreach(array_reverse($types) as $type)
                                        <option value="{{ $type->value }}">{{ $type->label() }}</option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </label>
                        <x-field-guidance hint="Pilih internal, eksternal bernama, atau tanpa nama." detail="Internal memakai pegawai aktif, satu akun per pegawai per periode. Eksternal bernama memerlukan nama penerima. Eksternal tanpa nama dapat diterbitkan massal. Anonimitas hasil diatur pada kategori, bukan jenis penerima." id="issue-type-help" label="Jenis Penerima" />
                    </div>
                    <div class="grid gap-1 min-w-0">
                        <label class="grid gap-1">
                            <span class="text-sm font-medium">Jumlah Akun (maksimal 100 untuk penerima tanpa nama)</span>
                            <x-filament::input.wrapper><x-filament::input aria-describedby="issue-quantity-help" name="quantity" type="number" min="1" max="100" value="1" required /></x-filament::input.wrapper>
                        </label>
                        <x-field-guidance hint="Isi 1 untuk internal atau eksternal bernama." detail="Penerima tanpa nama dapat dibuat 1–100 akun sekaligus. Setiap akun menerima kredensial unik; jika penugasan langsung diisi, penugasan dibuat bagi setiap akun baru sesuai validasi." id="issue-quantity-help" label="Jumlah Akun (maksimal 100 untuk penerima tanpa nama)" />
                    </div>
                    <div class="grid gap-1 min-w-0">
                        <label class="grid gap-1">
                            <span class="text-sm font-medium">Pegawai Penerima (untuk internal)</span>
                            <x-filament::input.wrapper>
                                <x-filament::input.select aria-describedby="issue-employee-help" name="employee_id">
                                    <option value="">Pilih pegawai</option>
                                    @foreach($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->full_name }} · {{ $employee->employee_number }}</option>@endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </label>
                        <x-field-guidance hint="Pilih pegawai aktif jika jenis penerima internal." detail="Wajib untuk internal, satu akun per pegawai per periode. Penerima tidak harus menjadi peserta yang dinilai. Akun yang sudah ada tidak diterbitkan ulang; gunakan pengelolaan kredensial." id="issue-employee-help" label="Pegawai Penerima (untuk internal)" />
                    </div>
                    <div class="grid gap-1 min-w-0">
                        <label class="grid gap-1">
                            <span class="text-sm font-medium">Nama Penerima (untuk eksternal bernama)</span>
                            <x-filament::input.wrapper><x-filament::input aria-describedby="issue-name-help" name="recipient_name" maxlength="200" autocomplete="off" /></x-filament::input.wrapper>
                        </label>
                        <x-field-guidance hint="Isi nama jika memilih eksternal bernama." detail="Wajib untuk jenis eksternal bernama, maksimal 200 karakter. Nama penerima disimpan terenkripsi dan digunakan untuk distribusi rahasia; tidak menjadi nama pengguna login." id="issue-name-help" label="Nama Penerima (untuk eksternal bernama)" />
                    </div>
                    <div class="grid gap-1 min-w-0">
                        <label class="grid gap-1">
                            <span class="text-sm font-medium">Batas Akses Khusus (Opsional)</span>
                            <x-filament::input.wrapper><x-filament::input aria-describedby="issue-expiry-help" name="expires_at" type="datetime-local" /></x-filament::input.wrapper>
                        </label>
                        <x-field-guidance hint="Kosongkan agar mengikuti tenggat periode." detail="Jika diisi, waktu harus setelah sekarang dan waktu mulai, paling lambat tenggat periode. Akun tidak dapat mengisi setelah batas efektifnya. Perpanjangan periode tidak otomatis memperpanjang batas khusus ini." id="issue-expiry-help" label="Batas Akses Khusus (Opsional)" />
                    </div>
                </div>
                @if($canMap)
                    <fieldset class="grid gap-3 rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                        <legend class="px-1 text-sm font-medium">Penugasan Langsung (Opsional)</legend>
                        <div class="grid gap-1 min-w-0">
                            <label class="grid gap-1">
                                <span class="text-sm font-medium">Kategori Penilai</span>
                                <x-filament::input.wrapper>
                                    <x-filament::input.select aria-describedby="issue-category-help" name="category_id" x-ref="category" x-model="selectedCategory" x-on:change="if ($refs.targets) Array.from($refs.targets.options).forEach(option => option.selected = false)">
                                        <option value="">Pilih kategori</option>
                                        @foreach($period->frozenCategories() as $id => $category)<option value="{{ $id }}">{{ $category['name'] }}</option>@endforeach
                                    </x-filament::input.select>
                                </x-filament::input.wrapper>
                            </label>
                            <x-field-guidance hint="Pilih kategori jika sekaligus membuat penugasan." detail="Kategori harus tersedia untuk peserta terpilih dan mempunyai versi instrumen yang dibekukan. Penilaian diri memerlukan akun internal pemilik peserta. Kosongkan penugasan langsung untuk melakukan mapping kemudian." id="issue-category-help" label="Kategori Penilai" />
                        </div>
                        <div class="grid gap-1 min-w-0">
                            <label class="grid gap-1">
                                <span class="text-sm font-medium">Pegawai yang Dinilai</span>
                                <span class="text-sm text-gray-500">Pilih kategori terlebih dahulu. Hanya peserta yang memiliki kategori tersebut dapat dipilih.</span>
                                <x-filament::input.wrapper>
                                <x-filament::input.select aria-describedby="issue-target-help" name="participant_ids[]" x-ref="targets" multiple size="5">
                                    @foreach($period->participants()->get() as $participant)
                                        <option value="{{ $participant->id }}"
                                            data-categories="{{ implode(',', array_keys($participant->scoringConfiguration($period)['categories'])) }}"
                                            x-bind:disabled="!selectedCategory || !$el.dataset.categories.split(',').includes(selectedCategory)">{{ $participant->identity_snapshot['name'] }} · {{ $participant->identity_snapshot['unit'] }}</option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                            </label>
                            <x-field-guidance hint="Pilih peserta yang akan dinilai oleh akun baru." detail="Pilih kategori dahulu. Hanya peserta dengan kategori tersebut yang dapat dipilih. Akun baru menerima penugasan setelah konfirmasi; pilihan kosong menerbitkan akun tanpa mapping." id="issue-target-help" label="Pegawai yang Dinilai" />
                        </div>
                    </fieldset>
                @endif
                <div class="grid gap-1 min-w-0">
                    <label class="grid gap-1">
                        <span class="text-sm font-medium">Templat Dokumen</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select aria-describedby="issue-template-help" name="template_id">
                                <option value="">Bawaan</option>
                                @foreach($templates as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                    <x-field-guidance hint="Pilih isi tambahan surat PDF, atau gunakan bawaan." detail="Templat memengaruhi isi surat PDF, bukan password, hak akses, instrumen atau penugasan. Excel berisi daftar kredensial dan tidak menggunakan isi templat surat." id="issue-template-help" label="Templat Dokumen" />
                </div>
                @include('filament.pages.reviewer-credential-format')
                <p class="text-sm text-gray-600 dark:text-gray-400">Kata sandi tersimpan sebagai hash untuk login dan salinan terenkripsi untuk cetak ulang selama akun berlaku. Excel berisi daftar kredensial, bukan surat bertemplat. Simpan dan bagikan secara rahasia.</p>
                <div x-show="confirmed" x-cloak class="rounded-lg border border-gray-200 p-4 dark:border-gray-700" aria-live="polite">
                    <p class="font-semibold">Pratinjau Penugasan untuk Setiap Akun Baru</p>
                    <p class="mt-1 text-sm" x-text="category"></p>
                    <ul class="mt-2 list-inside list-disc text-sm">
                        <template x-for="employee in planned"><li x-text="employee"></li></template>
                    </ul>
                </div>
                <div><x-filament::button type="submit" icon="heroicon-o-document-arrow-down" x-text="confirmed ? 'Konfirmasi dan Unduh Surat Rahasia' : 'Terbitkan dan Unduh Surat Rahasia'">Terbitkan dan Unduh Surat Rahasia</x-filament::button></div>
            </form>
        @elseif($periods->isNotEmpty())
            <x-filament::callout color="warning" heading="Periode pilihan tidak tersedia" description="Pilih periode yang masih terbuka atau terjadwal sebelum menerbitkan akun."/>
            <x-filament::button tag="a" :href="\App\Filament\Pages\IssueReviewerAccounts::getUrl()">Pilih Periode yang Berlaku</x-filament::button>
        @else
            <p>Jadwalkan periode sebelum menerbitkan akun penilai.</p>
        @endif
    </x-filament::section>
</x-filament-panels::page>
