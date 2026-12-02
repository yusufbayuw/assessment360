<?php

namespace App\Providers;

use App\Models\AssessmentPeriod;
use App\Models\Employee;
use App\Models\InstrumentTemplate;
use App\Models\InstrumentVersion;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\ReviewerCategory;
use App\Models\ScoringPolicy;
use App\Models\User;
use App\Policies\AssessmentConfigurationPolicy;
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

        foreach ([AssessmentPeriod::class, InstrumentTemplate::class, InstrumentVersion::class, ScoringPolicy::class] as $model) {
            Gate::policy($model, AssessmentConfigurationPolicy::class);
        }

        Gate::policy(User::class, SystemPolicy::class);
        Resource::checkPolicyExistence();
    }
}
