<?php

namespace App\Filament\Resources\Pages;

use App\Enums\QuestionType;
use App\Filament\Resources\InstrumentVersionResource;
use App\Models\InstrumentBuilderDraft;
use App\Models\User;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentBuilderState;
use App\Services\Assessment\InstrumentSpreadsheet;
use App\Services\Assessment\Workbook;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class BuildInstrument extends Page
{
    protected static string $resource = InstrumentVersionResource::class;

    protected static ?string $title = 'Penyusun Instrumen';

    protected string $view = 'filament.pages.build-instrument';

    #[Locked]
    public int $draftId;

    #[Locked]
    public int $revision;

    #[Locked]
    public array $builderState = [];

    #[Locked]
    public ?int $selectedDimension = null;

    #[Locked]
    public ?int $selectedIndicator = null;

    #[Locked]
    public array $expanded = [];

    #[Locked]
    public ?array $importState = null;

    #[Locked]
    public ?int $importRevision = null;

    #[Locked]
    public bool $showPreview = false;

    #[Locked]
    public bool $saveFailed = false;

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    public function mount(int $draft): void
    {
        $this->draftId = $draft;
        $this->loadDraft($this->draft());
        if ($this->builderState['dimensions'] !== []) {
            $this->selectDimension(0);
        }
    }

    public function hydrate(): void
    {
        $this->draft();
    }

    protected function getViewData(): array
    {
        $draft = $this->draft();
        $dimension = $this->builderState['dimensions'][$this->selectedDimension] ?? null;
        $indicator = $dimension['indicators'][$this->selectedIndicator] ?? null;

        return [
            'draft' => $draft,
            'counts' => InstrumentBuilderState::counts($this->builderState),
            'readinessErrors' => InstrumentBuilderState::errors($this->builderState),
            'dimension' => $dimension,
            'indicator' => $indicator,
            'stale' => $draft->revision !== $this->revision,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')->label('Pratinjau')->icon('heroicon-o-eye')->color('gray')
                ->action(fn () => $this->togglePreview()),
            Action::make('saveDraft')->label('Simpan Draf')->color('gray')->icon('heroicon-o-arrow-down-tray')
                ->action(fn () => $this->persist($this->builderState)),
            Action::make('finish')->label('Selesaikan')->icon('heroicon-o-check-circle')->requiresConfirmation()
                ->disabled(fn (): bool => InstrumentBuilderState::errors($this->builderState) !== [])
                ->modalDescription('Simpan struktur yang valid sebagai versi instrumen resmi. Periode akan membekukan versi ini ketika dijadwalkan.')
                ->action(function (): void {
                    app(InstrumentBuilder::class)->finish($this->actor(), $this->draftId, $this->revision);
                    Notification::make()->success()->title('Versi instrumen tersimpan')->send();
                    $this->redirect(InstrumentVersionResource::getUrl());
                }),
            Action::make('discard')->label('Batalkan Draf')->color('danger')->requiresConfirmation()
                ->modalDescription('Buang perubahan draf ini. Versi instrumen resmi sebelumnya tidak berubah.')
                ->action(function (): void {
                    app(InstrumentBuilder::class)->discard($this->actor(), $this->draftId, $this->revision);
                    $this->redirect(InstrumentVersionResource::getUrl());
                }),
        ];
    }

    public function selectDimension(int $dimension): void
    {
        $this->draft();
        abort_unless(isset($this->builderState['dimensions'][$dimension]), 404);
        $this->selectedDimension = $dimension;
        $this->selectedIndicator = null;
        if (! in_array($dimension, $this->expanded, true)) {
            $this->expanded[] = $dimension;
        }
    }

    public function selectIndicator(int $dimension, int $indicator): void
    {
        $this->selectDimension($dimension);
        abort_unless(isset($this->builderState['dimensions'][$dimension]['indicators'][$indicator]), 404);
        $this->selectedIndicator = $indicator;
    }

    public function toggleDimension(int $dimension): void
    {
        $this->draft();
        abort_unless(isset($this->builderState['dimensions'][$dimension]), 404);
        $this->expanded = in_array($dimension, $this->expanded, true)
            ? array_values(array_diff($this->expanded, [$dimension]))
            : [...$this->expanded, $dimension];
    }

    public function togglePreview(): void
    {
        $this->draft();
        $this->showPreview = ! $this->showPreview;
    }

    public function reloadDraft(): void
    {
        $this->loadDraft($this->draft());
        $this->resetSelection();
    }

    public function editNodeAction(): Action
    {
        return Action::make('editNode')->modalHeading(fn (array $arguments): string => $this->nodeHeading($arguments))
            ->modalDescription('Perubahan disimpan ke draf setelah Anda menekan Simpan.')
            ->closeModalByClickingAway(false)->closeModalByEscaping(false)
            ->modalSubmitActionLabel('Simpan')
            ->fillForm(fn (array $arguments): array => $this->nodeData($arguments))
            ->schema(fn (array $arguments): array => $this->nodeFields($arguments))
            ->action(function (array $data, array $arguments): void {
                [$level, $dimension, $indicator, $index] = $this->coordinates($arguments);
                if ($level === 'question' && $index !== -1) {
                    $previous = InstrumentBuilderState::group($this->builderState, $level, $dimension, $indicator)[$index];
                    if (($data['type'] ?? $previous['type']) !== $previous['type'] && ! ($data['confirm_type_change'] ?? false)) {
                        throw ValidationException::withMessages(['confirm_type_change' => 'Konfirmasikan perubahan jenis jawaban sebelum menyimpan.']);
                    }
                }
                $this->persist(InstrumentBuilderState::put($this->builderState, $level, $dimension, $indicator, $index, $data));
                if ($level === 'dimension') {
                    $this->selectDimension($index === -1 ? count($this->builderState['dimensions']) - 1 : $index);
                } elseif ($level === 'indicator') {
                    $this->selectIndicator($dimension, $index === -1 ? count($this->builderState['dimensions'][$dimension]['indicators']) - 1 : $index);
                }
            });
    }

    public function deleteNodeAction(): Action
    {
        return Action::make('deleteNode')->label('Hapus')->color('danger')->requiresConfirmation()
            ->modalHeading('Hapus bagian instrumen?')->modalDescription('Bagian ini beserta seluruh turunannya akan dihapus dari draf. Versi resmi tidak berubah.')
            ->action(function (array $arguments): void {
                [$level, $dimension, $indicator, $index] = $this->coordinates($arguments);
                $this->persist(InstrumentBuilderState::remove($this->builderState, $level, $dimension, $indicator, $index));
                if ($level === 'dimension') {
                    $this->resetSelection();
                } elseif ($level === 'indicator') {
                    $this->selectDimension($dimension);
                } else {
                    $this->selectIndicator($dimension, $indicator);
                }
            });
    }

    public function duplicateNode(string $level, int $dimension, int $indicator, int $index): void
    {
        $this->persist(InstrumentBuilderState::duplicate($this->builderState, $level, $dimension, $indicator, $index));
        if ($level === 'dimension') {
            $this->resetSelection();
            $this->selectDimension($index + 1);
        } elseif ($level === 'indicator') {
            $this->selectIndicator($dimension, $index + 1);
        } else {
            $this->selectIndicator($dimension, $indicator);
        }
    }

    public function moveNode(string $level, int $dimension, int $indicator, int $index, int $direction): void
    {
        $this->persist(InstrumentBuilderState::move($this->builderState, $level, $dimension, $indicator, $index, $direction));
        if ($level === 'dimension') {
            $this->resetSelection();
            $this->selectDimension($index + $direction);
        } elseif ($level === 'indicator') {
            $this->selectIndicator($dimension, $index + $direction);
        }
    }

    public function weightModeAction(): Action
    {
        return Action::make('weightMode')->modalHeading('Pengaturan bobot kelompok')
            ->modalDescription('Otomatis membagi ulang bobot seluruh item yang dinilai. Manual mempertahankan angka yang Anda tentukan.')
            ->fillForm(function (array $arguments): array {
                [$level, $dimension, $indicator] = $this->coordinates($arguments);

                return ['mode' => $this->groupMode($level, $dimension, $indicator)];
            })
            ->schema([
                Select::make('mode')->label('Mode Pembobotan')->options(InstrumentBuilderState::MODES)->required()->native(false),
            ])->modalSubmitActionLabel('Terapkan Mode')
            ->action(function (array $data, array $arguments): void {
                [$level, $dimension, $indicator] = $this->coordinates($arguments);
                $this->persist(InstrumentBuilderState::setMode($this->builderState, $level, $dimension, $indicator, $data['mode']));
            });
    }

    public function importInstrumentAction(): Action
    {
        return Action::make('importInstrument')->modalHeading('Impor instrumen Excel')
            ->modalDescription('Impor hanya tersedia untuk draf versi baru yang kosong. Unduh templat terlebih dahulu.')
            ->schema([
                FileUpload::make('file')->label('Berkas XLSX')->storeFiles(false)->required()->maxSize(5120)
                    ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']),
            ])->modalSubmitActionLabel('Validasi dan Pratinjau')
            ->action(function (array $data): void {
                $draft = $this->draft();
                abort_unless($draft->instrument_version_id === null && $draft->revision === $this->revision && $draft->state['dimensions'] === [], 422);
                abort_unless($data['file'] instanceof TemporaryUploadedFile, 422);
                $this->importState = app(InstrumentSpreadsheet::class)->parse(app(Workbook::class)->read($data['file']->getRealPath(), InstrumentSpreadsheet::HEADERS));
                $this->importRevision = $this->revision;
            });
    }

    public function confirmImportAction(): Action
    {
        return Action::make('confirmImport')->modalHeading('Terapkan seluruh instrumen?')->requiresConfirmation()
            ->action(function (): void {
                $draft = $this->draft();
                abort_unless($this->importState !== null && $this->importRevision === $this->revision && $draft->instrument_version_id === null && $draft->state['dimensions'] === [], 422);
                $this->persist($this->importState);
                $this->resetSelection();
            });
    }

    public function clearImport(): void
    {
        $this->draft();
        $this->importState = null;
        $this->importRevision = null;
    }

    private function coordinates(array $arguments): array
    {
        $level = $arguments['level'] ?? '';
        abort_unless(in_array($level, ['dimension', 'indicator', 'question'], true), 422);

        return [$level, (int) ($arguments['dimension'] ?? 0), (int) ($arguments['indicator'] ?? 0), (int) ($arguments['index'] ?? -1)];
    }

    private function nodeHeading(array $arguments): string
    {
        [$level, $dimension, $indicator, $index] = $this->coordinates($arguments);
        $name = match ($level) {
            'dimension' => 'Dimensi',
            'indicator' => 'Indikator',
            'question' => 'Pertanyaan',
        };
        $context = match ($level) {
            'dimension' => '',
            'indicator' => ' pada '.($this->builderState['dimensions'][$dimension]['label'] ?? ''),
            'question' => ' pada '.($this->builderState['dimensions'][$dimension]['indicators'][$indicator]['label'] ?? ''),
        };

        return ($index === -1 ? 'Tambah ' : 'Edit ').$name.$context;
    }

    private function nodeData(array $arguments): array
    {
        $this->draft();
        [$level, $dimension, $indicator, $index] = $this->coordinates($arguments);
        $siblings = InstrumentBuilderState::group($this->builderState, $level, $dimension, $indicator);
        if ($index !== -1) {
            abort_unless(isset($siblings[$index]), 404);

            return $siblings[$index];
        }

        return array_replace($level === 'question' ? InstrumentBuilderState::questionDefaults() : [], [
            'weight' => $siblings === [] ? 100 : 0,
        ]);
    }

    private function groupMode(string $level, int $dimension, int $indicator): string
    {
        InstrumentBuilderState::group($this->builderState, $level, $dimension, $indicator);

        return match ($level) {
            'dimension' => $this->builderState['mode'],
            'indicator' => $this->builderState['dimensions'][$dimension]['mode'],
            'question' => $this->builderState['dimensions'][$dimension]['indicators'][$indicator]['mode'],
        };
    }

    private function nodeFields(array $arguments): array
    {
        [$level, $dimension, $indicator, $index] = $this->coordinates($arguments);
        $automatic = $this->groupMode($level, $dimension, $indicator) === 'auto';
        $isText = fn (Get $get): bool => QuestionType::tryFrom((string) $get('type'))?->isText() ?? false;
        $isNumeric = fn (Get $get): bool => $get('type') === QuestionType::Number->value;
        $isBoolean = fn (Get $get): bool => $get('type') === QuestionType::Boolean->value;
        $advanced = [
            TextInput::make('code')->label('Kode')->maxLength(40)->rule('regex:/^[a-z][a-z0-9_-]{0,39}$/D')
                ->helperText('Biarkan kosong untuk kode otomatis. Kode lama dipertahankan jika nama diubah.'),
            TextInput::make('weight')->label('Bobot (%)')->numeric()->minValue(0)->maxValue(100)
                ->visible(fn (Get $get): bool => $level !== 'question' || ! $isText($get))
                ->required(fn (Get $get): bool => ! $automatic && ($level !== 'question' || ! $isText($get)))->disabled($automatic)
                ->helperText($automatic ? 'Bobot dihitung otomatis untuk kelompok ini.' : 'Atur bobot dalam kelompok yang sama.'),
        ];
        $label = $level === 'question'
            ? Textarea::make('label')->label('Pertanyaan')->rows(2)
            : TextInput::make('label')->label($level === 'dimension' ? 'Nama Dimensi' : 'Nama Indikator');
        $fields = [$label->required()->maxLength(255)->extraInputAttributes(['data-testid' => 'builder-node-label'])];
        if ($level === 'question') {
            $originalType = $index === -1 ? null : InstrumentBuilderState::group($this->builderState, $level, $dimension, $indicator)[$index]['type'];
            $changesType = fn (Get $get): bool => $originalType !== null && $get('type') !== $originalType;
            $fields = [...$fields,
                Select::make('type')->label('Jenis Jawaban')->required()->native(false)->live()
                    ->extraAttributes(['data-testid' => 'builder-answer-type'])
                    ->options(collect(QuestionType::cases())->mapWithKeys(fn (QuestionType $type): array => [$type->value => $type->label()])->all())
                    ->helperText('Mengganti jenis jawaban akan mengganti konfigurasi khusus tipe sebelumnya. Perubahan baru disimpan setelah menekan Simpan.')
                    ->afterStateUpdated(function (Set $set, ?string $state, ?string $old): void {
                        $choices = [QuestionType::SingleChoice->value, QuestionType::MultipleChoice->value];
                        if (! (in_array($state, $choices, true) && in_array($old, $choices, true))) {
                            $set('options', InstrumentBuilderState::editorOptions($state ?? ''));
                        }
                        $set('likert_preset', null);
                        $set('confirm_type_change', false);
                        if ($state === QuestionType::Number->value) {
                            $set('min', 0);
                            $set('max', 100);
                            $set('slider_step', null);
                            $set('slider_min_label', null);
                            $set('slider_max_label', null);
                        }
                        if (QuestionType::tryFrom((string) $state)?->isText()) {
                            $set('reverse', false);
                        }
                    }),
                Toggle::make('confirm_type_change')->label('Saya memahami konfigurasi jenis sebelumnya akan diganti')
                    ->visible($changesType)->rule('accepted', $changesType),
                Section::make('Rentang dan slider')
                    ->description('Penilai dapat menggeser slider atau mengetik angka secara langsung. Tidak ada nilai yang dipilih otomatis.')
                    ->visible($isNumeric)->columns(2)->schema([
                        TextInput::make('min')->label('Nilai Minimum')->numeric()->minValue(-100000)->maxValue(100000)->required()->live(onBlur: true)->extraInputAttributes(['data-testid' => 'builder-number-min']),
                        TextInput::make('max')->label('Nilai Maksimum')->numeric()->minValue(-100000)->maxValue(100000)->gt('min')->required()->live(onBlur: true)->extraInputAttributes(['data-testid' => 'builder-number-max']),
                        TextInput::make('slider_step')->label('Interval slider')->numeric()->rule('gt:0')
                            ->maxValue(fn (Get $get): float => max(0, (float) $get('max') - (float) $get('min')))
                            ->extraInputAttributes(['data-testid' => 'builder-number-step'])->placeholder('Otomatis')->helperText('Opsional. Kosongkan untuk interval otomatis. Input manual tetap menerima desimal dalam rentang.')->columnSpanFull(),
                        TextInput::make('slider_min_label')->label('Label minimum (opsional)')->maxLength(100)->placeholder('Sangat rendah')->extraInputAttributes(['data-testid' => 'builder-number-min-label']),
                        TextInput::make('slider_max_label')->label('Label maksimum (opsional)')->maxLength(100)->placeholder('Sangat tinggi')->extraInputAttributes(['data-testid' => 'builder-number-max-label']),
                    ]),
                Section::make('Skala dan opsi jawaban')
                    ->description(fn (Get $get): string => match ($get('type')) {
                        QuestionType::Likert->value => 'Likert baru otomatis menggunakan skala 1–5. Pilih preset atau sesuaikan label dan skor.',
                        QuestionType::Boolean->value => 'Tepat dua pilihan. Sesuaikan skor tanpa menambah atau menghapus pilihan.',
                        QuestionType::MultipleChoice->value => 'Penilai dapat memilih beberapa jawaban. Skor adalah rata-rata skor pilihan terpilih yang dinormalisasi.',
                        default => 'Penilai memilih satu jawaban. Tambahkan setidaknya dua opsi dengan skor yang sesuai.',
                    })
                    ->visible(fn (Get $get): bool => QuestionType::tryFrom((string) $get('type'))?->hasOptions() ?? false)
                    ->collapsible(fn (Get $get): bool => $get('type') === QuestionType::Likert->value)
                    ->collapsed(fn (Get $get): bool => $get('type') === QuestionType::Likert->value)
                    ->schema([
                        Select::make('likert_preset')->label('Preset skala')->placeholder('Kustom / gunakan opsi saat ini')
                            ->options(InstrumentBuilderState::LIKERT_PRESETS)->visible(fn (Get $get): bool => $get('type') === QuestionType::Likert->value)
                            ->live()->dehydrated(false)->helperText('Memilih preset mengganti daftar opsi pada draf form ini. Label dan skor tetap dapat diedit.')
                            ->afterStateUpdated(function (Set $set, ?string $state): void {
                                if (isset(InstrumentBuilderState::LIKERT_PRESETS[$state])) {
                                    $set('options', InstrumentBuilderState::likertPreset($state));
                                }
                            }),
                        Repeater::make('options')->hiddenLabel()->minItems(2)->maxItems(fn (Get $get): int => $isBoolean($get) ? 2 : 30)
                            ->addable(fn (Get $get): bool => ! $isBoolean($get))
                            ->deletable(fn (Get $get): bool => ! $isBoolean($get))
                            ->reorderable(fn (Get $get): bool => ! $isBoolean($get))
                            ->columns(['default' => 1, 'sm' => 3])->schema([
                                TextInput::make('label')->label('Jawaban')->required()->maxLength(255)->columnSpan(['default' => 1, 'sm' => 2])
                                    ->disabled(fn (Get $get): bool => $get('../../type') === QuestionType::Boolean->value)->dehydrated()
                                    ->extraInputAttributes(['data-testid' => 'builder-option-label']),
                                TextInput::make('score')->label('Skor')->numeric()->minValue(-100000)->maxValue(100000)->required()
                                    ->extraInputAttributes(['data-testid' => 'builder-option-score']),
                                Hidden::make('code')->rule('regex:/^[a-z][a-z0-9_-]{0,39}$/D'),
                            ])->addActionLabel('Tambah opsi jawaban'),
                    ]),
                Text::make(fn (Get $get): string => $get('type') === QuestionType::ShortText->value
                    ? 'Jawaban singkat, maksimal 255 karakter. Pertanyaan kualitatif tidak memengaruhi skor.'
                    : 'Jawaban panjang, maksimal 4.000 karakter. Pertanyaan kualitatif tidak memengaruhi skor.')
                    ->visible($isText),
                Toggle::make('required')->label('Wajib Diisi'),
                Toggle::make('allow_na')->label('Izinkan Tidak Berlaku'),
            ];
            $advanced = [...$advanced,
                Textarea::make('description')->label('Deskripsi')->maxLength(1000),
                Textarea::make('help')->label('Petunjuk')->maxLength(1000),
                Toggle::make('active')->label('Aktif'),
                Toggle::make('reverse')->label('Skor Terbalik')->visible(fn (Get $get): bool => ! $isText($get)),
            ];
        }

        return [...$fields, Section::make('Pengaturan Lanjutan')->schema($advanced)->collapsible()->collapsed()];
    }

    private function persist(array $state): void
    {
        try {
            $this->loadDraft(app(InstrumentBuilder::class)->save($this->actor(), $this->draftId, $this->revision, $state));
            Notification::make()->success()->title('Draf tersimpan')->send();
        } catch (ValidationException $error) {
            $this->saveFailed = true;
            Notification::make()->danger()->title('Gagal menyimpan')->body(implode(' ', array_slice($error->validator->errors()->all(), 0, 3)))->send();
            throw $error;
        }
    }

    private function loadDraft(InstrumentBuilderDraft $draft): void
    {
        $this->saveFailed = false;
        $this->builderState = $draft->state;
        $this->revision = $draft->revision;
        $this->importState = null;
        $this->importRevision = null;
    }

    private function resetSelection(): void
    {
        $this->selectedDimension = null;
        $this->selectedIndicator = null;
        $this->expanded = [];
        if ($this->builderState['dimensions'] !== []) {
            $this->selectDimension(0);
        }
    }

    private function draft(): InstrumentBuilderDraft
    {
        return app(InstrumentBuilder::class)->get($this->actor(), $this->draftId);
    }

    private function actor(): User
    {
        $actor = Auth::guard('web')->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
