<?php

namespace App\Filament\Resources;

use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Pages\ManageAssignments;
use App\Filament\Pages\MapReviewers;
use App\Filament\Resources\Pages\ListReviewerAccounts;
use App\Models\ApplicationSetting;
use App\Models\ReviewerAccount;
use App\Services\Assessment\AdministrativeMasterData;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerLetterSecrets;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ReviewerAccountResource extends Resource
{
    protected static ?string $model = ReviewerAccount::class;

    protected static ?string $modelLabel = 'Akun Penilai';

    protected static ?string $navigationLabel = 'Akun Penilai';

    protected static string|\UnitEnum|null $navigationGroup = 'Pelaksanaan';

    protected static ?int $navigationSort = 220;

    public static function table(Table $table): Table
    {
        return $table->stackedOnMobile()->modifyQueryUsing(fn ($query) => $query->with('period')->withCount(['assignments', 'assignments as remaining_count' => fn (Builder $query): Builder => $query->where('status', '!=', AssignmentStatus::Completed->value)])
            ->addSelect(['credential_copy_present' => DB::table('reviewer_letter_secrets')->selectRaw('1')->whereColumn('reviewer_account_id', 'reviewer_accounts.id')])
            ->when(Auth::guard('web')->user()?->hasPermission('recipients') ?? false, fn ($query) => $query->with('recipient.employee')))
            ->columns([
                TextColumn::make('username')->label('Nama Pengguna')->searchable()->sortable()->wrap(),
                TextColumn::make('access')->label('Akses')->badge()
                    ->state(fn (ReviewerAccount $record): string => $record->revoked_at !== null ? 'Dicabut' : ($record->period->status === PeriodStatus::Draft ? 'Periode draf' : ($record->usable() ? 'Aktif' : 'Kedaluwarsa')))
                    ->color(fn (string $state): string => match ($state) {
                        'Aktif' => 'success',
                        'Dicabut' => 'danger',
                        default => 'gray',
                    })
                    ->description(fn (ReviewerAccount $record): string => 'Kredensial: '.self::credentialStatus($record)),
                TextColumn::make('assignments_count')->label('Penugasan')->sortable()
                    ->formatStateUsing(fn (ReviewerAccount $record): string => ($record->assignments_count - $record->remaining_count).' / '.$record->assignments_count.' selesai'),
                TextColumn::make('expires_at')->label('Batas Akses')
                    ->state(fn (ReviewerAccount $record) => $record->expires_at?->min($record->period->ends_at) ?? $record->period->ends_at)
                    ->dateTime(timezone: ApplicationSetting::current()->timezone),
                TextColumn::make('period.name')->label('Periode')->searchable()->sortable()->wrap(),
                TextColumn::make('recipient_display')->label('Penerima')->visibleFrom('md')->wrap()
                    ->visible(fn (): bool => Auth::guard('web')->user()?->hasPermission('recipients') ?? false)
                    ->state(fn (ReviewerAccount $record): ?string => Auth::guard('web')->user()->hasPermission('recipients') ? $record->recipient?->displayName() : null)
                    // The external name is encrypted; do not try to search ciphertext or expose it.
                    ->searchable(query: fn (Builder $query, string $search): Builder => Auth::guard('web')->user()?->hasPermission('recipients')
                        ? $query->whereHas('recipient.employee', fn (Builder $employee): Builder => $employee->where(fn (Builder $person): Builder => $person
                            ->where('full_name', 'like', '%'.$search.'%')->orWhere('employee_number', 'like', '%'.$search.'%')))
                        : $query->whereRaw('1 = 0')),
            ])->filters([
                SelectFilter::make('assessment_period_id')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring akun berdasarkan periode.')->hintIcon('heroicon-o-information-circle', 'Akun penilai berlaku pada periode asalnya. Filter hanya membatasi daftar; tidak memindahkan akun.'))->label('Periode')->relationship('period', 'name')->searchable()->preload(),
                SelectFilter::make('completion')->modifyFormFieldUsing(fn ($field) => $field->helperText('Tampilkan akun yang masih mempunyai tugas tertunda.')->hintIcon('heroicon-o-information-circle', 'Menghitung penugasan yang belum selesai. Akun dapat tetap muncul meskipun aksesnya dicabut atau kedaluwarsa; periksa status akses sebelum tindak lanjut.'))->label('Tindak Lanjut')->options(['incomplete' => 'Ada penugasan belum selesai'])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(($data['value'] ?? null) === 'incomplete',
                        fn (Builder $accounts): Builder => $accounts->whereHas('assignments', fn (Builder $assignments): Builder => $assignments->where('status', '!=', AssignmentStatus::Completed->value)))),
                SelectFilter::make('credential_status')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring kondisi kredensial untuk tindak lanjut.')->hintIcon('heroicon-o-information-circle', 'Status kredensial mengikuti ketersediaan salinan dan kondisi akses akun. Filter tidak mereset password atau memulihkan akses.'))->label('Status Kredensial')->options([
                    'ready' => 'Tersedia', 'missing' => 'Perlu reset', 'inactive' => 'Tidak aktif',
                ])->query(function (Builder $query, array $data): Builder {
                    $status = $data['value'] ?? null;
                    if ($status === 'inactive') {
                        return $query->where(fn (Builder $account): Builder => $account->whereNotNull('revoked_at')
                            ->orWhere('expires_at', '<=', now())
                            ->orWhereHas('period', fn (Builder $period): Builder => $period->whereNotIn('status', [PeriodStatus::Scheduled->value, PeriodStatus::Open->value])->orWhere('ends_at', '<=', now())));
                    }
                    if (! in_array($status, ['ready', 'missing'], true)) {
                        return $query;
                    }
                    $query->whereNull('revoked_at')->where(fn (Builder $account): Builder => $account->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                        ->whereHas('period', fn (Builder $period): Builder => $period->whereIn('status', [PeriodStatus::Scheduled->value, PeriodStatus::Open->value])->where('ends_at', '>', now()));
                    $copy = DB::table('reviewer_letter_secrets')->selectRaw('1')->whereColumn('reviewer_account_id', 'reviewer_accounts.id');

                    return $status === 'ready' ? $query->whereExists($copy) : $query->whereNotExists($copy);
                }),
            ])->recordActions([
                Action::make('credentials')->label('Kredensial')->icon('heroicon-o-key')->authorize('print')
                    ->url(fn (ReviewerAccount $record): string => IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => [$record->id]])),
                Action::make('map')->label('Atur Penugasan Penilai')->icon('heroicon-o-user-group')
                    ->visible(fn (ReviewerAccount $record): bool => MapReviewers::canAccess() && app(ReviewerLetterSecrets::class)->eligible($record))
                    ->url(fn (ReviewerAccount $record): string => MapReviewers::getUrl(['period' => $record->assessment_period_id, 'reviewer' => $record->id])),
                ActionGroup::make([
                    Action::make('details')->label('Detail akun')->icon('heroicon-o-information-circle')->authorize('view')
                        ->modalHeading('Detail akun penilai')
                        ->schema(fn (ReviewerAccount $record): array => [
                            TextEntry::make('username')->label('Nama pengguna')->state($record->username),
                            TextEntry::make('period')->label('Periode')->state($record->period->name),
                            TextEntry::make('credential')->label('Kredensial')->state(self::credentialStatus($record)),
                            ...(Auth::guard('web')->user()?->hasPermission('recipients') ? [
                                TextEntry::make('recipient')->label('Penerima')->state($record->recipient?->displayName())->placeholder('Tidak ada penerima'),
                            ] : []),
                        ])->modalSubmitAction(false)->modalCancelActionLabel('Tutup'),
                    Action::make('manageAssignments')->label('Penugasan yang Sudah Dibuat')->icon('heroicon-o-clipboard-document-list')
                        ->visible(fn (): bool => ManageAssignments::canAccess())
                        ->url(fn (ReviewerAccount $record): string => ManageAssignments::getUrl(['period' => $record->assessment_period_id, 'reviewer' => $record->id])),
                    self::accessAction('extend'),
                    self::accessAction('restore'),
                    Action::make('reset')->label('Atur Ulang Kata Sandi')->authorize('update')
                        ->visible(fn (ReviewerAccount $record): bool => app(ReviewerLetterSecrets::class)->eligible($record))
                        ->url(fn (ReviewerAccount $record): string => IssueReviewerAccounts::getUrl(['account' => $record->id])),
                    Action::make('revoke')->label('Cabut Akses')->color('danger')->authorize('update')->requiresConfirmation()
                        ->visible(fn (ReviewerAccount $record): bool => $record->revoked_at === null)
                        ->action(fn (ReviewerAccount $record) => app(ReviewerCredentials::class)->revoke(Auth::guard('web')->user(), $record)),
                ])->label('Aksi akun')->button()->color('gray'),
            ])->maxSelectableRecords(100)->toolbarActions([
                BulkActionGroup::make([
                    self::bulkAccessAction('extend'),
                    self::bulkAccessAction('restore'),
                    BulkAction::make('resetSelected')->label('Reset Kata Sandi Massal')->icon('heroicon-o-arrow-path')->color('danger')
                        ->authorize(fn (): bool => Gate::allows('create', ReviewerAccount::class))
                        ->action(function (Collection $records, BulkAction $action): void {
                            $ids = $records->modelKeys();
                            sort($ids, SORT_NUMERIC);
                            app(ReviewerCredentials::class)->batchSelection(Auth::guard('web')->user(), $ids, 'reset');
                            $action->getLivewire()->redirect(IssueReviewerAccounts::getUrl(['operation' => 'reset', 'account_ids' => $ids]));
                        }),
                    BulkAction::make('printSelected')->label('Cetak Ulang Surat Massal')->icon('heroicon-o-printer')
                        ->authorize(fn (): bool => Gate::allows('create', ReviewerAccount::class))
                        ->action(function (Collection $records, BulkAction $action): void {
                            $ids = $records->modelKeys();
                            sort($ids, SORT_NUMERIC);
                            app(ReviewerCredentials::class)->batchSelection(Auth::guard('web')->user(), $ids, 'print');
                            $action->getLivewire()->redirect(IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => $ids]));
                        }),
                ])->label('Aksi Massal')->visible(fn (): bool => Gate::allows('create', ReviewerAccount::class)),
            ])->defaultSort('id', 'desc');
    }

    private static function credentialStatus(ReviewerAccount $record): string
    {
        return ! app(ReviewerLetterSecrets::class)->eligible($record) ? 'Tidak aktif'
            : ($record->credential_copy_present ? 'Tersedia' : 'Perlu reset');
    }

    private static function accessFields(): array
    {
        return [
            DateTimePicker::make('deadline')
                ->helperText('Kosongkan untuk mengikuti tenggat periode.')
                ->hintIcon('heroicon-o-information-circle', 'Batas baru harus setelah sekarang dan waktu mulai, serta tidak melebihi tenggat periode. Perpanjangan tidak boleh memperpendek akses dan tidak mengganti password. Pemulihan akun dicabut mengganti kredensial dan membatalkan sesi lama.')->label('Batas akses baru (kosong = tenggat periode)')
                ->timezone(ApplicationSetting::current()->timezone)->seconds(false),
            Select::make('reason')
                ->helperText('Catat alasan perubahan akses akun.')
                ->hintIcon('heroicon-o-information-circle', 'Alasan wajib dicatat untuk audit perpanjangan atau pemulihan. Hanya berlaku untuk akun dan periode yang memenuhi syarat; tidak mengubah jawaban yang telah terkirim.')->label('Alasan')->options(fn (): array => AdministrativeMasterData::options('access'))->required(),
        ];
    }

    private static function accessAction(string $mode): Action
    {
        return Action::make($mode.'Access')->label($mode === 'restore' ? 'Aktifkan Kembali' : 'Perpanjang Akses')
            ->icon($mode === 'restore' ? 'heroicon-o-arrow-path' : 'heroicon-o-calendar-days')
            ->authorize('update')
            ->visible(fn (ReviewerAccount $record): bool => ($record->revoked_at !== null) === ($mode === 'restore')
                && in_array($record->period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && $record->period->ends_at > now())
            ->schema(self::accessFields())
            ->modalDescription($mode === 'restore' ? 'Akun akan aktif dengan kata sandi baru. Sesi lama tidak berlaku. Penugasan dan jawaban terkirim tetap utuh.'
                : 'Perpanjangan tidak mengubah kata sandi, penugasan atau jawaban. Batas tidak boleh melebihi tenggat periode.')
            ->action(function (ReviewerAccount $record, array $data, Action $action) use ($mode): void {
                $deadline = filled($data['deadline'] ?? null) ? CarbonImmutable::parse($data['deadline'], 'UTC') : null;
                app(ReviewerCredentials::class)->changeAccess(Auth::guard('web')->user(), [$record->id], $mode, $deadline, $data['reason']);
                Notification::make()->success()->title('Akses akun diperbarui')->send();
                if ($mode === 'restore') {
                    $action->getLivewire()->redirect(IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => [$record->id]]));
                }
            });
    }

    private static function bulkAccessAction(string $mode): BulkAction
    {
        return BulkAction::make($mode.'AccessSelected')->label($mode === 'restore' ? 'Aktifkan Kembali Massal' : 'Perpanjang Akses Massal')
            ->authorize(fn (): bool => Gate::allows('create', ReviewerAccount::class))
            ->schema(self::accessFields())
            ->modalDescription($mode === 'restore' ? 'Pilih hanya akun dicabut dari satu periode. Setiap akun memperoleh password baru.' : 'Pilih akun dari satu periode. Tidak mengubah password.')
            ->action(function (Collection $records, array $data, BulkAction $action) use ($mode): void {
                $ids = $records->modelKeys();
                $deadline = filled($data['deadline'] ?? null) ? CarbonImmutable::parse($data['deadline'], 'UTC') : null;
                $count = app(ReviewerCredentials::class)->changeAccess(Auth::guard('web')->user(), $ids, $mode, $deadline, $data['reason']);
                Notification::make()->success()->title("{$count} akun diperbarui")->send();
                if ($mode === 'restore') {
                    $action->getLivewire()->redirect(IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => $ids]));
                }
            });
    }

    public static function getPages(): array
    {
        return ['index' => ListReviewerAccounts::route('/')];
    }
}
