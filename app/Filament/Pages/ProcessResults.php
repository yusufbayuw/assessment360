<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
use App\Enums\PublicationApprovalPolicy;
use App\Enums\ResultValidity;
use App\Filament\Support\ReadOnlyPresentation;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Services\Assessment\ResultCorrection;
use App\Services\Assessment\ResultPublication;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;

class ProcessResults extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Pengolahan Hasil';

    protected static string|\UnitEnum|null $navigationGroup = 'Hasil dan Evaluasi';

    protected static ?int $navigationSort = 310;

    protected string $view = 'filament.pages.operations-table';

    private const array PERIOD_STATUSES = [
        PeriodStatus::Closed, PeriodStatus::Processing, PeriodStatus::Finalized,
        PeriodStatus::Published, PeriodStatus::Archived,
    ];

    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    public static function hasPeriodContext(?AssessmentPeriod $period): bool
    {
        return $period !== null && in_array($period->status, self::PERIOD_STATUSES, true);
    }

    public static function urlForPeriod(?AssessmentPeriod $period): string
    {
        return static::getUrl(static::hasPeriodContext($period)
            ? ['filters' => ['id' => ['value' => $period->id]]]
            : []);
    }

    private static function periodStatuses(): array
    {
        return array_map(fn (PeriodStatus $status): string => $status->value, self::PERIOD_STATUSES);
    }

    public static function canAccess(): bool
    {
        return ApplicationSetting::enabled('results') && (Auth::guard('web')->user()?->hasPermission('results.process') || Auth::guard('web')->user()?->hasPermission('publication'));
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table->stackedOnMobile()->query(AssessmentPeriod::query()->with(['processedBy', 'publishedBy', 'approvalSubmittedBy', 'replacementPeriod'])->whereIn('status', self::periodStatuses()))->heading('Periode Siap Diproses atau Dipublikasikan')->columns([
            TextColumn::make('name')->label('Periode')->searchable()->sortable()->wrap(),
            TextColumn::make('status')->label('Status')->badge()->sortable()->formatStateUsing(fn (PeriodStatus $state, AssessmentPeriod $record): string => $state === PeriodStatus::Finalized && $record->publication_policy === PublicationApprovalPolicy::MakerChecker ? ($record->approval_return_reason !== null ? 'Perlu klarifikasi' : 'Menunggu pemeriksa') : $state->label())
                ->color(fn (PeriodStatus $state): string => match ($state) {
                    PeriodStatus::Published => 'success',
                    PeriodStatus::Finalized => 'info',
                    PeriodStatus::Processing => 'warning',
                    default => 'gray',
                }),
            TextColumn::make('result_validity')->label('Validitas hasil')->badge()->formatStateUsing(fn (ResultValidity $state): string => $state->label())
                ->color(fn (ResultValidity $state): string => $state === ResultValidity::Normal ? 'gray' : 'warning')
                ->description(fn (AssessmentPeriod $record): ?string => $record->replacementPeriod?->name),
            TextColumn::make('publication_policy')->label('Persetujuan')->formatStateUsing(fn (PublicationApprovalPolicy $state): string => $state->label())->wrap(),
            TextColumn::make('processedBy.name')->label('Pemroses')->placeholder('—')->wrap(),
            TextColumn::make('publishedBy.name')->label('Pemeriksa')->placeholder('—')->wrap(),
            TextColumn::make('ends_at')->label('Tenggat')->dateTime(timezone: ApplicationSetting::current()->timezone)->sortable(),
        ])->filters([
            SelectFilter::make('id')->label('Periode')->searchable()
                ->options(fn (): array => AssessmentPeriod::whereIn('status', self::periodStatuses())->orderBy('name')->pluck('name', 'id')->all()),
            SelectFilter::make('status')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring periode berdasarkan tahap hasil.')->hintIcon('heroicon-o-information-circle', 'Menampilkan tahap tertutup, proses, final atau publikasi. Memilih filter tidak menghitung hasil dan tidak menyetujui publikasi.'))->label('Status')->options(collect([PeriodStatus::Closed, PeriodStatus::Processing, PeriodStatus::Finalized, PeriodStatus::Published, PeriodStatus::Archived])->mapWithKeys(fn (PeriodStatus $status): array => [$status->value => $status->label()])->all()),
        ])->recordActions([
            Action::make('readiness')->label('Periksa Kecukupan')->color('gray')
                ->visible(fn (): bool => AssessmentReadiness::canAccess())
                ->url(fn (AssessmentPeriod $record): string => AssessmentReadiness::getUrl(['period' => $record->id])),
            Action::make('process')->label('Proses Hasil')->requiresConfirmation()
                ->visible(fn (AssessmentPeriod $record): bool => $record->status === PeriodStatus::Closed)
                ->authorize(fn (AssessmentPeriod $record): bool => Gate::allows('process', [AggregateResult::class, $record]))
                ->action(function (AssessmentPeriod $record, ResultPublication $publication): void {
                    $publication->process(Auth::guard('web')->user(), $record->id);
                    Notification::make()->success()->title('Hasil difinalisasi')->send();
                }),
            Action::make('publish')->label(fn (AssessmentPeriod $record): string => Gate::allows('publish', [AggregateResult::class, $record]) && $record->approval_return_reason === null ? 'Setujui Publikasi' : 'Tinjau Publikasi')->requiresConfirmation()
                ->modalDescription('Hasil yang dipublikasikan akan menjadi snapshot tetap. Tinjau ringkasan sebelum menyetujui.')
                ->schema(fn (AssessmentPeriod $record): array => ReadOnlyPresentation::publication($record, app(ResultPublication::class)->publicationSummary(Auth::guard('web')->user(), $record->id), Gate::allows('publish', [AggregateResult::class, $record])))
                ->modalSubmitActionLabel('Publikasikan')
                ->modalSubmitAction(fn (Action $action, AssessmentPeriod $record): Action => $action->disabled(! Gate::allows('publish', [AggregateResult::class, $record]) || $record->approval_return_reason !== null || ($record->publish_not_before?->isFuture() ?? false)))
                ->visible(fn (AssessmentPeriod $record): bool => $record->status === PeriodStatus::Finalized && $record->result_validity === ResultValidity::Normal)
                ->authorize(fn (AssessmentPeriod $record): bool => Gate::allows('reviewPublication', [AggregateResult::class, $record]))
                ->action(function (AssessmentPeriod $record, ResultPublication $publication): void {
                    $publication->publish(Auth::guard('web')->user(), $record->id);
                    Notification::make()->success()->title('Hasil dipublikasikan')->send();
                }),
            Action::make('returnForClarification')->label('Minta Klarifikasi')->color('warning')
                ->visible(fn (AssessmentPeriod $record): bool => $record->status === PeriodStatus::Finalized && $record->result_validity === ResultValidity::Normal && $record->publication_policy === PublicationApprovalPolicy::MakerChecker && $record->approval_return_reason === null)
                ->authorize(fn (AssessmentPeriod $record): bool => Gate::allows('publish', [AggregateResult::class, $record]))
                ->modalDescription('Publikasi ditahan sampai hasil diajukan kembali. Snapshot hasil tetap terkunci.')
                ->schema([Textarea::make('reason')->label('Alasan')->required()->maxLength(500)->helperText('Jangan cantumkan identitas penilai atau isi jawaban.')])
                ->action(function (AssessmentPeriod $record, array $data, ResultPublication $publication): void {
                    $publication->returnForClarification(Auth::guard('web')->user(), $record->id, $data['reason']);
                    Notification::make()->success()->title('Publikasi ditahan untuk klarifikasi')->send();
                }),
            Action::make('resubmit')->label('Ajukan Kembali')
                ->visible(fn (AssessmentPeriod $record): bool => $record->status === PeriodStatus::Finalized && $record->result_validity === ResultValidity::Normal && $record->publication_policy === PublicationApprovalPolicy::MakerChecker && $record->approval_return_reason !== null)
                ->authorize(fn (AssessmentPeriod $record): bool => Gate::allows('process', [AggregateResult::class, $record]))
                ->modalDescription(fn (AssessmentPeriod $record): string => 'Alasan klarifikasi: '.$record->approval_return_reason.'. Pengajuan ulang tidak menghitung kembali atau mengubah snapshot.')
                ->schema([Textarea::make('reason')->label('Tanggapan klarifikasi')->required()->maxLength(500)->helperText('Jangan cantumkan identitas penilai atau isi jawaban.')])
                ->action(function (AssessmentPeriod $record, array $data, ResultPublication $publication): void {
                    $publication->resubmit(Auth::guard('web')->user(), $record->id, $data['reason']);
                    Notification::make()->success()->title('Hasil diajukan kembali')->send();
                }),
            ActionGroup::make([
                Action::make('requestCorrection')->label('Tahan hasil untuk peninjauan')->color('warning')
                    ->visible(fn (AssessmentPeriod $record): bool => ResultCorrection::canRequest(Auth::guard('web')->user(), $record))
                    ->authorize(fn (AssessmentPeriod $record): bool => ResultCorrection::canRequest(Auth::guard('web')->user(), $record))
                    ->modalDescription('Skor tidak dapat dipublikasikan atau digunakan pada laporan resmi; ekspor yang terkait kedaluwarsa. Snapshot dan konfirmasi terdahulu tetap tersimpan. Pemeriksa lain diperlukan.')
                    ->schema([self::correctionReason()])
                    ->action(function (AssessmentPeriod $record, array $data, ResultCorrection $correction): void {
                        $correction->request(Auth::guard('web')->user(), $record->id, $data['reason']);
                        Notification::make()->success()->title('Hasil ditahan')->send();
                    }),
                Action::make('restoreCorrection')->label('Pulihkan status hasil')
                    ->visible(fn (AssessmentPeriod $record): bool => $record->result_validity === ResultValidity::Review)
                    ->authorize(fn (AssessmentPeriod $record): bool => ResultCorrection::canDecide(Auth::guard('web')->user(), $record))
                    ->modalDescription('Hasil kembali mengikuti status publikasi semula. Ekspor yang sudah kedaluwarsa tidak dipulihkan.')
                    ->schema([self::correctionReason()])
                    ->action(function (AssessmentPeriod $record, array $data, ResultCorrection $correction): void {
                        $correction->restore(Auth::guard('web')->user(), $record->id, $data['reason']);
                        Notification::make()->success()->title('Status hasil dipulihkan')->send();
                    }),
                Action::make('approveCorrection')->label('Tetapkan draf pengganti')->color('warning')
                    ->visible(fn (AssessmentPeriod $record): bool => $record->result_validity === ResultValidity::Review)
                    ->authorize(fn (AssessmentPeriod $record): bool => ResultCorrection::canDecide(Auth::guard('web')->user(), $record))
                    ->modalDescription('Gunakan Duplikasi Periode dari periode asal. Pengganti harus memiliki peserta dan unit yang sama; hasil asal tetap ditahan hingga pengganti dipublikasikan oleh pemeriksa berwenang.')
                    ->schema(fn (AssessmentPeriod $record): array => [
                        Select::make('replacement_id')->label('Draf pengganti')->searchable()->required()
                            ->options(fn (): array => AssessmentPeriod::where('status', PeriodStatus::Draft->value)
                                ->whereNotIn('id', AssessmentPeriod::whereNotNull('replacement_period_id')->select('replacement_period_id'))
                                ->whereIn('id', AuditEntry::where('event', 'period.duplicated')->where('subject_type', 'AssessmentPeriod')->where('context->source_period_id', $record->id)->select('subject_id'))
                                ->orderBy('name')->pluck('name', 'id')->all()),
                        self::correctionReason(),
                    ])
                    ->action(function (AssessmentPeriod $record, array $data, ResultCorrection $correction): void {
                        $correction->approve(Auth::guard('web')->user(), $record->id, (int) $data['replacement_id'], $data['reason']);
                        Notification::make()->success()->title('Draf pengganti ditetapkan')->send();
                    }),
                Action::make('unlinkCorrection')->label('Lepas draf pengganti')
                    ->visible(fn (AssessmentPeriod $record): bool => $record->result_validity === ResultValidity::ReplacementPending && $record->replacementPeriod?->status === PeriodStatus::Draft)
                    ->authorize(fn (AssessmentPeriod $record): bool => ResultCorrection::canDecide(Auth::guard('web')->user(), $record))
                    ->modalDescription('Hasil asal tetap ditahan. Draf dipertahankan sebagai periode terpisah.')
                    ->schema([self::correctionReason()])
                    ->action(function (AssessmentPeriod $record, array $data, ResultCorrection $correction): void {
                        $correction->unlink(Auth::guard('web')->user(), $record->id, $data['reason']);
                        Notification::make()->success()->title('Draf dilepas; hasil tetap ditahan')->send();
                    }),
                Action::make('correctionHistory')->label('Riwayat koreksi')
                    ->visible(fn (AssessmentPeriod $record): bool => $record->result_validity !== ResultValidity::Normal || AuditEntry::where('subject_type', 'AssessmentPeriod')->where('subject_id', $record->id)->where('event', 'like', 'correction.%')->exists())
                    ->authorize(fn (): bool => static::canAccess())
                    ->schema(fn (AssessmentPeriod $record): array => [
                        TextEntry::make('validity')->label('Validitas')->state($record->result_validity->label()),
                        TextEntry::make('replacement')->label('Periode pengganti')->state($record->replacementPeriod?->name)->placeholder('Belum ditetapkan'),
                        TextEntry::make('events')->label('Riwayat administratif')->state(AuditEntry::where('subject_type', 'AssessmentPeriod')->where('subject_id', $record->id)->where('event', 'like', 'correction.%')->latest('id')->limit(20)->get()->map(fn (AuditEntry $entry): string => $entry->created_at->format('d/m/Y H:i').' · '.$entry->event.' · '.($entry->context['reason'] ?? 'Pengganti dipublikasikan'))->all())->listWithLineBreaks(),
                    ])->modalSubmitAction(false)->modalCancelActionLabel('Tutup'),
            ])->label('Koreksi hasil')->icon('heroicon-o-ellipsis-horizontal')->button()->color('gray'),
        ])->defaultSort('ends_at', 'desc')->emptyStateHeading('Belum ada periode siap diolah');
    }

    private static function correctionReason(): Textarea
    {
        return Textarea::make('reason')->label('Alasan administratif')->required()->maxLength(500)->helperText('Jelaskan alasan tanpa identitas penilai, isi jawaban, atau informasi sensitif.');
    }
}
