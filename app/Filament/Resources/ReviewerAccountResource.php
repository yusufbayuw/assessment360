<?php

namespace App\Filament\Resources;

use App\Enums\PeriodStatus;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Pages\MapReviewers;
use App\Filament\Resources\Pages\ListReviewerAccounts;
use App\Models\ApplicationSetting;
use App\Models\ReviewerAccount;
use App\Services\Assessment\ReviewerCredentials;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ReviewerAccountResource extends Resource
{
    protected static ?string $model = ReviewerAccount::class;

    protected static ?string $modelLabel = 'Akun Penilai';

    protected static ?string $navigationLabel = 'Daftar Akun Penilai';

    protected static string|\UnitEnum|null $navigationGroup = 'Pelaksanaan';

    protected static ?int $navigationSort = 220;

    public static function table(Table $table): Table
    {
        return $table->stackedOnMobile()->modifyQueryUsing(fn ($query) => $query->with('period')->withCount('assignments')
            ->when(Auth::guard('web')->user()?->hasPermission('recipients') ?? false, fn ($query) => $query->with('recipient.employee')))
            ->columns([
                TextColumn::make('username')->label('Nama Pengguna')->searchable()->sortable(),
                TextColumn::make('period.name')->label('Periode')->searchable()->sortable(),
                TextColumn::make('assignments_count')->label('Penugasan')->sortable(),
                TextColumn::make('recipient_display')->label('Penerima')
                    ->visible(fn (): bool => Auth::guard('web')->user()?->hasPermission('recipients') ?? false)
                    ->state(fn (ReviewerAccount $record): ?string => Auth::guard('web')->user()->hasPermission('recipients') ? $record->recipient?->displayName() : null),
                TextColumn::make('access')->label('Akses')->badge()
                    ->state(fn (ReviewerAccount $record): string => $record->revoked_at !== null ? 'Dicabut' : ($record->usable() ? 'Aktif' : 'Kedaluwarsa'))
                    ->color(fn (string $state): string => match ($state) {
                        'Aktif' => 'success',
                        'Dicabut' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('expires_at')->label('Batas Akses')
                    ->state(fn (ReviewerAccount $record) => $record->expires_at?->min($record->period->ends_at) ?? $record->period->ends_at)
                    ->dateTime(timezone: ApplicationSetting::current()->timezone),
            ])->filters([
                SelectFilter::make('assessment_period_id')->label('Periode')->relationship('period', 'name')->searchable()->preload(),
            ])->recordActions([
                Action::make('map')->label('Mapping Penilai')->icon('heroicon-o-user-group')
                    ->visible(fn (ReviewerAccount $record): bool => MapReviewers::canAccess() && $record->revoked_at === null
                        && in_array($record->period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && $record->period->ends_at > now())
                    ->url(fn (ReviewerAccount $record): string => MapReviewers::getUrl(['period' => $record->assessment_period_id, 'reviewer' => $record->id])),
                ActionGroup::make([
                    Action::make('print')->label('Cetak Ulang')->authorize('print')
                        ->url(fn (ReviewerAccount $record): string => IssueReviewerAccounts::getUrl(['operation' => 'print', 'account_ids' => [$record->id]])),
                    Action::make('reset')->label('Atur Ulang Kata Sandi')->authorize('update')
                        ->visible(fn (ReviewerAccount $record): bool => $record->usable())
                        ->url(fn (ReviewerAccount $record): string => IssueReviewerAccounts::getUrl(['account' => $record->id])),
                    Action::make('revoke')->label('Cabut Akses')->color('danger')->authorize('update')->requiresConfirmation()
                        ->visible(fn (ReviewerAccount $record): bool => $record->revoked_at === null)
                        ->action(fn (ReviewerAccount $record) => app(ReviewerCredentials::class)->revoke(Auth::guard('web')->user(), $record)),
                ])->label('Aksi akun')->button()->color('gray'),
            ])->maxSelectableRecords(100)->toolbarActions([
                BulkActionGroup::make([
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

    public static function getPages(): array
    {
        return ['index' => ListReviewerAccounts::route('/')];
    }
}
