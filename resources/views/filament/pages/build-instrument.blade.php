<x-filament-panels::page>
    <div class="assessment-builder-page space-y-5">
        <x-filament::section :heading="$draft->instrumentTemplate->name" :description="$draft->instrumentVersion ? 'Menyunting versi '.$draft->instrumentVersion->version.' — versi resmi tetap utuh sampai diselesaikan.' : 'Menyusun versi baru. Draf belum dapat dipilih untuk periode penilaian.'">
            <div class="assessment-builder-summary flex flex-wrap items-center gap-4">
                <x-filament::badge color="warning">Draf penyusunan</x-filament::badge>
                @foreach (['dimensions' => 'Dimensi', 'indicators' => 'Indikator', 'questions' => 'Pertanyaan'] as $key => $label)
                    <span class="text-sm"><strong>{{ $counts[$key] }}</strong> {{ $label }}</span>
                @endforeach
                <x-filament::badge :color="$readinessErrors === [] ? 'success' : 'gray'">{{ $readinessErrors === [] ? 'Siap diselesaikan' : 'Belum lengkap' }}</x-filament::badge>
                <span wire:loading.remove class="text-sm text-gray-500" role="status">{{ $stale ? 'Draf berubah di sesi lain' : ($this->saveFailed ? 'Gagal menyimpan perubahan terakhir' : 'Draf tersimpan · Revisi '.$this->revision) }}</span>
                <span wire:loading class="text-sm text-gray-500" role="status">Memproses / menyimpan...</span>
            </div>
            @if ($stale)
                <div class="mt-3 flex flex-wrap items-center gap-3 text-sm">
                    <p role="alert">Muat ulang agar tidak menimpa perubahan sesi lain.</p>
                    <x-filament::button color="gray" wire:click="reloadDraft">Muat Ulang Draf</x-filament::button>
                </div>
            @endif
            @foreach (array_slice($readinessErrors, 0, 5) as $error)
                <p class="mt-2 text-sm text-danger-600 dark:text-danger-400">{{ $error }}</p>
            @endforeach
            @error('revision')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
            @error('definition')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
        </x-filament::section>

        @if ($this->showPreview)
            <x-filament::section heading="Pratinjau dari sisi penilai" description="Pratinjau menggunakan komponen pertanyaan yang sama dengan portal penilai.">
                <div class="mb-4">
                    <x-filament::button color="gray" size="sm" wire:click="togglePreview">Tutup Pratinjau</x-filament::button>
                </div>
                @include('filament.instrument-preview', ['definition' => \App\Services\Assessment\InstrumentBuilderState::definition($this->builderState), 'title' => $draft->instrumentTemplate->name.' · Draf'])
            </x-filament::section>
        @endif

        @if (! $draft->instrument_version_id && $this->builderState['dimensions'] === [])
            <x-filament::section heading="Mulai dari Excel (opsional)" description="Gunakan templat untuk membuat beberapa bagian sekaligus. Ganti baris contoh sebelum mengimpor. Impor tidak menimpa instrumen yang sudah ada.">
                <details class="mb-3 text-sm text-gray-500">
                    <summary class="cursor-pointer font-medium">Petunjuk mengisi Excel</summary>
                    <p class="mt-2">Satu baris untuk satu pertanyaan. Gunakan nama dimensi dan indikator yang sama untuk mengelompokkan pertanyaan. Kosongkan seluruh bobot dalam kelompok untuk mode otomatis, atau isi semuanya dengan total 100%. Teks/tidak aktif berbobot nol. Opsi: Label=skor|Label=skor; Likert kosong memakai skala 1–5. Gunakan Ya/Tidak pada kolom pilihan biner. Jenis jawaban: likert, numeric, single_choice, multiple_choice, short_text, long_text, yes_no.</p>
                </details>
                <div class="flex flex-wrap gap-3">
                    <x-filament::button color="gray" tag="a" :href="route('admin.import-template', 'instruments')">Unduh Templat Excel</x-filament::button>
                    <x-filament::button color="gray" wire:click="mountAction('importInstrument')" wire:loading.attr="disabled">Impor Excel</x-filament::button>
                </div>
                @if ($this->importState !== null)
                    @php($importCounts = \App\Services\Assessment\InstrumentBuilderState::counts($this->importState))
                    <div class="mt-4 space-y-3">
                        <p class="font-medium">Pratinjau: {{ $importCounts['dimensions'] }} dimensi, {{ $importCounts['indicators'] }} indikator, {{ $importCounts['questions'] }} pertanyaan</p>
                        @foreach ($this->importState['dimensions'] as $importDimension)
                            <details class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                                <summary class="cursor-pointer font-medium">{{ $importDimension['label'] }} ({{ $importDimension['weight'] }}%)</summary>
                                @foreach ($importDimension['indicators'] as $importIndicator)
                                    <p class="mt-2 text-sm font-medium">{{ $importIndicator['label'] }} ({{ $importIndicator['weight'] }}%)</p>
                                    <ul class="ml-4 list-disc text-sm">
                                        @foreach ($importIndicator['questions'] as $importQuestion)
                                            <li>{{ $importQuestion['label'] }} · {{ \App\Enums\QuestionType::from($importQuestion['type'])->label() }} · {{ $importQuestion['weight'] }}%</li>
                                        @endforeach
                                    </ul>
                                @endforeach
                            </details>
                        @endforeach
                        <div class="flex flex-wrap gap-2">
                            <x-filament::button wire:click="mountAction('confirmImport')" wire:loading.attr="disabled">Konfirmasi Impor</x-filament::button>
                            <x-filament::button color="gray" wire:click="clearImport">Batal</x-filament::button>
                        </div>
                    </div>
                @endif
            </x-filament::section>
        @endif

        <div class="assessment-builder-layout">
            <x-filament::section heading="Struktur Instrumen" description="Pilih dimensi, lalu indikator.">
                <div class="space-y-3">
                    <x-filament::button wire:click="mountAction('editNode', { level: 'dimension', index: -1 })" wire:loading.attr="disabled" icon="heroicon-o-plus">Tambah Dimensi</x-filament::button>
                    @forelse ($this->builderState['dimensions'] as $d => $item)
                        <div wire:key="dimension-{{ $item['code'] }}" data-testid="builder-dimension-{{ $d }}" class="assessment-builder-dimension space-y-1 rounded-lg border border-gray-200 p-2 dark:border-gray-700">
                            <div class="assessment-builder-nav-row flex items-center gap-2">
                                <x-filament::icon-button :icon="in_array($d, $this->expanded, true) ? 'heroicon-o-chevron-down' : 'heroicon-o-chevron-right'" :label="'Buka atau tutup '.$item['label']" wire:click="toggleDimension({{ $d }})" wire:loading.attr="disabled" />
                                <button type="button" wire:click="selectDimension({{ $d }})" wire:loading.attr="disabled" data-testid="builder-select-dimension-{{ $d }}" aria-expanded="{{ in_array($d, $this->expanded, true) ? 'true' : 'false' }}" @class(['assessment-builder-nav', 'assessment-builder-selected' => $this->selectedDimension === $d && $this->selectedIndicator === null]) @if($this->selectedDimension === $d && $this->selectedIndicator === null) aria-current="true" @endif>{{ $d + 1 }}. {{ $item['label'] }}</button>
                                <x-filament::badge color="gray">{{ count($item['indicators']) }} ind.</x-filament::badge>
                                <span class="text-xs text-gray-500">{{ $item['weight'] }}%</span>
                            </div>
                            @if (in_array($d, $this->expanded, true))
                                <div class="assessment-builder-children ml-5 space-y-1">
                                    @foreach ($item['indicators'] as $i => $child)
                                        <div wire:key="indicator-{{ $item['code'] }}-{{ $child['code'] }}" class="assessment-builder-nav-row flex items-center gap-2">
                                            <button type="button" wire:click="selectIndicator({{ $d }}, {{ $i }})" wire:loading.attr="disabled" data-testid="builder-select-indicator-{{ $d }}-{{ $i }}" @class(['assessment-builder-nav', 'assessment-builder-selected' => $this->selectedDimension === $d && $this->selectedIndicator === $i]) @if($this->selectedDimension === $d && $this->selectedIndicator === $i) aria-current="true" @endif>{{ $child['label'] }}</button>
                                            <x-filament::badge color="gray">{{ count($child['questions']) }} soal</x-filament::badge>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @empty
                        <p class="text-sm text-gray-500">Belum ada dimensi. Mulai dengan aspek seperti Integritas atau Pelayanan.</p>
                    @endforelse
                    @include('filament.pages.instrument-builder-weights', ['level' => 'dimension', 'd' => 0, 'i' => 0, 'mode' => $this->builderState['mode'], 'items' => $this->builderState['dimensions']])
                </div>
            </x-filament::section>

            <div class="assessment-builder-workspace space-y-4 min-w-0" data-testid="builder-workspace">
                @if ($dimension === null)
                    <x-filament::section heading="Susun dimensi penilaian" description="Dimensi adalah aspek utama yang dinilai. Tambahkan dimensi, lalu indikator, kemudian pertanyaan.">
                        <p class="text-sm text-gray-500">Pilih atau tambahkan dimensi di panel Struktur Instrumen untuk melanjutkan.</p>
                    </x-filament::section>
                @elseif ($indicator === null)
                    <x-filament::section :heading="$dimension['label']" description="Dimensi / Daftar indikator">
                        @include('filament.pages.instrument-builder-controls', ['level' => 'dimension', 'd' => 0, 'i' => 0, 'index' => $this->selectedDimension, 'size' => count($this->builderState['dimensions'])])
                        <div class="mt-4 space-y-3">
                            <x-filament::button wire:click="mountAction('editNode', { level: 'indicator', dimension: {{ $this->selectedDimension }}, index: -1 })" wire:loading.attr="disabled" icon="heroicon-o-plus">Tambah Indikator pada {{ $dimension['label'] }}</x-filament::button>
                            @forelse ($dimension['indicators'] as $i => $item)
                                <div wire:key="detail-indicator-{{ $dimension['code'] }}-{{ $item['code'] }}" class="assessment-builder-item space-y-2 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                                    <div class="assessment-builder-meta flex flex-wrap items-center gap-2">
                                        <button type="button" class="font-medium text-left underline" wire:click="selectIndicator({{ $this->selectedDimension }}, {{ $i }})" wire:loading.attr="disabled">{{ $item['label'] }}</button>
                                        <x-filament::badge color="gray">{{ count($item['questions']) }} pertanyaan</x-filament::badge>
                                        <span class="text-sm">{{ $item['weight'] }}%</span>
                                    </div>
                                    @include('filament.pages.instrument-builder-controls', ['level' => 'indicator', 'd' => $this->selectedDimension, 'i' => 0, 'index' => $i, 'size' => count($dimension['indicators'])])
                                </div>
                            @empty
                                <p class="text-sm text-gray-500">Belum ada indikator. Indikator adalah komponen kompetensi dalam dimensi ini.</p>
                            @endforelse
                            @include('filament.pages.instrument-builder-weights', ['level' => 'indicator', 'd' => $this->selectedDimension, 'i' => 0, 'mode' => $dimension['mode'], 'items' => $dimension['indicators']])
                        </div>
                    </x-filament::section>
                @else
                    <x-filament::section :heading="$indicator['label']" :description="$dimension['label'].' / '.$indicator['label'].' / Daftar pertanyaan'">
                        <div class="space-y-3">
                            <x-filament::button color="gray" size="sm" wire:click="selectDimension({{ $this->selectedDimension }})" icon="heroicon-o-arrow-left">Kembali ke {{ $dimension['label'] }}</x-filament::button>
                            @include('filament.pages.instrument-builder-controls', ['level' => 'indicator', 'd' => $this->selectedDimension, 'i' => 0, 'index' => $this->selectedIndicator, 'size' => count($dimension['indicators'])])
                            <x-filament::button wire:click="mountAction('editNode', { level: 'question', dimension: {{ $this->selectedDimension }}, indicator: {{ $this->selectedIndicator }}, index: -1 })" wire:loading.attr="disabled" icon="heroicon-o-plus">Tambah Pertanyaan pada {{ $indicator['label'] }}</x-filament::button>
                            @forelse ($indicator['questions'] as $q => $item)
                                <div wire:key="question-{{ $item['code'] }}" data-testid="builder-question-{{ $item['code'] }}" class="assessment-builder-item space-y-2 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                                    <p class="font-medium">{{ $q + 1 }}. {{ $item['label'] }}</p>
                                    <div class="flex flex-wrap items-center gap-2 text-sm">
                                        <x-filament::badge color="gray">{{ \App\Enums\QuestionType::from($item['type'])->label() }}</x-filament::badge>
                                        <span>{{ $item['weight'] }}%</span>
                                        <span>{{ $item['required'] ? 'Wajib' : 'Opsional' }}</span>
                                        @unless ($item['active'])<x-filament::badge color="warning">Tidak aktif</x-filament::badge>@endunless
                                    </div>
                                    @include('filament.pages.instrument-builder-controls', ['level' => 'question', 'd' => $this->selectedDimension, 'i' => $this->selectedIndicator, 'index' => $q, 'size' => count($indicator['questions'])])
                                </div>
                            @empty
                                <p class="text-sm text-gray-500">Belum ada pertanyaan. Tambahkan pernyataan atau pertanyaan yang dapat dinilai.</p>
                            @endforelse
                            @include('filament.pages.instrument-builder-weights', ['level' => 'question', 'd' => $this->selectedDimension, 'i' => $this->selectedIndicator, 'mode' => $indicator['mode'], 'items' => $indicator['questions']])
                        </div>
                    </x-filament::section>
                @endif
            </div>
        </div>
    </div>
</x-filament-panels::page>
