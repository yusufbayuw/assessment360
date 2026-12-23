<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\InstrumentVersion;
use App\Models\ReportExport;
use App\Services\Assessment\ReportCatalog;
use App\Services\Assessment\ReportDelivery;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ReportFiles extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Ekspor dan Unduhan';

    protected static string|\UnitEnum|null $navigationGroup = 'Hasil dan Evaluasi';

    protected static ?int $navigationSort = 350;

    protected string $view = 'filament.pages.report-files';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return static::types() !== [];
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $type = request()->query('type');
        $type = is_string($type) && array_key_exists($type, static::types()) ? $type : null;
        $period = in_array($type, ReportCatalog::PERIOD_TYPES, true)
            ? AssessmentPeriod::visibleTo(Auth::guard('web')->user())->when(in_array($type, ['unit', 'period', 'aggregates'], true),
                fn ($query) => $query->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value]),
                fn ($query) => $query->where('status', '!=', PeriodStatus::Draft->value))->find(request()->integer('period'))
            : null;
        $result = $type === 'individual' ? AggregateResult::published()->visibleTo(Auth::guard('web')->user())->find(request()->integer('result')) : null;
        if ($result !== null) {
            Gate::authorize('view', $result);
        }
        $format = request()->query('format');
        $this->form->fill([
            'format' => is_string($format) && in_array($format, ['pdf', 'xlsx'], true) ? $format : 'xlsx',
            'type' => $type, 'period_id' => $period?->id, 'result_id' => $result?->id,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)->components([
            Select::make('type')
                ->helperText('Pilih dokumen yang akan dihasilkan.')
                ->hintIcon('heroicon-o-information-circle', 'Jenis menentukan isi dan pilihan periode, hasil individu atau versi instrumen. Opsi mengikuti hak akses role. Laporan hasil hanya memuat snapshot yang sudah dipublikasikan; ekspor operasional berbeda dari hasil penilaian.')->label('Jenis Dokumen')->options(static::types())->required()->searchable()->preload()->live(),
            Select::make('format')
                ->helperText('Pilih PDF untuk dibaca atau XLSX untuk diolah.')
                ->hintIcon('heroicon-o-information-circle', 'PDF dibatasi maksimal 1.500 baris; gunakan XLSX untuk data besar. Sistem membuat file melalui antrean, hanya pemohon dapat mengunduh selama masih memiliki akses dan file belum kedaluwarsa.')->label('Format')->options(['xlsx' => 'Excel (XLSX)', 'pdf' => 'PDF'])->required(),
            Select::make('period_id')
                ->helperText('Pilih periode yang sesuai dengan jenis dokumen.')
                ->hintIcon('heroicon-o-information-circle', 'Untuk rekap hasil individu agregat, unit atau periode, hanya periode terpublikasi/terarsip yang tersedia. Ekspor monitoring, mapping dan akun memakai periode nondraf sesuai hak akses. Tidak mengubah periode.')->label('Periode')->searchable()->required()
                ->visible(fn (Get $get): bool => in_array($get('type'), ReportCatalog::PERIOD_TYPES, true))
                ->options(function (Get $get): array {
                    $type = $get('type');
                    if (! in_array($type, array_keys(static::types()), true) || ! in_array($type, ReportCatalog::PERIOD_TYPES, true)) {
                        return [];
                    }

                    return AssessmentPeriod::visibleTo(Auth::guard('web')->user())
                        ->when(in_array($type, ['unit', 'period', 'aggregates'], true),
                            fn ($query) => $query->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value]),
                            fn ($query) => $query->where('status', '!=', PeriodStatus::Draft->value))
                        ->latest('starts_at')->pluck('name', 'id')->all();
                }),
            Select::make('result_id')
                ->helperText('Cari hasil individu berdasarkan nama pegawai.')
                ->hintIcon('heroicon-o-information-circle', 'Pilih hasil pegawai pada periode terpublikasi atau terarsip. Identitas menggunakan snapshot periode dan hasil tidak dapat diubah dari ekspor. Isi jawaban pribadi penilai tidak disertakan.')->label('Hasil Individu')->searchable()->required()->visible(fn (Get $get): bool => $get('type') === 'individual')
                ->getSearchResultsUsing(fn (string $search): array => $this->resultLabels(AggregateResult::published()->visibleTo(Auth::guard('web')->user())->whereHas('participant', fn ($query) => $query->where('identity_snapshot->name', 'like', '%'.$search.'%'))->orderByDesc('id')->limit(50)->with(['period', 'participant'])->get()))
                ->getOptionLabelUsing(fn ($value): ?string => $this->resultLabels(AggregateResult::published()->visibleTo(Auth::guard('web')->user())->whereKey($value)->with(['period', 'participant'])->get())[$value] ?? null),
            Select::make('version_id')
                ->helperText('Pilih versi instrumen yang ingin diekspor.')
                ->hintIcon('heroicon-o-information-circle', 'Ekspor struktur instrumen sesuai versi terpilih. Tidak membuat versi baru atau mengubah instrumen. Pilihan hanya tersedia jika pengguna berhak membaca instrumen.')->label('Versi Instrumen')->searchable()->required()->visible(fn (Get $get): bool => $get('type') === 'instrument')
                ->options(function (): array {
                    if (! Gate::allows('viewAny', InstrumentVersion::class)) {
                        return [];
                    }

                    return InstrumentVersion::with('instrumentTemplate')->orderByDesc('id')->get()
                        ->mapWithKeys(fn (InstrumentVersion $version): array => [$version->id => $version->instrumentTemplate->name.' v'.$version->version])->all();
                }),
        ]);
    }

    public function requestExport(ReportDelivery $delivery): void
    {
        abort_unless(static::canAccess(), 403);
        $data = $this->form->getState();
        $delivery->request(Auth::guard('web')->user(), $data['type'], $data['format'], $data);
        $this->resetTable();
        Notification::make()->success()->title('Ekspor masuk antrean')->send();
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table->stackedOnMobile()->query(ReportExport::where('requested_by', Auth::guard('web')->id())->whereIn('type', array_keys(static::types())))
            ->heading('Riwayat Dokumen Anda')->poll('30s')->columns([
                TextColumn::make('type')->label('Dokumen')->sortable()->formatStateUsing(fn (string $state): string => ReportCatalog::LABELS[$state]),
                TextColumn::make('format')->label('Format')->badge()->color('gray')->sortable()->formatStateUsing(fn (string $state): string => strtoupper($state)),
                TextColumn::make('status')->label('Status')->badge()->formatStateUsing(fn (string $state, ReportExport $record): string => match (true) {
                    ! Gate::allows('view', $record) => 'Akses berubah — buat ekspor baru',
                    $record->expires_at <= now() => 'Kedaluwarsa',
                    $state === 'ready' => 'Siap',
                    $record->failure_code === 'pdf_size' => 'Terlalu besar untuk PDF. Gunakan XLSX.',
                    $state === 'failed' => 'Gagal',
                    $record->isDelayed() => 'Antrean lebih dari '.ReportExport::DELAY_WARNING_MINUTES.' menit',
                    default => 'Dalam antrean',
                })->color(fn (string $state, ReportExport $record): string => match (true) {
                    ! Gate::allows('view', $record), $record->expires_at <= now() => 'gray',
                    $state === 'ready' => 'success',
                    $state === 'failed' => 'danger',
                    default => 'warning',
                })->tooltip(fn (ReportExport $record): ?string => $record->isDelayed() ? 'Dokumen belum selesai. Jika terus tertunda, hubungi administrator. Jangan membuat permintaan berulang.' : null),
                TextColumn::make('expires_at')->label('Batas Unduhan')->sortable()->dateTime(timezone: ApplicationSetting::current()->timezone),
            ])->filters([
                SelectFilter::make('type')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring riwayat berdasarkan jenis dokumen.')->hintIcon('heroicon-o-information-circle', 'Hanya riwayat ekspor yang sesuai jenis terpilih dan hak akses pemohon. Tidak membuat ekspor baru.'))->label('Jenis Dokumen')->options(fn (): array => static::types()),
                SelectFilter::make('format')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring riwayat PDF atau Excel.')->hintIcon('heroicon-o-information-circle', 'Menampilkan file dengan format tersebut. Tidak mengonversi atau memperbarui file lama.'))->label('Format')->options(['xlsx' => 'Excel', 'pdf' => 'PDF']),
            ])->recordActions([
                Action::make('repeat')->label(fn (ReportExport $record): string => $record->failure_code === 'pdf_size' ? 'Buat Excel' : 'Buat Ulang')
                    ->icon('heroicon-o-arrow-path')->visible(fn (ReportExport $record): bool => in_array($record->status, ['failed', 'expired'], true) || $record->expires_at <= now())
                    ->authorize(fn (ReportExport $record): bool => Gate::allows('view', $record))
                    ->requiresConfirmation()->modalDescription('Buat dokumen baru dengan pilihan yang sama. PDF terlalu besar akan dibuat sebagai Excel. Dokumen lama tidak diubah.')
                    ->action(function (ReportExport $record, ReportDelivery $delivery): void {
                        $delivery->repeat(Auth::guard('web')->user(), $record);
                        $this->resetTable();
                        Notification::make()->success()->title('Dokumen baru masuk antrean')->send();
                    }),
                Action::make('download')->label('Unduh')->visible(fn (ReportExport $record): bool => $record->ready())
                    ->authorize(fn (ReportExport $record): bool => Gate::allows('view', $record))
                    ->url(fn (ReportExport $record): string => route('admin.report-download', $record)),
            ])->defaultSort('created_at', 'desc')->emptyStateHeading('Belum ada dokumen yang diminta');
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        return ['hasDelayedExports' => ReportExport::where('requested_by', Auth::guard('web')->id())
            ->whereIn('type', array_keys(static::types()))->delayed()->exists()];
    }

    private static function types(): array
    {
        $actor = Auth::guard('web')->user();
        if ($actor === null) {
            return [];
        }

        return array_filter(ReportCatalog::LABELS, fn (string $type): bool => app(ReportCatalog::class)->available($actor, $type), ARRAY_FILTER_USE_KEY);
    }

    private function resultLabels(iterable $results): array
    {
        abort_unless(app(ReportCatalog::class)->available(Auth::guard('web')->user(), 'individual'), 403);
        $options = [];
        foreach ($results as $result) {
            $options[$result->id] = $result->participant->identity_snapshot['name'].' · '.$result->period->name;
        }

        return $options;
    }
}
