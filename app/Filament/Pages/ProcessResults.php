<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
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
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ProcessResults extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Pengolahan Hasil';

    protected static string|\UnitEnum|null $navigationGroup = 'Hasil dan Evaluasi';

    protected string $view = 'filament.pages.operations-table';

    public static function canAccess(): bool
    {
        return ApplicationSetting::enabled('results') && (Auth::guard('web')->user()?->hasPermission('publication') ?? false);
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table->query(AssessmentPeriod::query()->whereIn('status', [
            PeriodStatus::Closed->value, PeriodStatus::Processing->value, PeriodStatus::Finalized->value, PeriodStatus::Published->value,
        ]))->columns([
            TextColumn::make('name')->label('Periode')->searchable(),
            TextColumn::make('status')->label('Status')->badge()->formatStateUsing(fn (PeriodStatus $state): string => $state->label()),
            TextColumn::make('ends_at')->label('Tenggat')->dateTime(timezone: ApplicationSetting::current()->timezone)->sortable(),
        ])->recordActions([
            Action::make('process')->label('Proses Hasil')->requiresConfirmation()
                ->visible(fn (AssessmentPeriod $record): bool => $record->status === PeriodStatus::Closed)
                ->authorize(fn (AssessmentPeriod $record): bool => Gate::allows('publish', [AggregateResult::class, $record]))
                ->action(function (AssessmentPeriod $record, ResultPublication $publication): void {
                    $publication->process(Auth::guard('web')->user(), $record->id);
                    Notification::make()->success()->title('Hasil difinalisasi')->send();
                }),
            Action::make('publish')->label('Setujui Publikasi')->requiresConfirmation()
                ->modalDescription('Hasil yang dipublikasikan akan menjadi snapshot tetap.')
                ->visible(fn (AssessmentPeriod $record): bool => $record->status === PeriodStatus::Finalized)
                ->authorize(fn (AssessmentPeriod $record): bool => Gate::allows('publish', [AggregateResult::class, $record]))
                ->action(function (AssessmentPeriod $record, ResultPublication $publication): void {
                    $publication->publish(Auth::guard('web')->user(), $record->id);
                    Notification::make()->success()->title('Hasil dipublikasikan')->send();
                }),
        ])->defaultSort('ends_at', 'desc');
    }
}
