<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\PeriodEmployee;
use App\Models\ReviewerAccount;
use App\Services\Assessment\AssignmentMapping;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class MapReviewers extends Page
{
    protected static ?string $title = 'Mapping Penilai';

    protected static string|\UnitEnum|null $navigationGroup = 'Pelaksanaan';

    protected string $view = 'filament.pages.map-reviewers';

    public ?array $data = [];

    #[Locked]
    public ?int $previewPeriod = null;

    #[Locked]
    public array $preview = [];

    public static function canAccess(): bool
    {
        return Gate::allows('create', AssessmentAssignment::class);
    }

    public function mount(): void
    {
        Gate::authorize('create', AssessmentAssignment::class);
        $this->form->fill(['mode' => 'reviewer']);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)->components([
            Select::make('period_id')->label('Periode')->required()->searchable()->live()
                ->options(fn (): array => AssessmentPeriod::query()->whereIn('status', [PeriodStatus::Scheduled->value, PeriodStatus::Open->value])
                    ->where('ends_at', '>', now())->pluck('name', 'id')->all()),
            Select::make('mode')->label('Cara Mapping')->required()->live()->options([
                'reviewer' => 'Satu penilai ke beberapa pegawai',
                'employee' => 'Satu pegawai ke beberapa penilai',
                'unit' => 'Penilai ke seluruh peserta dalam satu unit',
                'hierarchy' => 'Pilih berdasarkan hierarki',
            ]),
            Select::make('category_id')->label('Kategori Penilai')->required()->searchable()
                ->options(fn (Get $get): array => collect(AssessmentPeriod::find($get('period_id'))?->frozen_scoring_policy['categories'] ?? [])
                    ->map(fn (array $category): string => $category['name'])->all()),
            Select::make('reviewer_id')->label('Akun Penilai')->visible(fn (Get $get): bool => $get('mode') === 'reviewer')
                ->required()->searchable()->options(fn (Get $get): array => $this->reviewers($get('period_id'))),
            Select::make('reviewer_ids')->label('Akun Penilai')->visible(fn (Get $get): bool => $get('mode') !== 'reviewer')
                ->required()->multiple()->maxItems(100)->searchable()->options(fn (Get $get): array => $this->reviewers($get('period_id'))),
            Select::make('participant_id')->label('Pegawai')->visible(fn (Get $get): bool => $get('mode') === 'employee')
                ->required()->searchable()->options(fn (Get $get): array => $this->participants($get('period_id'))),
            Select::make('participant_ids')->label('Pegawai')->visible(fn (Get $get): bool => $get('mode') === 'reviewer')
                ->required()->multiple()->maxItems(100)->searchable()->options(fn (Get $get): array => $this->participants($get('period_id'))),
            Select::make('unit_id')->label('Unit Tujuan')->visible(fn (Get $get): bool => $get('mode') === 'unit')->required()->searchable()
                ->options(fn (Get $get): array => PeriodEmployee::where('assessment_period_id', $get('period_id'))->get()
                    ->mapWithKeys(fn (PeriodEmployee $participant): array => [$participant->organizational_unit_id => $participant->identity_snapshot['unit']])->all()),
            Select::make('relationship')->label('Hubungan Penilai terhadap Pegawai')->visible(fn (Get $get): bool => $get('mode') === 'hierarchy')
                ->required()->options(['supervisor' => 'Atasan langsung', 'subordinate' => 'Bawahan langsung', 'peer' => 'Rekan dalam unit']),
        ]);
    }

    public function previewMapping(AssignmentMapping $mapping): void
    {
        Gate::authorize('create', AssessmentAssignment::class);
        $this->preview = [];
        $data = $this->form->getState();
        $periodId = (int) $data['period_id'];
        $reviewerIds = $data['reviewer_ids'] ?? [$data['reviewer_id'] ?? null];
        $reviewers = ReviewerAccount::where('assessment_period_id', $periodId)->whereKey($reviewerIds)->with('recipient')->get();
        abort_unless($reviewers->count() === count($reviewerIds), 422);

        $participants = PeriodEmployee::where('assessment_period_id', $periodId)
            ->when($data['mode'] === 'employee', fn ($query) => $query->whereKey($data['participant_id']))
            ->when($data['mode'] === 'reviewer', fn ($query) => $query->whereKey($data['participant_ids']))
            ->when($data['mode'] === 'unit', fn ($query) => $query->where('organizational_unit_id', $data['unit_id']))
            ->get();

        $rows = [];
        $people = $participants->keyBy('employee_id');
        $isSelf = AssessmentPeriod::findOrFail($periodId)->frozen_scoring_policy['categories'][$data['category_id']]['is_self'] ?? false;
        foreach ($reviewers as $reviewer) {
            $recipientId = $reviewer->recipient?->employee_id;
            foreach ($participants as $participant) {
                if ($data['mode'] === 'hierarchy' && ! $this->matchesHierarchy($data['relationship'], $recipientId, $people->get($recipientId), $participant)) {
                    continue;
                }
                if ($data['mode'] === 'unit' && (($recipientId === $participant->employee_id) !== $isSelf)) {
                    continue;
                }
                $rows[] = [
                    'reviewer_account_id' => $reviewer->id,
                    'period_employee_id' => $participant->id,
                    'reviewer_category_id' => $data['category_id'],
                ];
                if (count($rows) > 1000) {
                    throw ValidationException::withMessages(['data.mode' => 'Maksimal 1.000 pasangan per konfirmasi. Kurangi pilihan.']);
                }
            }
        }

        $this->preview = $mapping->preview(Auth::guard('web')->user(), $periodId, $rows);
        $this->previewPeriod = $periodId;
    }

    public function confirmMapping(AssignmentMapping $mapping): void
    {
        Gate::authorize('create', AssessmentAssignment::class);
        abort_if($this->previewPeriod === null || $this->preview === [], 422);
        $count = $mapping->confirm(Auth::guard('web')->user(), $this->previewPeriod, array_column($this->preview, 'attributes'));
        $this->preview = [];
        $this->previewPeriod = null;
        Notification::make()->success()->title("{$count} penugasan ditambahkan")->send();
    }

    private function reviewers(int|string|null $periodId): array
    {
        return ReviewerAccount::where('assessment_period_id', $periodId)->whereNull('revoked_at')->orderBy('username')->pluck('username', 'id')->all();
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

        return match ($relationship) {
            'supervisor' => $employee->identity_snapshot['supervisor_id'] === $recipientId,
            'subordinate' => ($reviewer?->identity_snapshot['supervisor_id'] ?? null) === $employee->employee_id,
            'peer' => $reviewer?->organizational_unit_id === $employee->organizational_unit_id,
            default => false,
        };
    }
}
