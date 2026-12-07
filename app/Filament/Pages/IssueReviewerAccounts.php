<?php

namespace App\Filament\Pages;

use App\Enums\PeriodStatus;
use App\Enums\RecipientType;
use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\ReviewerAccount;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerLetterSecrets;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class IssueReviewerAccounts extends Page
{
    protected static ?string $title = 'Penerbitan Akun & Surat';

    protected static string|\UnitEnum|null $navigationGroup = 'Pelaksanaan';

    protected static ?int $navigationSort = 210;

    protected string $view = 'filament.pages.issue-reviewer-accounts';

    public static function canAccess(): bool
    {
        return Gate::allows('create', ReviewerAccount::class);
    }

    protected function getViewData(): array
    {
        Gate::authorize('create', ReviewerAccount::class);
        $operation = request()->query('operation');
        $batch = null;
        if ($operation !== null) {
            $data = request()->validate([
                'operation' => ['required', 'in:reset,print'],
                'account_ids' => ['required', 'array', 'min:1', 'max:100'],
                'account_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            ]);
            $batch = app(ReviewerCredentials::class)->batchSelection(request()->user('web'), $data['account_ids'], $data['operation']);
        }
        $account = $batch === null && request()->integer('account') ? ReviewerAccount::findOrFail(request()->integer('account')) : null;
        if ($account !== null) {
            Gate::authorize('update', $account);
        }
        $periods = AssessmentPeriod::query()->whereIn('status', [PeriodStatus::Scheduled->value, PeriodStatus::Open->value])
            ->where('ends_at', '>', now())->latest('starts_at')->get();
        $period = $periods->firstWhere('id', request()->integer('period', (int) $periods->first()?->id));

        return [
            'account' => $account,
            'batch' => $batch,
            'availableCredentials' => $batch !== null && $operation === 'print'
                ? $batch->mapWithKeys(fn (ReviewerAccount $selected): array => [$selected->id => app(ReviewerLetterSecrets::class)->available(request()->user('web'), $selected)])->all()
                : [],
            'operation' => $operation,
            'period' => $period,
            'periods' => $periods,
            'employees' => Employee::where('active', true)->orderBy('full_name')->get(['id', 'full_name', 'employee_number']),
            'templates' => DocumentTemplate::orderBy('name')->pluck('name', 'id'),
            'types' => RecipientType::cases(),
            'canMap' => Gate::allows('create', AssessmentAssignment::class),
            'requestId' => (string) Str::uuid(),
            'usernamePrefix' => ApplicationSetting::current()->reviewer_username_prefix,
        ];
    }
}
