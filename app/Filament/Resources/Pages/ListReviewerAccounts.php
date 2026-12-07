<?php

namespace App\Filament\Resources\Pages;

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
            Action::make('export')->label('Ekspor Daftar Penilai')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->authorize('create', ReviewerAccount::class)->url(ReportFiles::getUrl(['type' => 'reviewer_accounts'])),
            Action::make('issue')->label('Terbitkan Akun')->authorize('create', ReviewerAccount::class)->url(IssueReviewerAccounts::getUrl()),
        ];
    }
}
