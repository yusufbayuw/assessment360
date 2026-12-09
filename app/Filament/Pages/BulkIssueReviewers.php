<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
use App\Filament\Support\CredentialFields;
use App\Models\AssessmentPeriod;
use App\Models\Employee;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\ReviewerAccount;
use App\Services\Assessment\WorkspacePeriod;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class BulkIssueReviewers extends Page
{
    protected static ?string $title = 'Penerbitan Akun Internal Massal';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.bulk-issue-reviewers';

    public ?array $data = [];

    public ?array $confirmation = [];

    #[Locked]
    public array $preview = [];

    #[Locked]
    public ?int $previewPeriod = null;

    #[Locked]
    public int $existingCount = 0;

    #[Locked]
    public string $requestId = '';

    public static function canAccess(): bool
    {
        return Gate::allows('create', ReviewerAccount::class);
    }

    public function mount(): void
    {
        Gate::authorize('create', ReviewerAccount::class);
        $periods = $this->periods();
        $period = request()->integer('period');
        $this->form->fill(['period_id' => isset($periods[$period]) ? $period : ($period ? null : array_key_first($periods)), 'mode' => 'participants']);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)->components([
            Select::make('period_id')
                ->helperText('Pilih periode terjadwal atau sedang berlangsung.')
                ->hintIcon('heroicon-o-information-circle', 'Periode harus sudah dijadwalkan, belum melewati tenggat, dan mengizinkan penerbitan akun. Setiap akun hanya berlaku pada periode tersebut; akun dari periode lain tidak disalin.')->label('Periode')->options(fn (): array => $this->periods())->searchable()->required()->live(),
            Select::make('mode')
                ->helperText('Tentukan kelompok penerima akun internal.')
                ->hintIcon('heroicon-o-information-circle', 'Peserta periode memakai snapshot peserta yang masih aktif. Unit dan jabatan memakai data master aktif saat ini; pilihan nama memungkinkan pegawai tertentu. Penerbitan akun tidak otomatis membuat mapping. Akun internal yang sudah ada dilewati, termasuk yang dicabut.')->label('Pilih penerima')->options([
                    'participants' => 'Peserta periode (pegawai aktif)', 'unit' => 'Unit organisasi', 'position' => 'Jabatan', 'selected' => 'Pilih pegawai tertentu',
                ])->required()->live(),
            Select::make('unit_id')
                ->helperText('Pilih unit penerima akun.')
                ->hintIcon('heroicon-o-information-circle', 'Hanya pegawai aktif yang berada langsung di unit terpilih. Subunit tidak otomatis disertakan. Tidak dibatasi pada peserta yang dinilai; pratinjau maksimal 100 akun baru.')->label('Unit organisasi')->visible(fn (Get $get): bool => $get('mode') === 'unit')->required()
                ->options(fn (): array => OrganizationalUnit::where('active', true)->orderBy('name')->pluck('name', 'id')->all())->searchable()->live(),
            Select::make('position_id')
                ->helperText('Pilih jabatan penerima akun.')
                ->hintIcon('heroicon-o-information-circle', 'Memilih pegawai aktif dengan jabatan tersebut tanpa membatasi unit atau peserta periode. Akun yang sudah ada dilewati. Periksa pratinjau sebelum penerbitan.')->label('Jabatan')->visible(fn (Get $get): bool => $get('mode') === 'position')->required()
                ->options(fn (): array => Position::where('active', true)->orderBy('name')->pluck('name', 'id')->all())->searchable()->live(),
            Select::make('employee_ids')
                ->helperText('Pilih hingga 100 pegawai aktif.')
                ->hintIcon('heroicon-o-information-circle', 'Cari nama atau nomor pegawai. Hanya penerima yang dipilih dipertimbangkan; akun internal yang sudah ada pada periode dilewati. Penerbitan tidak mengganti kredensial lama dan tidak membuat penugasan.')->label('Pegawai aktif')->visible(fn (Get $get): bool => $get('mode') === 'selected')
                ->required()->multiple()->maxItems(100)->searchable()->live()
                ->getSearchResultsUsing(fn (string $search): array => Employee::where('active', true)
                    ->where(fn ($query) => $query->where('full_name', 'like', '%'.$search.'%')->orWhere('employee_number', 'like', '%'.$search.'%'))
                    ->orderBy('full_name')->limit(50)->get()->mapWithKeys(fn (Employee $person): array => [$person->id => $person->full_name.' · '.$person->employee_number])->all())
                ->getOptionLabelsUsing(fn (array $values): array => Employee::whereKey($values)->where('active', true)->get()
                    ->mapWithKeys(fn (Employee $person): array => [$person->id => $person->full_name.' · '.$person->employee_number])->all()),
        ]);
    }

    public function updatedData(): void
    {
        $this->clearPreview();
    }

    public function previewRecipients(): void
    {
        Gate::authorize('create', ReviewerAccount::class);
        $this->clearPreview();
        $data = $this->form->getState();
        $period = AssessmentPeriod::whereKey($data['period_id'])->whereIn('status', [PeriodStatus::Scheduled->value, PeriodStatus::Open->value])->where('ends_at', '>', now())->firstOrFail();
        $query = Employee::query()->where('active', true);
        match ($data['mode']) {
            'participants' => $query->whereIn('id', $period->participants()->select('employee_id')),
            'unit' => $query->where('organizational_unit_id', $data['unit_id']),
            'position' => $query->where('position_id', $data['position_id']),
            'selected' => $query->whereKey($data['employee_ids']),
            default => throw ValidationException::withMessages(['data.mode' => 'Pilihan penerima tidak valid.']),
        };
        $existing = DB::table('reviewer_recipients')->where('assessment_period_id', $period->id)->whereNotNull('employee_id')->select('employee_id');
        $this->existingCount = (clone $query)->whereIn('id', $existing)->count();
        // Next batches are deterministic, skipping accounts that already exist.
        $this->preview = $query->whereNotIn('id', $existing)->orderBy('full_name')->orderBy('id')->limit(100)
            ->get(['id', 'full_name', 'employee_number'])->toArray();
        $this->previewPeriod = $period->id;
        $this->requestId = (string) Str::uuid();
        $this->confirmationForm->fill(['format' => 'pdf', 'confirmed' => false]);
    }

    public function confirmationForm(Schema $schema): Schema
    {
        return $schema->statePath('confirmation')->components([
            CredentialFields::expiry(),
            CredentialFields::format(),
            CredentialFields::confirmation('Saya menyetujui penerbitan akun baru dan akan menjaga kerahasiaan dokumen.',
                'Centang untuk menerbitkan akun pada pratinjau.', 'Sistem memeriksa ulang penerima saat konfirmasi. Akun lama tidak direset dan penugasan tidak dibuat otomatis. Unduh dokumen dan simpan secara rahasia.'),
        ])->columns(2);
    }

    public function previewSummary(Schema $schema): Schema
    {
        Gate::authorize('create', ReviewerAccount::class);

        return $schema->components([
            TextEntry::make('recipients')->label('Calon penerima')->state(fn (): array => array_map(fn (array $person): string => $person['full_name'].' · '.$person['employee_number'], $this->preview))
                ->listWithLineBreaks()->bulleted(),
        ]);
    }

    public function confirmIssuance(): void
    {
        Gate::authorize('create', ReviewerAccount::class);
        abort_if($this->previewPeriod === null || $this->preview === [], 422);
        $data = $this->confirmationForm->getState();
        $this->dispatch('assessment-credential-post', target: 'credential-bulk-post', parameters: [
            'period_id' => $this->previewPeriod,
            'employee_ids' => array_column($this->preview, 'id'),
            'request_id' => $this->requestId,
            'expires_at' => CredentialFields::localExpiry($data['expires_at'] ?? null),
            'format' => $data['format'],
            'confirmed' => 1,
        ]);
    }

    private function clearPreview(): void
    {
        $this->preview = [];
        $this->previewPeriod = null;
        $this->existingCount = 0;
        $this->requestId = '';
        $this->confirmation = [];
    }

    private function periods(): array
    {
        Gate::authorize('create', ReviewerAccount::class);

        return WorkspacePeriod::issuable()->pluck('name', 'id')->all();
    }
}
