<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Pages\BulkIssueReviewers;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Pages\ReportFiles;
use App\Filament\Resources\ReviewerAccountResource;
use App\Models\ReviewerAccount;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListReviewerAccounts extends ListRecords
{
    protected static string $resource = ReviewerAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('issue')->label('Terbitkan Akun')->icon('heroicon-o-user-plus')
                ->authorize('create', ReviewerAccount::class)
                ->url(fn (): string => IssueReviewerAccounts::getUrl($this->periodArguments())),
            Action::make('bulkIssue')->label('Terbitkan Massal')->icon('heroicon-o-user-group')->color('gray')
                ->authorize('create', ReviewerAccount::class)
                ->url(fn (): string => BulkIssueReviewers::getUrl($this->periodArguments())),
            Action::make('export')->label('Ekspor Daftar Penilai')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->authorize('create', ReviewerAccount::class)->url(ReportFiles::getUrl(['type' => 'reviewer_accounts'])),
        ];
    }

    private function periodArguments(): array
    {
        $period = $this->getTableFilterState('assessment_period_id')['value'] ?? null;

        return filled($period) ? ['period' => $period] : [];
    }
}
