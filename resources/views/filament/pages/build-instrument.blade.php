<x-filament-panels::page>
    <div class="assessment-builder-page">
        <x-filament::section :heading="$draft->instrumentTemplate->name" :description="$draft->instrumentVersion ? 'Menyunting versi '.$draft->instrumentVersion->version.' — versi resmi tetap utuh sampai diselesaikan.' : 'Menyusun versi baru. Draf belum dapat dipilih untuk periode penilaian.'">
            <div class="assessment-builder-section-body">
                <div class="assessment-builder-summary">
                    <x-filament::badge color="warning">Draf penyusunan</x-filament::badge>
                    @foreach (['dimensions' => 'Dimensi', 'indicators' => 'Indikator', 'questions' => 'Pertanyaan'] as $key => $label)
                        <span class="text-sm"><strong>{{ $counts[$key] }}</strong> {{ $label }}</span>
                    @endforeach
                    <x-filament::badge :color="$readinessErrors === [] ? 'success' : 'gray'">{{ $readinessErrors === [] ? 'Siap diselesaikan' : 'Belum lengkap' }}</x-filament::badge>
                    <span wire:loading.remove class="text-sm text-gray-500" role="status">{{ $stale ? 'Draf berubah di sesi lain' : ($this->saveFailed ? 'Gagal menyimpan perubahan terakhir' : 'Draf tersimpan · Revisi '.$this->revision) }}</span>
                    <span wire:loading class="text-sm text-gray-500" role="status">Memproses / menyimpan...</span>
                </div>
                <div class="assessment-builder-notices">
                    @if ($stale)
                        <div class="assessment-builder-actions">
                            <x-filament::callout color="warning" heading="Draf berubah di sesi lain" description="Muat ulang agar tidak menimpa perubahan sesi lain." />
                            <x-filament::button color="gray" wire:click="reloadDraft">Muat Ulang Draf</x-filament::button>
                        </div>
                    @endif
                    @foreach (array_slice($readinessErrors, 0, 5) as $error)
                        <x-filament::callout color="warning" :heading="$error" />
                    @endforeach
                    @error('revision')<x-filament::callout color="warning" :heading="$message" />@enderror
                    @error('definition')<x-filament::callout color="danger" :heading="$message" />@enderror
                </div>
            </div>
        </x-filament::section>

        @if ($this->showPreview)
            <x-filament::section heading="Pratinjau dari sisi penilai" description="Pratinjau menggunakan komponen pertanyaan yang sama dengan portal penilai.">
                <div class="assessment-builder-section-body">
                    <div class="assessment-builder-actions">
                        <x-filament::button color="gray" size="sm" wire:click="togglePreview">Tutup Pratinjau</x-filament::button>
                    </div>
                    @include('filament.instrument-preview', ['definition' => \App\Services\Assessment\InstrumentBuilderState::definition($this->builderState), 'title' => $draft->instrumentTemplate->name.' · Draf'])
                </div>
            </x-filament::section>
        @endif

        @if (! $draft->instrument_version_id && $this->builderState['dimensions'] === [])
            <x-filament::section heading="Mulai dari Excel (opsional)" description="Gunakan templat untuk membuat beberapa bagian sekaligus. Ganti baris contoh sebelum mengimpor. Impor tidak menimpa instrumen yang sudah ada.">
                <div class="assessment-builder-section-body">
                    <x-filament::section heading="Petunjuk mengisi Excel" collapsible collapsed compact class="assessment-builder-help">
                            <p>Satu baris untuk satu pertanyaan. Gunakan nama dimensi dan indikator yang sama untuk mengelompokkan pertanyaan. Kosongkan seluruh bobot dalam kelompok untuk mode otomatis, atau isi semuanya dengan total 100%. Teks/tidak aktif berbobot nol. Opsi: Label=skor|Label=skor; Likert kosong memakai skala 1–5. Gunakan Ya/Tidak pada kolom pilihan biner. Jenis jawaban: likert, numeric, single_choice, multiple_choice, short_text, long_text, yes_no.</p>
                    </x-filament::section>
                    <div class="assessment-builder-actions">
                        <x-filament::button color="gray" tag="a" :href="route('admin.import-template', 'instruments')">Unduh Templat Excel</x-filament::button>
                        <x-filament::button color="gray" wire:click="mountAction('importInstrument')" wire:loading.attr="disabled">Impor Excel</x-filament::button>
                    </div>
                    @if ($this->importState !== null)
                        @php($importCounts = \App\Services\Assessment\InstrumentBuilderState::counts($this->importState))
                        <div class="assessment-builder-stack">
                            <p class="font-medium">Pratinjau: {{ $importCounts['dimensions'] }} dimensi, {{ $importCounts['indicators'] }} indikator, {{ $importCounts['questions'] }} pertanyaan</p>
                            @foreach ($this->importState['dimensions'] as $importDimension)
                                <x-filament::section :heading="$importDimension['label'].' ('.$importDimension['weight'].'%)'" collapsible collapsed compact>
                                    @foreach ($importDimension['indicators'] as $importIndicator)
                                        <p class="mt-2 text-sm font-medium">{{ $importIndicator['label'] }} ({{ $importIndicator['weight'] }}%)</p>
                                        <ul class="ml-4 list-disc text-sm">
                                            @foreach ($importIndicator['questions'] as $importQuestion)
                                                <li>{{ $importQuestion['label'] }} · {{ \App\Enums\QuestionType::from($importQuestion['type'])->label() }} · {{ $importQuestion['weight'] }}%</li>
                                            @endforeach
                                        </ul>
                                    @endforeach
                                </x-filament::section>
                            @endforeach
                            <div class="assessment-builder-actions">
                                <x-filament::button wire:click="mountAction('confirmImport')" wire:loading.attr="disabled">Konfirmasi Impor</x-filament::button>
                                <x-filament::button color="gray" wire:click="clearImport">Batal</x-filament::button>
                            </div>
                        </div>
                    @endif
                </div>
            </x-filament::section>
        @endif

        <div class="assessment-builder-layout" x-data="{
            jumpToBuilderTarget(id) {
                const target = document.getElementById(id)
                if (target) {
                    target.focus({ preventScroll: true })
                    target.scrollIntoView({ block: 'start' })
                }
            }
        }">
            <x-filament::section heading="Struktur Instrumen" description="Pilih dimensi, lalu indikator.">
                <div class="assessment-builder-stack">
                    <x-filament::button wire:click="mountAction('editNode', { level: 'dimension', index: -1 })" wire:loading.attr="disabled" icon="heroicon-o-plus">Tambah Dimensi</x-filament::button>
                    @forelse ($this->builderState['dimensions'] as $d => $item)
                        <div wire:key="dimension-{{ $item['code'] }}" data-testid="builder-dimension-{{ $d }}" class="assessment-builder-dimension">
                            <div class="assessment-builder-nav-row">
                                <x-filament::icon-button :icon="in_array($d, $this->expanded, true) ? 'heroicon-o-chevron-down' : 'heroicon-o-chevron-right'" :label="'Buka atau tutup '.$item['label']" wire:click="toggleDimension({{ $d }})" wire:loading.attr="disabled" />
                                <button type="button" wire:click="selectDimension({{ $d }})" wire:loading.attr="disabled" id="builder-select-dimension-{{ $d }}" data-testid="builder-select-dimension-{{ $d }}" aria-expanded="{{ in_array($d, $this->expanded, true) ? 'true' : 'false' }}" @class(['assessment-builder-nav', 'assessment-builder-selected' => $this->selectedDimension === $d && $this->selectedIndicator === null]) @if($this->selectedDimension === $d && $this->selectedIndicator === null) aria-current="true" @endif>{{ $d + 1 }}. {{ $item['label'] }}</button>
                                <x-filament::badge color="gray">{{ count($item['indicators']) }} ind.</x-filament::badge>
                                <span class="text-xs text-gray-500">{{ $item['weight'] }}%</span>
                            </div>
                            @if ($this->selectedDimension === $d && ($this->selectedIndicator === null || ! in_array($d, $this->expanded, true)))
                                <x-filament::button wire:key="dimension-editor-jump-{{ $d }}" class="assessment-builder-mobile-navigation" color="gray" size="sm" icon="heroicon-o-arrow-down" aria-controls="builder-editor" wire:loading.attr="disabled" x-on:click="jumpToBuilderTarget('builder-editor')">{{ $this->selectedIndicator === null ? 'Ke editor dimensi' : 'Ke editor indikator' }}</x-filament::button>
                            @endif
                            @if (in_array($d, $this->expanded, true))
                                <div class="assessment-builder-children">
                                    @foreach ($item['indicators'] as $i => $child)
                                        <div wire:key="indicator-{{ $item['code'] }}-{{ $child['code'] }}" class="assessment-builder-nav-row">
                                            <button type="button" wire:click="selectIndicator({{ $d }}, {{ $i }})" wire:loading.attr="disabled" id="builder-select-indicator-{{ $d }}-{{ $i }}" data-testid="builder-select-indicator-{{ $d }}-{{ $i }}" @class(['assessment-builder-nav', 'assessment-builder-selected' => $this->selectedDimension === $d && $this->selectedIndicator === $i]) @if($this->selectedDimension === $d && $this->selectedIndicator === $i) aria-current="true" @endif>{{ $child['label'] }}</button>
                                            <x-filament::badge color="gray">{{ count($child['questions']) }} soal</x-filament::badge>
                                        </div>
                                        @if ($this->selectedDimension === $d && $this->selectedIndicator === $i)
                                            <x-filament::button wire:key="indicator-editor-jump-{{ $d }}-{{ $i }}" class="assessment-builder-mobile-navigation" color="gray" size="sm" icon="heroicon-o-arrow-down" aria-controls="builder-editor" wire:loading.attr="disabled" x-on:click="jumpToBuilderTarget('builder-editor')">Ke editor indikator</x-filament::button>
                                        @endif
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @empty
                        <x-filament::empty-state heading="Belum ada dimensi" description="Mulai dengan aspek seperti Integritas atau Pelayanan." icon="heroicon-o-rectangle-stack" compact :contained="false" />
                    @endforelse
                    @include('filament.pages.instrument-builder-weights', ['level' => 'dimension', 'd' => 0, 'i' => 0, 'mode' => $this->builderState['mode'], 'items' => $this->builderState['dimensions']])
                </div>
            </x-filament::section>

            <div id="builder-editor" class="assessment-builder-workspace" data-testid="builder-workspace" role="region" aria-label="Editor instrumen" tabindex="-1">
                @if ($dimension !== null)
                    @php($structureTarget = $indicator !== null && in_array($this->selectedDimension, $this->expanded, true) ? "builder-select-indicator-{$this->selectedDimension}-{$this->selectedIndicator}" : "builder-select-dimension-{$this->selectedDimension}")
                    <x-filament::button class="assessment-builder-mobile-navigation" color="gray" size="sm" icon="heroicon-o-arrow-up" wire:loading.attr="disabled" x-on:click="jumpToBuilderTarget('{{ $structureTarget }}')">Kembali ke struktur</x-filament::button>
                @endif
                @if ($dimension === null)
                    <x-filament::section heading="Susun dimensi penilaian" description="Dimensi adalah aspek utama yang dinilai. Tambahkan dimensi, lalu indikator, kemudian pertanyaan.">
                        <x-filament::empty-state heading="Pilih atau tambahkan dimensi" description="Gunakan panel Struktur Instrumen untuk melanjutkan." icon="heroicon-o-rectangle-stack" compact :contained="false" />
                    </x-filament::section>
                @elseif ($indicator === null)
                    <x-filament::section :heading="$dimension['label']" description="Dimensi / Daftar indikator">
                        <div class="assessment-builder-stack">
                            @include('filament.pages.instrument-builder-controls', ['level' => 'dimension', 'd' => 0, 'i' => 0, 'index' => $this->selectedDimension, 'size' => count($this->builderState['dimensions'])])
                            <x-filament::button wire:click="mountAction('editNode', { level: 'indicator', dimension: {{ $this->selectedDimension }}, index: -1 })" wire:loading.attr="disabled" icon="heroicon-o-plus">Tambah Indikator pada {{ $dimension['label'] }}</x-filament::button>
                            @forelse ($dimension['indicators'] as $i => $item)
                                <div wire:key="detail-indicator-{{ $dimension['code'] }}-{{ $item['code'] }}" class="assessment-builder-item">
                                    <div class="assessment-builder-meta">
                                        <x-filament::link tag="button" type="button" wire:click="selectIndicator({{ $this->selectedDimension }}, {{ $i }})" wire:loading.attr="disabled">{{ $item['label'] }}</x-filament::link>
                                        <x-filament::badge color="gray">{{ count($item['questions']) }} pertanyaan</x-filament::badge>
                                        <span class="text-sm">{{ $item['weight'] }}%</span>
                                    </div>
                                    @include('filament.pages.instrument-builder-controls', ['level' => 'indicator', 'd' => $this->selectedDimension, 'i' => 0, 'index' => $i, 'size' => count($dimension['indicators'])])
                                </div>
                            @empty
                                <x-filament::empty-state heading="Belum ada indikator" description="Indikator adalah komponen kompetensi dalam dimensi ini." icon="heroicon-o-list-bullet" compact :contained="false" />
                            @endforelse
                            @include('filament.pages.instrument-builder-weights', ['level' => 'indicator', 'd' => $this->selectedDimension, 'i' => 0, 'mode' => $dimension['mode'], 'items' => $dimension['indicators']])
                        </div>
                    </x-filament::section>
                @else
                    <x-filament::section :heading="$indicator['label']" :description="$dimension['label'].' / '.$indicator['label'].' / Daftar pertanyaan'">
                        <div class="assessment-builder-stack">
                            <x-filament::button color="gray" size="sm" wire:click="selectDimension({{ $this->selectedDimension }})" icon="heroicon-o-arrow-left">Kembali ke {{ $dimension['label'] }}</x-filament::button>
                            @include('filament.pages.instrument-builder-controls', ['level' => 'indicator', 'd' => $this->selectedDimension, 'i' => 0, 'index' => $this->selectedIndicator, 'size' => count($dimension['indicators'])])
                            <x-filament::button wire:click="mountAction('editNode', { level: 'question', dimension: {{ $this->selectedDimension }}, indicator: {{ $this->selectedIndicator }}, index: -1 })" wire:loading.attr="disabled" icon="heroicon-o-plus">Tambah Pertanyaan pada {{ $indicator['label'] }}</x-filament::button>
                            @forelse ($indicator['questions'] as $q => $item)
                                <div wire:key="question-{{ $item['code'] }}" data-testid="builder-question-{{ $item['code'] }}" class="assessment-builder-item">
                                    <p class="font-medium">{{ $q + 1 }}. {{ $item['label'] }}</p>
                                    <div class="assessment-builder-meta text-sm">
                                        <x-filament::badge color="gray">{{ \App\Enums\QuestionType::from($item['type'])->label() }}</x-filament::badge>
                                        <span>{{ $item['weight'] }}%</span>
                                        <span>{{ $item['required'] ? 'Wajib' : 'Opsional' }}</span>
                                        @unless ($item['active'])<x-filament::badge color="warning">Tidak aktif</x-filament::badge>@endunless
                                    </div>
                                    @include('filament.pages.instrument-builder-controls', ['level' => 'question', 'd' => $this->selectedDimension, 'i' => $this->selectedIndicator, 'index' => $q, 'size' => count($indicator['questions'])])
                                </div>
                            @empty
                                <x-filament::empty-state heading="Belum ada pertanyaan" description="Tambahkan pernyataan atau pertanyaan yang dapat dinilai." icon="heroicon-o-question-mark-circle" compact :contained="false" />
                            @endforelse
                            @include('filament.pages.instrument-builder-weights', ['level' => 'question', 'd' => $this->selectedDimension, 'i' => $this->selectedIndicator, 'mode' => $indicator['mode'], 'items' => $indicator['questions']])
                        </div>
                    </x-filament::section>
                @endif
            </div>
        </div>
    </div>
</x-filament-panels::page>
