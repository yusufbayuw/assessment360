<?php

namespace App\Providers;

use App\Models\Employee;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\ReviewerCategory;
use App\Models\User;
use App\Policies\MasterDataPolicy;
use App\Policies\SystemPolicy;
use Filament\Resources\Resource;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        foreach ([OrganizationalUnit::class, Position::class, Employee::class, ReviewerCategory::class] as $model) {
            Gate::policy($model, MasterDataPolicy::class);
        }

        Gate::policy(User::class, SystemPolicy::class);
        Resource::checkPolicyExistence();
    }
}
