<?php

use App\Enums\AdminRole;
use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentDraft;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReportDelivery;
use App\Services\Assessment\ReviewerLetterSecrets;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

Artisan::command('assessment:admin {email} {--name=Administrator}', function (): int {
    $password = $this->secret('Kata sandi baru (minimal 12 karakter)');
    $data = Validator::make([
        'name' => $this->option('name'),
        'email' => $this->argument('email'),
        'password' => $password,
    ], [
        'name' => ['required', 'string', 'max:255'],
        'email' => ['required', 'email', 'max:255', 'unique:users'],
        'password' => ['required', 'string', 'max:72', Password::min(12)],
    ])->validate();

    DB::transaction(function () use ($data): void {
        $user = User::create([...$data, 'role' => AdminRole::SuperAdministrator, 'active' => true]);
        AuditEntry::record('user.provisioned', $user);
    });
    $this->info('Administrator dibuat.');

    return 0;
})->purpose('Buat administrator sistem melalui terminal tepercaya');

Schedule::call(fn () => app(PeriodLifecycle::class)->advanceDuePeriods())
    ->name('assessment:periods')->everyMinute()->withoutOverlapping();

Schedule::call(function (): void {
    app(ReportDelivery::class)->purge();
    app(ReviewerLetterSecrets::class)->purgeExpired();
    AssessmentDraft::where('updated_at', '<=', now()->subDays(ApplicationSetting::current()->draft_retention_days))
        ->whereIn('assessment_assignment_id', AssessmentAssignment::query()->select('id')->whereHas('period', fn ($query) => $query->whereIn('status', ['finalized', 'published', 'archived'])))->delete();
})->name('assessment:retention')->hourly()->withoutOverlapping();
