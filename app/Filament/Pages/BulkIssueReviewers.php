<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
use App\Models\AssessmentPeriod;
use App\Models\Employee;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\ReviewerAccount;
use Filament\Forms\Components\Select;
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
            Select::make('period_id')->label('Periode')->options(fn (): array => $this->periods())->searchable()->required()->live(),
            Select::make('mode')->label('Pilih penerima')->options([
                'participants' => 'Peserta periode (pegawai aktif)', 'unit' => 'Unit organisasi', 'position' => 'Jabatan', 'selected' => 'Pilih pegawai tertentu',
            ])->required()->live(),
            Select::make('unit_id')->label('Unit organisasi')->visible(fn (Get $get): bool => $get('mode') === 'unit')->required()
                ->options(fn (): array => OrganizationalUnit::where('active', true)->orderBy('name')->pluck('name', 'id')->all())->searchable()->live(),
            Select::make('position_id')->label('Jabatan')->visible(fn (Get $get): bool => $get('mode') === 'position')->required()
                ->options(fn (): array => Position::where('active', true)->orderBy('name')->pluck('name', 'id')->all())->searchable()->live(),
            Select::make('employee_ids')->label('Pegawai aktif')->visible(fn (Get $get): bool => $get('mode') === 'selected')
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
    }

    private function clearPreview(): void
    {
        $this->preview = [];
        $this->previewPeriod = null;
        $this->existingCount = 0;
        $this->requestId = '';
    }

    private function periods(): array
    {
        Gate::authorize('create', ReviewerAccount::class);

        return AssessmentPeriod::whereIn('status', [PeriodStatus::Scheduled->value, PeriodStatus::Open->value])->where('ends_at', '>', now())->latest('starts_at')->pluck('name', 'id')->all();
    }
}
