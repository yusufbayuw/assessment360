<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
use App\Filament\Support\ReadOnlyPresentation;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\ResultPublication;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ProcessResults extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Pengolahan Hasil';

    protected static string|\UnitEnum|null $navigationGroup = 'Hasil dan Evaluasi';

    protected static ?int $navigationSort = 310;

    protected string $view = 'filament.pages.operations-table';

    public static function canAccess(): bool
    {
        return ApplicationSetting::enabled('results') && (Auth::guard('web')->user()?->hasPermission('results.process') || Auth::guard('web')->user()?->hasPermission('publication'));
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table->stackedOnMobile()->query(AssessmentPeriod::query()->whereIn('status', [
            PeriodStatus::Closed->value, PeriodStatus::Processing->value, PeriodStatus::Finalized->value, PeriodStatus::Published->value,
        ]))->heading('Periode Siap Diproses atau Dipublikasikan')->columns([
            TextColumn::make('name')->label('Periode')->searchable()->sortable()->wrap(),
            TextColumn::make('status')->label('Status')->badge()->sortable()->formatStateUsing(fn (PeriodStatus $state): string => $state->label())
                ->color(fn (PeriodStatus $state): string => match ($state) {
                    PeriodStatus::Published => 'success',
                    PeriodStatus::Finalized => 'info',
                    PeriodStatus::Processing => 'warning',
                    default => 'gray',
                }),
            TextColumn::make('ends_at')->label('Tenggat')->dateTime(timezone: ApplicationSetting::current()->timezone)->sortable(),
        ])->filters([
            SelectFilter::make('status')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring periode berdasarkan tahap hasil.')->hintIcon('heroicon-o-information-circle', 'Menampilkan tahap tertutup, proses, final atau publikasi. Memilih filter tidak menghitung hasil dan tidak menyetujui publikasi.'))->label('Status')->options(collect([PeriodStatus::Closed, PeriodStatus::Processing, PeriodStatus::Finalized, PeriodStatus::Published])->mapWithKeys(fn (PeriodStatus $status): array => [$status->value => $status->label()])->all()),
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
            Action::make('publish')->label('Setujui Publikasi')->requiresConfirmation()
                ->modalDescription('Hasil yang dipublikasikan akan menjadi snapshot tetap. Tinjau ringkasan sebelum menyetujui.')
                ->schema(fn (AssessmentPeriod $record): array => ReadOnlyPresentation::publication($record, app(ResultPublication::class)->publicationSummary(Auth::guard('web')->user(), $record->id)))
                ->modalSubmitActionLabel('Publikasikan')
                ->modalSubmitAction(fn (Action $action, AssessmentPeriod $record): Action => $action->disabled($record->publish_not_before?->isFuture() ?? false))
                ->visible(fn (AssessmentPeriod $record): bool => $record->status === PeriodStatus::Finalized)
                ->authorize(fn (AssessmentPeriod $record): bool => Gate::allows('publish', [AggregateResult::class, $record]))
                ->action(function (AssessmentPeriod $record, ResultPublication $publication): void {
                    $publication->publish(Auth::guard('web')->user(), $record->id);
                    Notification::make()->success()->title('Hasil dipublikasikan')->send();
                }),
        ])->defaultSort('ends_at', 'desc')->emptyStateHeading('Belum ada periode siap diolah');
    }
}
