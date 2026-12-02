<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Resources\ReviewerAccountResource;
use App\Models\ReviewerAccount;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListReviewerAccounts extends ListRecords
{
    protected static string $resource = ReviewerAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [Action::make('issue')->label('Terbitkan Akun')->authorize('create', ReviewerAccount::class)->url(IssueReviewerAccounts::getUrl())];
    }
}
