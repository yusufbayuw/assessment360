<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\AggregateResultResource;
use App\Filament\Resources\DevelopmentPlanResource;
use App\Models\AggregateResult;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\HrAggregateExport;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

class ListAggregateResults extends ListRecords
{
    protected static string $resource = AggregateResultResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export_hr_aggregate')->label('Export agregat untuk HR')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn () => Gate::allows('viewAny', AggregateResult::class) && AssessmentPeriod::whereIn('status', ['published', 'archived'])->whereNotNull('published_at')->get()->contains(fn ($p) => HrAggregateExport::allowed(auth()->user(), $p)))
                ->schema([
                    Select::make('period_id')->label('Periode terpublikasi')->options(fn () => AssessmentPeriod::whereIn('status', ['published', 'archived'])->whereNotNull('published_at')->orderByDesc('starts_at')->get()->filter(fn ($p) => HrAggregateExport::allowed(auth()->user(), $p))->pluck('name', 'id'))->searchable()->required(),
                    Checkbox::make('confirmed')->label('Saya berwenang mengirim hasil agregat ke HR. Hanya skor keseluruhan dengan semua kelompok berbobot anonim dan minimum efektif 3 yang diteruskan; hasil lain tanpa skor.')->accepted()->required(),
                ])->action(function (array $data) {
                    validator($data, ['confirmed' => 'accepted', 'period_id' => 'required|integer|min:1'])->validate();

                    return app(HrAggregateExport::class)->download(auth()->user(), (int) $data['period_id']);
                }),

            Action::make('developmentPlans')->label('Tindak Lanjut Pengembangan')->color('gray')->icon('heroicon-o-arrow-right')
                ->visible(fn (): bool => DevelopmentPlanResource::canAccess() && AggregateResultResource::getEloquentQuery()->exists())
                ->url(DevelopmentPlanResource::getUrl()),
        ];
    }
}
