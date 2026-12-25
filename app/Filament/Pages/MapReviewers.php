<?php

namespace App\Filament\Pages;

use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\PeriodEmployee;
use App\Models\ReviewerAccount;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\ReviewerRelationshipPolicy;
use App\Services\Assessment\WorkspacePeriod;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class MapReviewers extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Atur Penugasan Penilai';

    protected static string|\UnitEnum|null $navigationGroup = 'Pelaksanaan';

    protected static ?int $navigationSort = 230;

    protected string $view = 'filament.pages.map-reviewers';

    public ?array $data = [];

    #[Locked]
    public ?int $previewPeriod = null;

    #[Locked]
    public array $preview = [];

    #[Locked]
    public ?array $selfSummary = null;

    public static function canAccess(): bool
    {
        return Gate::allows('create', AssessmentAssignment::class);
    }

    public function mount(): void
    {
        Gate::authorize('create', AssessmentAssignment::class);
        $requestedPeriod = request()->integer('period');
        $period = $requestedPeriod ? WorkspacePeriod::issuable()->find($requestedPeriod) : WorkspacePeriod::issuable()->first();
        $reviewer = $period === null ? null : ReviewerAccount::where('assessment_period_id', $period->id)
            ->whereNull('revoked_at')->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->find(request()->integer('reviewer'));
        $participant = $period?->participants()->find(request()->integer('participant'));
        $category = request()->integer('category');
        $validCategory = $participant !== null && isset($participant->scoringConfiguration($period)['categories'][$category]);
        $this->form->fill([
            'mode' => $validCategory ? 'employee' : 'reviewer', 'period_id' => $period?->id, 'reviewer_id' => $reviewer?->id,
            'participant_id' => $validCategory ? $participant->id : null, 'category_id' => $validCategory ? $category : null,
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('readiness')->label('Periksa Kesiapan')->icon('heroicon-o-clipboard-document-check')->color('gray')
                ->visible(fn (): bool => AssessmentReadiness::canAccess())
                ->url(fn (): string => AssessmentReadiness::getUrl(['period' => $this->data['period_id'] ?? null])),
            Action::make('manageAssignments')->label('Penugasan yang Sudah Dibuat')->icon('heroicon-o-clipboard-document-list')
                ->url(fn (): string => ManageAssignments::getUrl(['period' => $this->data['period_id'] ?? null])),
            Action::make('importMapping')->label('Impor Penugasan Excel')->color('gray')->icon('heroicon-o-arrow-up-tray')
                ->visible(fn (): bool => array_key_exists('assignments', ImportData::types()))
                ->url(fn (): string => ImportData::getUrl(['kind' => 'assignments', 'period' => $this->data['period_id'] ?? null])),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)->components([
            Select::make('period_id')
                ->helperText('Pilih periode dengan peserta dan aturan yang sudah dibekukan.')
                ->hintIcon('heroicon-o-information-circle', 'Periode harus terjadwal atau terbuka dan belum berakhir. Mengganti periode mengosongkan pilihan kategori, akun, peserta dan unit. Penugasan dibuat hanya setelah pratinjau dan konfirmasi.')->label('Periode')->required()->searchable()->live()
                ->options(fn (): array => WorkspacePeriod::issuable()->pluck('name', 'id')->all())
                ->afterStateUpdated(function (Set $set): void {
                    foreach (['category_id', 'reviewer_id', 'reviewer_ids', 'participant_id', 'participant_ids', 'unit_id'] as $field) {
                        $set($field, in_array($field, ['reviewer_ids', 'participant_ids'], true) ? [] : null);
                    }
                    $this->clearPreview();
                }),
            Select::make('mode')
                ->helperText('Pilih pola hubungan penilai dan pegawai.')
                ->hintIcon('heroicon-o-information-circle', 'Satu penilai ke banyak peserta, satu peserta ke banyak penilai, unit, hierarki, atau penilaian diri otomatis. Mode diri mencari akun internal milik peserta; mode lain tetap memerlukan kategori dan akun yang sesuai. Sistem menolak pasangan ganda dengan kategori berbeda.')->label('Cara Menentukan Penilai')->required()->live()->options([
                    'reviewer' => 'Satu penilai ke beberapa pegawai',
                    'employee' => 'Satu pegawai ke beberapa penilai',
                    'unit' => 'Penilai ke seluruh peserta dalam satu unit',
                    'hierarchy' => 'Pilih berdasarkan hierarki atau kebijakan',
                    'self' => 'Penilaian diri otomatis',
                ]),
            Select::make('category_id')
                ->helperText('Pilih kategori penilai untuk pasangan yang akan dibuat.')
                ->hintIcon('heroicon-o-information-circle', 'Kategori harus tercakup pada konfigurasi beku setiap peserta dan memiliki versi instrumen. Pemilihan ini bukan pengaturan bobot. Kategori diri hanya dapat dipakai oleh pemilik akun internal yang sama dengan peserta.')->label('Kategori Penilai')->visible(fn (Get $get): bool => $get('mode') !== 'self')->required()->searchable()->live()
                ->options(fn (Get $get): array => collect(AssessmentPeriod::find($get('period_id'))?->frozenCategories() ?? [])
                    ->map(fn (array $category): string => $category['name'])->all()),
            Select::make('reviewer_id')
                ->helperText('Pilih satu akun untuk menilai beberapa peserta.')
                ->hintIcon('heroicon-o-information-circle', 'Akun berasal dari periode terpilih dan harus masih dapat digunakan. Akun internal dikenali melalui nama/nomor pegawai dan username; akun eksternal melalui username. Penugasan baru muncul setelah konfirmasi.')->label('Akun Penilai')->visible(fn (Get $get): bool => $get('mode') === 'reviewer')
                ->required()->searchable()->live()->options(fn (Get $get): array => $this->reviewers($get('period_id'))),
            Select::make('reviewer_ids')
                ->helperText('Pilih hingga 100 akun penilai.')
                ->hintIcon('heroicon-o-information-circle', 'Digunakan pada mode satu peserta, unit atau hierarki. Setiap akun harus masih berlaku dan cocok dengan periode. Pasangan identik yang sudah ada dilewati; pasangan berbeda kategori ditolak.')->label('Akun Penilai')->visible(fn (Get $get): bool => in_array($get('mode'), ['employee', 'unit', 'hierarchy'], true))
                ->required()->multiple()->maxItems(100)->searchable()->live()->options(fn (Get $get): array => $this->reviewers($get('period_id'))),
            Select::make('participant_id')
                ->helperText('Pilih satu pegawai yang akan dinilai.')
                ->hintIcon('heroicon-o-information-circle', 'Pilihan berasal dari snapshot peserta periode, bukan seluruh master pegawai. Akun-akun terpilih akan menilai pegawai ini pada kategori yang sesuai setelah konfirmasi.')->label('Pegawai')->visible(fn (Get $get): bool => $get('mode') === 'employee')
                ->required()->searchable()->live()->options(fn (Get $get): array => $this->participants($get('period_id'))),
            Select::make('participant_ids')
                ->helperText('Pilih hingga 100 peserta yang akan dinilai.')
                ->hintIcon('heroicon-o-information-circle', 'Hanya peserta pada snapshot periode. Satu akun akan menerima penugasan untuk setiap peserta yang dipilih; masing-masing harus memenuhi kategori dan instrumen yang berlaku.')->label('Pegawai')->visible(fn (Get $get): bool => $get('mode') === 'reviewer')
                ->required()->multiple()->maxItems(100)->searchable()->live()->options(fn (Get $get): array => $this->participants($get('period_id'))),
            Select::make('unit_id')
                ->helperText('Pilih unit tujuan penugasan.')
                ->hintIcon('heroicon-o-information-circle', 'Menggunakan unit pada snapshot peserta periode, bukan perubahan terbaru pada master. Akun yang dipilih dipasangkan dengan peserta pada unit tersebut sesuai aturan kategori. Periksa hasil pratinjau sebelum menyimpan.')->label('Unit Tujuan')->visible(fn (Get $get): bool => $get('mode') === 'unit')->required()->searchable()->live()
                ->options(fn (Get $get): array => PeriodEmployee::where('assessment_period_id', $get('period_id'))->get()
                    ->mapWithKeys(fn (PeriodEmployee $participant): array => [$participant->organizational_unit_id => $participant->identity_snapshot['unit']])->all()),
            Select::make('relationship')
                ->helperText('Pilih hubungan hierarki yang akan dipetakan.')
                ->hintIcon('heroicon-o-information-circle', 'Periode baru: Atasan dan Bawahan memakai hubungan jabatan induk langsung dalam unit yang sama; Rekan berarti satu unit. Snapshot lama dapat memakai relasi atasan langsung lama. Pilih Sesuai kebijakan kategori beku untuk mencari pasangan berdasarkan relasi yang dikonfigurasi. Penugasan tetap divalidasi pada konfirmasi.')->label('Hubungan Penilai terhadap Pegawai')->visible(fn (Get $get): bool => $get('mode') === 'hierarchy')
                ->required()->live()->options(['supervisor' => 'Jabatan atasan dalam unit', 'subordinate' => 'Jabatan bawahan dalam unit', 'peer' => 'Rekan dalam unit', 'policy' => 'Sesuai kebijakan kategori beku']),
            TextInput::make('exception_reason')->label('Alasan pengecualian hubungan (opsional)')
                ->helperText('Hanya Administrator Sistem, jika kebijakan mengizinkan. Berlaku untuk pasangan yang tidak memenuhi hubungan; maksimum tetap berlaku.')
                ->maxLength(500)->columnSpanFull()
                ->visible(fn (Get $get): bool => Auth::guard('web')->user()?->hasPermission('system') && in_array($get('mode'), ['reviewer', 'employee', 'unit'], true)),
        ]);
    }

    public function updatedData(): void
    {
        Gate::authorize('create', AssessmentAssignment::class);
        $this->clearPreview();
    }

    public function previewMapping(AssignmentMapping $mapping): void
    {
        Gate::authorize('create', AssessmentAssignment::class);
        $this->clearPreview();
        $data = $this->form->getState();
        $periodId = (int) $data['period_id'];
        if ($data['mode'] === 'self') {
            $result = $mapping->previewSelf(Auth::guard('web')->user(), $periodId);
            $this->preview = $result['preview'];
            $this->selfSummary = array_diff_key($result, ['preview' => true]);
            $this->previewPeriod = $periodId;
            $this->resetTable();

            return;
        }
        $reviewerIds = $data['mode'] === 'reviewer' ? [$data['reviewer_id']] : $data['reviewer_ids'];
        $reviewers = ReviewerAccount::where('assessment_period_id', $periodId)->whereKey($reviewerIds)->with('recipient')->get();
        abort_unless($reviewers->count() === count($reviewerIds), 422);

        $participants = PeriodEmployee::where('assessment_period_id', $periodId)
            ->when($data['mode'] === 'employee', fn ($query) => $query->whereKey($data['participant_id']))
            ->when($data['mode'] === 'reviewer', fn ($query) => $query->whereKey($data['participant_ids']))
            ->when($data['mode'] === 'unit', fn ($query) => $query->where('organizational_unit_id', $data['unit_id']))
            ->get();

        $rows = [];
        $people = $participants->keyBy('employee_id');
        $period = AssessmentPeriod::findOrFail($periodId);
        foreach ($reviewers as $reviewer) {
            $recipientId = $reviewer->recipient?->employee_id;
            foreach ($participants as $participant) {
                $category = $participant->scoringConfiguration($period)['categories'][$data['category_id']] ?? null;
                if ($data['mode'] === 'hierarchy' && $data['relationship'] === 'policy') {
                    $policy = $category['relationship_policy'] ?? null;
                    if ($policy === null || $policy['type'] === 'manual' || ! ReviewerRelationshipPolicy::matches($policy, $reviewer, $people->get($recipientId), $participant)) {
                        continue;
                    }
                } elseif ($data['mode'] === 'hierarchy' && ! $this->matchesHierarchy($data['relationship'], $recipientId, $people->get($recipientId), $participant)) {
                    continue;
                }
                if (in_array($data['mode'], ['unit', 'hierarchy'], true) && ($category === null || (($recipientId === $participant->employee_id) !== $category['is_self']))) {
                    continue;
                }
                $rows[] = [
                    'reviewer_account_id' => $reviewer->id,
                    'period_employee_id' => $participant->id,
                    'reviewer_category_id' => $data['category_id'],
                    'exception_reason' => $data['exception_reason'] ?? null,
                ];
                if (count($rows) > 1000) {
                    throw ValidationException::withMessages(['data.mode' => 'Maksimal 1.000 pasangan per konfirmasi. Kurangi pilihan.']);
                }
            }
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['rows' => 'Tidak ada pasangan yang cocok. Periksa kategori, cakupan, dan aturan hubungan.']);
        }
        $this->preview = $mapping->preview(Auth::guard('web')->user(), $periodId, $rows);
        $this->previewPeriod = $periodId;
        $this->resetTable();
    }

    public function confirmMapping(AssignmentMapping $mapping): void
    {
        Gate::authorize('create', AssessmentAssignment::class);
        abort_if($this->previewPeriod === null || $this->preview === [], 422);
        $count = $mapping->confirm(Auth::guard('web')->user(), $this->previewPeriod, array_map(fn (array $item): array => [...$item['attributes'], 'exception_reason' => $item['exception_reason']], $this->preview));
        $this->clearPreview();
        $this->resetTable();
        Notification::make()->success()->title("{$count} penugasan ditambahkan")->send();
    }

    public function table(Table $table): Table
    {
        Gate::authorize('create', AssessmentAssignment::class);

        return $table->heading('Pratinjau Penugasan')
            ->description(fn (): string => count($this->preview).' pasangan tervalidasi. Konfirmasi akan menerapkan seluruh pasangan, bukan hanya halaman ini.')
            ->records(function (?string $search, ?string $sortColumn, ?string $sortDirection, int|string $page, int|string|null $recordsPerPage): LengthAwarePaginator {
                Gate::authorize('create', AssessmentAssignment::class);
                $rows = collect($this->preview)->mapWithKeys(fn (array $row, int $index): array => [$index + 1 => [
                    'username' => $row['username'], 'employee' => $row['employee'], 'category' => $row['category'],
                    'version' => $row['version'], 'status' => $row['existing'] ? 'Sudah Ada' : ($row['exception_reason'] !== null ? 'Pengecualian' : 'Baru'),
                ]])->when(filled($search), fn (Collection $items): Collection => $items->filter(fn (array $row): bool => Str::contains(Str::lower(implode(' ', $row)), Str::lower($search))))
                    ->when(in_array($sortColumn, ['username', 'employee', 'category', 'version', 'status'], true), fn (Collection $items): Collection => $items->sortBy($sortColumn, SORT_REGULAR, $sortDirection === 'desc'));

                $page = max(1, (int) $page);
                $recordsPerPage = in_array((int) $recordsPerPage, [10, 25, 50, 100], true) ? (int) $recordsPerPage : 25;

                return new LengthAwarePaginator($rows->forPage($page, $recordsPerPage), $rows->count(), $recordsPerPage, $page, ['pageName' => $this->getTablePaginationPageName()]);
            })
            ->columns([
                TextColumn::make('username')->label('Akun Penilai')->sortable(),
                TextColumn::make('employee')->label('Pegawai')->sortable()->wrap(),
                TextColumn::make('category')->label('Kategori')->sortable(),
                TextColumn::make('version')->label('Versi')->sortable(),
                TextColumn::make('status')->label('Status')->badge()->sortable()->color(fn (string $state): string => match ($state) {
                    'Baru' => 'success', 'Pengecualian' => 'warning', default => 'gray'
                }),
            ])
            ->headerActions([
                Action::make('confirmMapping')->label('Konfirmasi Penugasan')->icon('heroicon-o-check-circle')
                    ->visible(fn (): bool => $this->preview !== [])
                    ->requiresConfirmation()->modalDescription('Terapkan seluruh pasangan pada pratinjau?')
                    ->action(fn () => $this->confirmMapping(app(AssignmentMapping::class))),
            ])
            ->searchable()->paginated([10, 25, 50, 100])->defaultPaginationPageOption(25)
            ->emptyStateHeading('Belum ada pratinjau penugasan');
    }

    private function clearPreview(): void
    {
        $this->preview = [];
        $this->previewPeriod = null;
        $this->selfSummary = null;
        $this->flushCachedTableRecords();
    }

    private function reviewers(int|string|null $periodId): array
    {
        return ReviewerAccount::where('assessment_period_id', $periodId)->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->with('recipient.employee:id,full_name,employee_number')->orderBy('username')->get()
            ->mapWithKeys(function (ReviewerAccount $account): array {
                $employee = $account->recipient?->employee;

                return [$account->id => $employee ? $employee->full_name.' · '.$employee->employee_number.' · '.$account->username : $account->username];
            })->all();
    }

    private function participants(int|string|null $periodId): array
    {
        return PeriodEmployee::where('assessment_period_id', $periodId)->get()
            ->sortBy(fn (PeriodEmployee $participant): string => $participant->identity_snapshot['name'])
            ->mapWithKeys(fn (PeriodEmployee $participant): array => [$participant->id => $participant->identity_snapshot['name'].' · '.$participant->identity_snapshot['unit']])->all();
    }

    private function matchesHierarchy(string $relationship, ?int $recipientId, ?PeriodEmployee $reviewer, PeriodEmployee $employee): bool
    {
        if ($recipientId === null || $recipientId === $employee->employee_id) {
            return false;
        }

        $sameUnit = $reviewer?->organizational_unit_id === $employee->organizational_unit_id;
        $usesPositionHierarchy = array_key_exists('position_parent_id', $employee->identity_snapshot);
        if ($usesPositionHierarchy) {
            return match ($relationship) {
                'supervisor' => $sameUnit && $reviewer !== null && ($employee->identity_snapshot['position_parent_id'] ?? null) === $reviewer->position_id,
                'subordinate' => $sameUnit && ($reviewer?->identity_snapshot['position_parent_id'] ?? null) === $employee->position_id,
                'peer' => $sameUnit,
                default => false,
            };
        }

        return match ($relationship) {
            'supervisor' => ($employee->identity_snapshot['supervisor_id'] ?? null) === $recipientId,
            'subordinate' => ($reviewer?->identity_snapshot['supervisor_id'] ?? null) === $employee->employee_id,
            'peer' => $sameUnit,
            default => false,
        };
    }
}
