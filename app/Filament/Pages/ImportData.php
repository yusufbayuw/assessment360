<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\AssignmentSpreadsheet;
use App\Services\Assessment\MasterSpreadsheet;
use App\Services\Assessment\Workbook;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ImportData extends Page
{
    protected static ?string $title = 'Impor Excel';

    protected static string|\UnitEnum|null $navigationGroup = 'Pelaksanaan';

    protected string $view = 'filament.pages.import-data';

    public ?array $data = [];

    #[Locked]
    public ?string $previewToken = null;

    #[Locked]
    public array $previewRows = [];

    #[Locked]
    public int $previewCount = 0;

    public static function canAccess(): bool
    {
        return static::types() !== [];
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)->components([
            Select::make('kind')->label('Data yang Diimpor')->required()->options(static::types())->live(),
            Select::make('period')->label('Periode')->required()->visible(fn (Get $get): bool => $get('kind') === 'assignments')
                ->options(fn (): array => AssessmentPeriod::whereIn('status', [PeriodStatus::Scheduled->value, PeriodStatus::Open->value])
                    ->where('ends_at', '>', now())->pluck('name', 'id')->all()),
            FileUpload::make('file')->label('Berkas XLSX')->storeFiles(false)->required()->maxSize(5120)
                ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->columnSpanFull(),
        ]);
    }

    public function previewImport(Workbook $workbook, MasterSpreadsheet $master, AssignmentSpreadsheet $assignment): void
    {
        abort_unless(static::canAccess(), 403);
        $this->resetPreview();
        $data = $this->form->getState();
        $actor = Auth::guard('web')->user();
        $file = $data['file'];
        $kind = $data['kind'];
        abort_unless(array_key_exists($kind, static::types()) && $file instanceof TemporaryUploadedFile, 422);

        $isAssignment = $kind === 'assignments';
        $periodId = $isAssignment ? (int) $data['period'] : null;
        $rows = $workbook->read($file->getRealPath(), $isAssignment ? AssignmentSpreadsheet::HEADERS : $master->headers($kind));
        $plan = $isAssignment ? $assignment->preview($actor, $periodId, $rows) : $master->preview($actor, $kind, $rows);
        $this->previewToken = (string) Str::uuid();
        Cache::put($this->key(), Crypt::encryptString(json_encode(['kind' => $kind, 'period' => $periodId, 'rows' => $rows], JSON_THROW_ON_ERROR)), now()->addMinutes(15));
        $this->previewCount = count($plan);
        $this->previewRows = array_map(
            fn (array $item): array => $isAssignment ? [
                $item['username'], $item['employee'], $item['category'], $item['existing'] ? 'Sudah Ada' : 'Baru',
            ] : [
                $item['key'], $item['label'], 'Baris '.$item['row'], $item['operation'],
            ],
            array_slice($plan, 0, 25),
        );
    }

    public function applyImport(MasterSpreadsheet $master, AssignmentSpreadsheet $assignments): void
    {
        abort_unless(static::canAccess(), 403);
        $record = $this->previewToken ? Cache::get($this->key()) : null;
        if ($record === null) {
            throw ValidationException::withMessages(['file' => 'Pratinjau kedaluwarsa. Unggah ulang berkas.']);
        }
        $data = json_decode(Crypt::decryptString($record), true, flags: JSON_THROW_ON_ERROR);
        $actor = Auth::guard('web')->user();
        $count = $data['kind'] === 'assignments'
            ? $assignments->apply($actor, $data['period'], $data['rows'])
            : $master->apply($actor, $data['kind'], $data['rows']);

        $this->resetPreview();
        $this->form->fill();
        Notification::make()->success()->title("{$count} baris diterapkan")->send();
    }

    public static function types(): array
    {
        $master = app(MasterSpreadsheet::class);
        $types = array_filter(MasterSpreadsheet::TYPES, fn (string $type): bool => Gate::allows('create', $master->model($type)), ARRAY_FILTER_USE_KEY);
        if (Gate::allows('create', AssessmentAssignment::class)) {
            $types['assignments'] = 'Mapping Penilai';
        }

        return $types;
    }

    private function key(): string
    {
        return 'assessment:import:'.Auth::guard('web')->id().':'.$this->previewToken;
    }

    private function resetPreview(): void
    {
        if ($this->previewToken !== null) {
            Cache::forget($this->key());
        }
        $this->previewToken = null;
        $this->previewRows = [];
        $this->previewCount = 0;
    }
}
