<?php

namespace App\Policies;

use App\Models\User;

class AuditEntryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('audit');
    }
}
