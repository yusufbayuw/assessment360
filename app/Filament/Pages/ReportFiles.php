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
            ? AssessmentPeriod::query()->when(in_array($type, ['unit', 'period', 'aggregates'], true),
                fn ($query) => $query->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value]),
                fn ($query) => $query->where('status', '!=', PeriodStatus::Draft->value))->find(request()->integer('period'))
            : null;
        $result = $type === 'individual' ? AggregateResult::published()->find(request()->integer('result')) : null;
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
            Select::make('type')->label('Jenis Dokumen')->options(static::types())->required()->searchable()->preload()->live(),
            Select::make('format')->label('Format')->options(['xlsx' => 'Excel (XLSX)', 'pdf' => 'PDF'])->required(),
            Select::make('period_id')->label('Periode')->searchable()->required()
                ->visible(fn (Get $get): bool => in_array($get('type'), ReportCatalog::PERIOD_TYPES, true))
                ->options(function (Get $get): array {
                    $type = $get('type');
                    if (! in_array($type, array_keys(static::types()), true) || ! in_array($type, ReportCatalog::PERIOD_TYPES, true)) {
                        return [];
                    }

                    return AssessmentPeriod::query()
                        ->when(in_array($type, ['unit', 'period', 'aggregates'], true),
                            fn ($query) => $query->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value]),
                            fn ($query) => $query->where('status', '!=', PeriodStatus::Draft->value))
                        ->latest('starts_at')->pluck('name', 'id')->all();
                }),
            Select::make('result_id')->label('Hasil Individu')->searchable()->required()->visible(fn (Get $get): bool => $get('type') === 'individual')
                ->getSearchResultsUsing(fn (string $search): array => $this->resultLabels(AggregateResult::published()->whereHas('participant', fn ($query) => $query->where('identity_snapshot->name', 'like', '%'.$search.'%'))->orderByDesc('id')->limit(50)->with(['period', 'participant'])->get()))
                ->getOptionLabelUsing(fn ($value): ?string => $this->resultLabels(AggregateResult::published()->whereKey($value)->with(['period', 'participant'])->get())[$value] ?? null),
            Select::make('version_id')->label('Versi Instrumen')->searchable()->required()->visible(fn (Get $get): bool => $get('type') === 'instrument')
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
                    $record->expires_at <= now() => 'Kedaluwarsa',
                    $state === 'ready' => 'Siap',
                    $record->failure_code === 'pdf_size' => 'Terlalu besar untuk PDF. Gunakan XLSX.',
                    $state === 'failed' => 'Gagal',
                    $record->isDelayed() => 'Antrean lebih dari '.ReportExport::DELAY_WARNING_MINUTES.' menit',
                    default => 'Dalam antrean',
                })->color(fn (string $state, ReportExport $record): string => match (true) {
                    $record->expires_at <= now() => 'gray',
                    $state === 'ready' => 'success',
                    $state === 'failed' => 'danger',
                    default => 'warning',
                })->tooltip(fn (ReportExport $record): ?string => $record->isDelayed() ? 'Dokumen belum selesai. Jika terus tertunda, hubungi administrator. Jangan membuat permintaan berulang.' : null),
                TextColumn::make('expires_at')->label('Batas Unduhan')->sortable()->dateTime(timezone: ApplicationSetting::current()->timezone),
            ])->filters([
                SelectFilter::make('type')->label('Jenis Dokumen')->options(fn (): array => static::types()),
                SelectFilter::make('format')->label('Format')->options(['xlsx' => 'Excel', 'pdf' => 'PDF']),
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
        Gate::authorize('viewAny', AggregateResult::class);
        $options = [];
        foreach ($results as $result) {
            $options[$result->id] = $result->participant->identity_snapshot['name'].' · '.$result->period->name;
        }

        return $options;
    }
}
