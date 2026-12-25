<?php

namespace App\Filament\Pages;

use App\Enums\RecipientType;
use App\Filament\Support\CredentialFields;
use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\PeriodEmployee;
use App\Models\ReviewerAccount;
use App\Services\Assessment\AssignmentLetters;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerLetterSecrets;
use App\Services\Assessment\WorkspacePeriod;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class IssueReviewerAccounts extends Page
{
    protected static ?string $title = 'Penerbitan Akun & Surat';

    protected static bool $shouldRegisterNavigation = false;

    protected static string|\UnitEnum|null $navigationGroup = 'Pelaksanaan';

    protected static ?int $navigationSort = 210;

    protected string $view = 'filament.pages.issue-reviewer-accounts';

    public ?array $data = [];

    #[Locked]
    public ?int $accountId = null;

    #[Locked]
    public ?string $operation = null;

    #[Locked]
    public array $batchIds = [];

    #[Locked]
    public string $requestId = '';

    #[Locked]
    public ?array $preview = null;

    public static function canAccess(): bool
    {
        return Gate::allows('create', ReviewerAccount::class);
    }

    public function mount(): void
    {
        Gate::authorize('create', ReviewerAccount::class);
        $this->requestId = (string) Str::uuid();
        if (request()->query('operation') !== null) {
            $data = request()->validate([
                'operation' => ['required', 'in:reset,print'],
                'account_ids' => ['required', 'array', 'min:1', 'max:100'],
                'account_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            ]);
            $this->operation = $data['operation'];
            $this->batchIds = $this->batch($data['account_ids'])->modelKeys();
            $this->confirmationForm->fill(['format' => 'pdf', 'confirmed' => false]);

            return;
        }
        if (request()->integer('account')) {
            $this->accountId = request()->integer('account');
            $this->account();
            $this->confirmationForm->fill(['format' => 'pdf']);

            return;
        }
        $periods = $this->periods();
        $id = request()->integer('period', (int) $periods->first()?->id);
        $this->form->fill([
            'period_id' => $periods->firstWhere('id', $id)?->id,
            'type' => RecipientType::UnidentifiedExternal->value,
            'quantity' => 1, 'format' => 'pdf', 'participant_ids' => [],
        ]);
    }

    public function hydrate(): void
    {
        Gate::authorize('create', ReviewerAccount::class);
    }

    private function periods(): Collection
    {
        Gate::authorize('create', ReviewerAccount::class);

        return WorkspacePeriod::issuable()->get();
    }

    private function period(mixed $id): ?AssessmentPeriod
    {
        return is_numeric($id) ? WorkspacePeriod::issuable()->find((int) $id) : null;
    }

    private function account(): ?ReviewerAccount
    {
        if ($this->accountId === null) {
            return null;
        }
        $account = ReviewerAccount::findOrFail($this->accountId);
        Gate::authorize('update', $account);

        return $account;
    }

    private function batch(?array $ids = null): Collection
    {
        return app(ReviewerCredentials::class)->batchSelection(auth('web')->user(), $ids ?? $this->batchIds, $this->operation);
    }

    private function employeeOptions(?string $search = null, ?int $id = null): array
    {
        Gate::authorize('create', ReviewerAccount::class);

        return Employee::where('active', true)->when($id !== null, fn ($query) => $query->whereKey($id))
            ->when(filled($search), fn ($query) => $query->where(fn ($people) => $people
                ->where('full_name', 'like', '%'.$search.'%')->orWhere('employee_number', 'like', '%'.$search.'%')))
            ->orderBy('full_name')->limit(50)->get(['id', 'full_name', 'employee_number'])
            ->mapWithKeys(fn (Employee $person): array => [$person->id => $person->full_name.' · '.$person->employee_number])->all();
    }

    private function participantOptions(mixed $periodId, mixed $categoryId, ?string $search = null, ?array $ids = null): array
    {
        Gate::authorize('create', AssessmentAssignment::class);
        $period = $this->period($periodId);
        if (! $period || ! is_numeric($categoryId)) {
            return [];
        }

        return $period->participants()
            ->when($ids !== null, fn ($query) => $query->whereKey($ids))
            ->when(filled($search), fn ($query) => $query->where(fn ($people) => $people
                ->where('identity_snapshot->name', 'like', '%'.$search.'%')
                ->orWhere('identity_snapshot->unit', 'like', '%'.$search.'%')
                ->orWhere('identity_snapshot->number', 'like', '%'.$search.'%')))
            ->get()->filter(fn (PeriodEmployee $person): bool => isset($person->scoringConfiguration($period)['categories'][$categoryId]))
            ->sortBy(fn (PeriodEmployee $person) => $person->identity_snapshot['name'])->take($ids === null ? 50 : 100)
            ->mapWithKeys(fn (PeriodEmployee $person): array => [$person->id => $person->identity_snapshot['name'].' · '.$person->identity_snapshot['unit']])->all();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Select::make('period_id')->label('Periode Penilaian')
                ->options(fn (): array => $this->periods()->pluck('name', 'id')->all())->searchable()->required()->live()
                ->afterStateUpdated(function (Set $set): void {
                    $set('category_id', null);
                    $set('participant_ids', []);
                    $this->preview = null;
                })
                ->helperText('Pilih periode yang masih dapat menerima akun baru.')
                ->hintIcon('heroicon-o-information-circle', 'Akun terikat satu periode terjadwal/terbuka yang belum berakhir. Memilih periode hanya mengganti konteks form; belum menerbitkan akun.'),
            Section::make('Penerima akun')->columns(2)->schema([
                Select::make('type')->label('Jenis Penerima')
                    ->options(collect(array_reverse(RecipientType::cases()))->mapWithKeys(fn (RecipientType $type): array => [$type->value => $type->label()])->all())
                    ->required()->live()->afterStateUpdated(function (Set $set): void {
                        $set('quantity', 1);
                        $set('employee_id', null);
                        $set('recipient_name', null);
                        $this->preview = null;
                    })
                    ->helperText('Pilih internal, eksternal bernama, atau tanpa nama.')
                    ->hintIcon('heroicon-o-information-circle', 'Internal memakai pegawai aktif, satu akun per pegawai per periode. Eksternal bernama memerlukan nama penerima. Eksternal tanpa nama dapat diterbitkan massal. Anonimitas hasil diatur pada kategori, bukan jenis penerima.'),
                TextInput::make('quantity')->label('Jumlah Akun')->integer()->minValue(1)->maxValue(100)
                    ->visible(fn (Get $get): bool => $get('type') === RecipientType::UnidentifiedExternal->value)->required()
                    ->helperText('Isi 1–100 untuk penerima tanpa nama.')
                    ->hintIcon('heroicon-o-information-circle', 'Penerima internal atau eksternal bernama selalu satu akun. Setiap akun memiliki kredensial unik. Penugasan langsung dibuat bagi setiap akun baru; maksimal 1.000 penugasan per penerbitan.'),
                Select::make('employee_id')->label('Pegawai Penerima (untuk internal)')
                    ->visible(fn (Get $get): bool => $get('type') === RecipientType::Internal->value)->required()->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => $this->employeeOptions($search))
                    ->getOptionLabelUsing(fn ($value): ?string => $this->employeeOptions(id: (int) $value)[$value] ?? null)
                    ->helperText('Cari nama atau nomor pegawai aktif.')
                    ->hintIcon('heroicon-o-information-circle', 'Wajib untuk internal, satu akun per pegawai per periode. Penerima tidak harus menjadi peserta yang dinilai. Akun yang sudah ada tidak diterbitkan ulang; gunakan pengelolaan kredensial.'),
                TextInput::make('recipient_name')->label('Nama Penerima (untuk eksternal bernama)')->maxLength(200)
                    ->visible(fn (Get $get): bool => $get('type') === RecipientType::NamedExternal->value)->required()
                    ->helperText('Isi nama jika memilih eksternal bernama.')
                    ->hintIcon('heroicon-o-information-circle', 'Wajib untuk jenis eksternal bernama, maksimal 200 karakter. Nama penerima disimpan terenkripsi dan digunakan untuk distribusi rahasia; tidak menjadi nama pengguna login.'),
                CredentialFields::expiry(),
            ])->visible(fn (Get $get): bool => $this->period($get('period_id')) !== null),
            Section::make('Penugasan Langsung (Opsional)')->columns(2)->schema([
                Select::make('category_id')->label('Kategori Penilai')->searchable()->live()
                    ->options(fn (Get $get): array => collect($this->period($get('period_id'))?->frozenCategories() ?? [])->map(fn (array $category): string => $category['name'])->all())
                    ->afterStateUpdated(function (Set $set): void {
                        $set('participant_ids', []);
                        $this->preview = null;
                    })
                    ->helperText('Pilih kategori jika sekaligus membuat penugasan.')
                    ->hintIcon('heroicon-o-information-circle', 'Kategori harus tersedia untuk peserta terpilih dan mempunyai versi instrumen yang dibekukan. Penilaian diri memerlukan akun internal pemilik peserta. Kosongkan penugasan langsung untuk melakukan mapping kemudian.'),
                Select::make('participant_ids')->label('Pegawai yang Dinilai')->multiple()->maxItems(100)->searchable()
                    ->disabled(fn (Get $get): bool => blank($get('category_id')))
                    ->getSearchResultsUsing(fn (Get $get, string $search): array => $this->participantOptions($get('period_id'), $get('category_id'), $search))
                    ->getOptionLabelsUsing(fn (Get $get, array $values): array => $this->participantOptions($get('period_id'), $get('category_id'), ids: $values))
                    ->helperText('Pilih kategori dahulu, lalu cari peserta yang memiliki kategori tersebut.')
                    ->hintIcon('heroicon-o-information-circle', 'Akun baru menerima penugasan setelah konfirmasi; pilihan kosong menerbitkan akun tanpa mapping. Maksimal 100 peserta dan 1.000 pasangan per penerbitan.'),
            ])->visible(fn (Get $get): bool => Gate::allows('create', AssessmentAssignment::class) && $this->period($get('period_id')) !== null),
            Section::make('Dokumen rahasia')->columns(2)->schema([
                Select::make('template_id')->label('Templat Dokumen')->searchable()
                    ->options(fn (): array => DocumentTemplate::orderBy('name')->pluck('name', 'id')->all())->placeholder('Bawaan')
                    ->helperText('Pilih isi tambahan surat PDF, atau gunakan bawaan.')
                    ->hintIcon('heroicon-o-information-circle', 'Templat memengaruhi isi surat PDF, bukan password, hak akses, instrumen atau penugasan. Excel berisi daftar kredensial dan tidak menggunakan isi templat surat.'),
                CredentialFields::format(),
            ])->visible(fn (Get $get): bool => $this->period($get('period_id')) !== null),
        ]);
    }

    public function confirmationForm(Schema $schema): Schema
    {
        $fields = [];
        if ($this->operation !== 'print') {
            $fields[] = CredentialFields::format();
        }
        if ($this->operation === 'reset') {
            $fields[] = CredentialFields::confirmation('Saya memahami dampak reset dan menyetujui penerbitan kredensial baru untuk semua akun di atas.',
                'Centang untuk menyetujui reset seluruh akun terpilih.', 'Reset mengganti password dan menonaktifkan sesi lama. Penugasan dan respons terkirim tetap ada. Distribusikan kredensial baru hanya kepada penerima.');
        } elseif ($this->operation === 'print') {
            $fields[] = CredentialFields::confirmation('Saya berwenang mengunduh kredensial dan akan menyerahkan surat hanya kepada penerima yang bersangkutan.',
                'Centang jika berwenang mengakses kredensial.', 'Cetak ulang atau lihat/salin tidak mereset password. Akses tercatat di audit. Dokumen berisi data rahasia; jangan membagikan batch kepada penerima individual.');
        }

        return $schema->statePath('data')->components($fields);
    }

    public function updatedData(): void
    {
        $this->preview = null;
    }

    public function prepareIssue(): void
    {
        Gate::authorize('create', ReviewerAccount::class);
        abort_unless($this->operation === null && $this->accountId === null, 403);
        $data = $this->form->getState();
        $period = $this->period($data['period_id'] ?? null);
        if (! $period) {
            throw ValidationException::withMessages(['data.period_id' => 'Pilih periode yang masih berlaku.']);
        }
        $type = RecipientType::from($data['type']);
        $quantity = $type === RecipientType::UnidentifiedExternal ? (int) $data['quantity'] : 1;
        $parameters = [
            'period_id' => $period->id, 'request_id' => $this->requestId, 'type' => $type->value, 'quantity' => $quantity,
            'employee_id' => $type === RecipientType::Internal ? ($data['employee_id'] ?? null) : null,
            'recipient_name' => $type === RecipientType::NamedExternal ? ($data['recipient_name'] ?? null) : null,
            'expires_at' => CredentialFields::localExpiry($data['expires_at'] ?? null),
            'template_id' => $data['template_id'] ?? null, 'format' => $data['format'],
        ];
        if (Gate::allows('create', AssessmentAssignment::class) && ! empty($data['participant_ids'])) {
            $ids = array_map('intval', $data['participant_ids']);
            $category = (int) ($data['category_id'] ?? 0);
            $labels = $this->participantOptions($period->id, $category, ids: $ids);
            if (count($ids) !== count($labels) || count($ids) * $quantity > 1000) {
                throw ValidationException::withMessages(['data.participant_ids' => 'Periksa kategori, pilihan peserta dan batas maksimal 1.000 penugasan.']);
            }
            $parameters['participant_ids'] = $ids;
            $parameters['category_id'] = $category;
            if ($this->preview !== $parameters) {
                $this->preview = $parameters;

                return;
            }
        }
        $this->dispatch('assessment-credential-post', target: 'credential-issue-post', parameters: $parameters);
    }

    public function submitConfirmation(?string $format = null): void
    {
        Gate::authorize('create', ReviewerAccount::class);
        abort_unless($this->operation !== null || $this->accountId !== null, 403);
        $data = $this->confirmationForm->getState();
        if ($this->operation === null) {
            $this->account();
            $parameters = ['format' => $data['format']];
        } else {
            $accounts = $this->batch();
            $selectedFormat = $this->operation === 'reset' ? $data['format'] : $format;
            abort_unless(in_array($selectedFormat, $this->operation === 'reset' ? ['pdf', 'xlsx'] : ['pdf', 'xlsx', 'view', 'zip'], true), 422);
            abort_if($selectedFormat === 'view' && $accounts->count() !== 1, 422);
            abort_if($selectedFormat === 'zip' && ($accounts->count() < 2 || $accounts->count() > AssignmentLetters::ZIP_MAX_ACCOUNTS), 422);
            $parameters = ['operation' => $this->operation, 'account_ids' => $accounts->modelKeys(), 'request_id' => $this->requestId, 'format' => $selectedFormat, 'confirmed' => 1];
        }
        $this->dispatch('assessment-credential-post', target: 'credential-confirmation-post', parameters: $parameters);
    }

    public function previewSummary(Schema $schema): Schema
    {
        return $schema->components(function (): array {
            if ($this->preview === null) {
                return [];
            }
            $period = $this->period($this->preview['period_id']);
            $labels = $this->participantOptions($period?->id, $this->preview['category_id'], ids: $this->preview['participant_ids']);

            return [Section::make('Pratinjau Penugasan untuk Setiap Akun Baru')->schema([
                TextEntry::make('preview_category')->label('Kategori')->state($period?->frozenCategories()[$this->preview['category_id']]['name'] ?? 'Tidak tersedia'),
                TextEntry::make('preview_people')->label('Pegawai yang dinilai')->state(array_values($labels))->listWithLineBreaks()->bulleted(),
                TextEntry::make('preview_count')->label('Total penugasan baru')->state((string) ($this->preview['quantity'] * count($labels))),
            ])];
        });
    }

    public function batchSummary(Schema $schema): Schema
    {
        return $schema->components(function (): array {
            if ($this->operation === null) {
                return [];
            }
            $batch = $this->batch();
            $secrets = app(ReviewerLetterSecrets::class);

            return [Section::make('Akun terpilih')->description($batch->first()->period->name.' · '.$batch->count().' akun dipilih.')->schema([
                TextEntry::make('batch_accounts')->hiddenLabel()->state($batch->map(fn (ReviewerAccount $account): string => $account->username.($this->operation === 'print'
                    ? ($secrets->available(auth('web')->user(), $account) ? ' · Salinan kredensial tersedia' : ' · Kata sandi tidak tersedia atau akun tidak aktif')
                    : ''))->all())->listWithLineBreaks()->bulleted(),
            ])];
        });
    }

    protected function getViewData(): array
    {
        Gate::authorize('create', ReviewerAccount::class);
        $batch = $this->operation !== null ? $this->batch() : null;
        $periods = $this->periods();

        return [
            'account' => $this->account(),
            'batch' => $batch,
            'availableCredentials' => $batch !== null && $this->operation === 'print'
                ? $batch->mapWithKeys(fn (ReviewerAccount $selected): array => [$selected->id => app(ReviewerLetterSecrets::class)->available(auth('web')->user(), $selected)])->all()
                : [],
            'operation' => $this->operation,
            'period' => $this->period($this->data['period_id'] ?? null),
            'periods' => $periods,
            'usernamePrefix' => ApplicationSetting::current()->reviewer_username_prefix,
        ];
    }
}
