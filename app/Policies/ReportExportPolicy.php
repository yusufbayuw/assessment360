<?php

namespace App\Policies;

use App\Models\ReportExport;
use App\Models\User;
use App\Services\Assessment\ReportCatalog;

class ReportExportPolicy
{
    public function view(User $user, ReportExport $export): bool
    {
        return $user->id === $export->requested_by && ($export->parameters['_unit_ids'] ?? null) === $user->unitScopeIds() && app(ReportCatalog::class)->available($user, $export->type);
    }
}
