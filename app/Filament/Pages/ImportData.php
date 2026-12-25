<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\AssignmentSpreadsheet;
use App\Services\Assessment\MasterSpreadsheet;
use App\Services\Assessment\Workbook;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ImportData extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Impor Excel';

    protected static string|\UnitEnum|null $navigationGroup = 'Alat Bantu';

    protected static ?int $navigationSort = 410;

    protected string $view = 'filament.pages.import-data';

    public ?array $data = [];

    #[Locked]
    public ?string $previewToken = null;

    #[Locked]
    public array $previewRows = [];

    #[Locked]
    public int $previewCount = 0;

    #[Locked]
    public ?string $previewKind = null;

    public static function canAccess(): bool
    {
        return static::types() !== [];
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $kind = request()->query('kind');
        $kind = is_string($kind) && array_key_exists($kind, static::types()) ? $kind : null;
        $period = $kind === 'assignments' ? AssessmentPeriod::whereIn('status', [PeriodStatus::Scheduled->value, PeriodStatus::Open->value])
            ->where('ends_at', '>', now())->find(request()->integer('period')) : null;
        $this->form->fill(['kind' => $kind, 'period' => $period?->id]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)->components([
            Select::make('kind')
                ->helperText('Pilih jenis data sebelum mengunduh template XLSX.')
                ->hintIcon('heroicon-o-information-circle', 'Setiap jenis memiliki kolom dan validasi berbeda. Mengganti pilihan membatalkan pratinjau lama. Sistem memvalidasi isi sebelum konfirmasi; unggahan saja belum menyimpan data.')->label('Data yang Diimpor')->required()->options(static::types())->searchable()->live()->afterStateUpdated(fn () => $this->resetPreview()),
            Select::make('period')
                ->helperText('Pilih periode tujuan impor penugasan.')
                ->hintIcon('heroicon-o-information-circle', 'Hanya untuk impor penugasan. Periode harus terjadwal/terbuka dan belum berakhir. Akun, peserta, kategori, hubungan, kuota dan instrumen harus cocok dengan periode. Kolom alasan_pengecualian opsional hanya untuk Administrator Sistem jika kebijakan mengizinkan; penugasan yang sudah ada dan identik tidak dibuat ulang.')->label('Periode')->required()->searchable()->live()->afterStateUpdated(fn () => $this->resetPreview())->visible(fn (Get $get): bool => $get('kind') === 'assignments')
                ->options(fn (): array => AssessmentPeriod::whereIn('status', [PeriodStatus::Scheduled->value, PeriodStatus::Open->value])
                    ->where('ends_at', '>', now())->pluck('name', 'id')->all()),
            FileUpload::make('file')
                ->helperText('Unggah template XLSX yang sesuai, maksimal 5 MB.')
                ->hintIcon('heroicon-o-information-circle', 'Sistem membaca sheet pertama, maksimal 1.000 baris data, dengan header yang sesuai. Pertahankan nomor pegawai sebagai teks jika mengandung nol di depan. Hindari formula. Pratinjau dan konfirmasi diperlukan sebelum perubahan disimpan.')->label('Berkas XLSX')->storeFiles(false)->required()->maxSize(5120)
                ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->columnSpanFull()
                ->afterStateUpdated(fn () => $this->resetPreview()),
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
        $rows = $workbook->read($file->getRealPath(), $isAssignment ? [...AssignmentSpreadsheet::HEADERS, ...AssignmentSpreadsheet::OPTIONAL_HEADERS] : $master->importHeaders($kind), $isAssignment ? AssignmentSpreadsheet::OPTIONAL_HEADERS : $master->optionalHeaders($kind));
        $plan = $isAssignment ? $assignment->preview($actor, $periodId, $rows) : $master->preview($actor, $kind, $rows);
        $this->previewToken = (string) Str::uuid();
        Cache::put($this->key(), Crypt::encryptString(json_encode(['kind' => $kind, 'period' => $periodId, 'rows' => $rows], JSON_THROW_ON_ERROR)), now()->addMinutes(15));
        $this->previewCount = count($plan);
        $this->previewKind = $kind;
        $this->previewRows = array_map(
            fn (array $item): array => $isAssignment ? [
                $item['username'], $item['employee'], $item['category'], $item['existing'] ? 'Sudah Ada' : ($item['exception_reason'] !== null ? 'Pengecualian' : 'Baru'),
            ] : [
                $item['key'], $item['label'], 'Baris '.$item['row'], $item['operation'],
            ],
            array_slice($plan, 0, 25),
        );
        $this->resetTable();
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
        $this->resetTable();
        $this->form->fill();
        Notification::make()->success()->title("{$count} baris diterapkan")->send();
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table->heading('Pratinjau Impor')
            ->description(fn (): string => count($this->previewRows).' dari '.$this->previewCount.' baris ditampilkan. Konfirmasi menerapkan semua baris yang telah divalidasi.')
            ->records(function (): array {
                abort_unless(static::canAccess(), 403);
                abort_if($this->previewKind !== null && ! array_key_exists($this->previewKind, static::types()), 403);

                return collect($this->previewRows)->mapWithKeys(fn (array $row, int $index): array => [$index + 1 => [
                    'key' => $row[0], 'label' => $row[1], 'detail' => $row[2], 'operation' => $row[3],
                ]])->all();
            })
            ->columns([
                TextColumn::make('key')->label(fn (): string => $this->previewKind === 'assignments' ? 'Akun Penilai' : 'Kode / Identitas')->wrap(),
                TextColumn::make('label')->label(fn (): string => $this->previewKind === 'assignments' ? 'Pegawai' : 'Nama')->wrap(),
                TextColumn::make('detail')->label(fn (): string => $this->previewKind === 'assignments' ? 'Kategori' : 'Baris'),
                TextColumn::make('operation')->label('Operasi')->badge()->color(fn (string $state): string => match ($state) {
                    'Buat', 'Baru' => 'success',
                    'Perbarui', 'Pengecualian' => 'warning',
                    default => 'gray',
                }),
            ])
            ->headerActions([
                Action::make('confirmImport')->label('Konfirmasi Impor')->icon('heroicon-o-check-circle')
                    ->visible(fn (): bool => $this->previewToken !== null)
                    ->requiresConfirmation()->modalDescription('Terapkan seluruh baris yang telah divalidasi?')
                    ->action(fn () => $this->applyImport(app(MasterSpreadsheet::class), app(AssignmentSpreadsheet::class))),
            ])
            ->paginated(false)->emptyStateHeading('Belum ada pratinjau impor');
    }

    public static function types(): array
    {
        $master = app(MasterSpreadsheet::class);
        $types = array_filter(MasterSpreadsheet::TYPES, fn (string $type): bool => Gate::allows('create', $master->model($type)), ARRAY_FILTER_USE_KEY);
        if (Gate::allows('create', AssessmentAssignment::class)) {
            $types['assignments'] = 'Atur Penugasan Penilai';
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
        $this->previewKind = null;
        $this->flushCachedTableRecords();
    }
}
