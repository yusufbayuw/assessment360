<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
use App\Models\AggregateResult;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\PublishedAnalytics;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class UnitAnalytics extends Page
{
    protected static ?string $title = 'Analitik Unit';

    protected static string|\UnitEnum|null $navigationGroup = 'Hasil dan Evaluasi';

    protected string $view = 'filament.pages.unit-analytics';

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', AggregateResult::class);
    }

    protected function getViewData(): array
    {
        Gate::authorize('viewAny', AggregateResult::class);
        $periods = AssessmentPeriod::whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value])->latest('starts_at')->get();
        $period = $periods->firstWhere('id', request()->integer('period', (int) $periods->first()?->id));

        return [
            'periods' => $periods,
            'period' => $period,
            'summaries' => $period === null ? collect() : app(PublishedAnalytics::class)->unitSummaries(Auth::guard('web')->user(), $period),
        ];
    }
}
