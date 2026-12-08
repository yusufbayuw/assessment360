<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Enums\QuestionType;
use App\Enums\RecipientType;
use App\Enums\ResultStatus;
use App\Models\AggregateResult;
use App\Models\AssessmentAssignment;
use App\Models\AssessmentPeriod;
use App\Models\Employee;
use App\Models\InstrumentVersion;
use App\Models\OrganizationalUnit;
use App\Models\ReportExport;
use App\Models\ReviewerAccount;
use App\Models\User;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\AssignmentReadiness;
use App\Services\Assessment\InstrumentDefinition;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\PublishedAnalytics;
use App\Services\Assessment\ReviewerLetterSecrets;
use Database\Seeders\AssessmentDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class DemoDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_is_repeatable_and_covers_operational_scenarios(): void
    {
        $password = Str::random(32);
        $original = getenv('ASSESSMENT_DEMO_PASSWORD');
        try {
            putenv('ASSESSMENT_DEMO_PASSWORD='.$password);
            $this->seed(AssessmentDemoSeeder::class);
            $counts = [ReviewerAccount::count(), AssessmentAssignment::count(), AggregateResult::count()];
            putenv('ASSESSMENT_DEMO_PASSWORD='.Str::random(32));
            $this->seed(AssessmentDemoSeeder::class);
        } finally {
            putenv($original === false ? 'ASSESSMENT_DEMO_PASSWORD' : 'ASSESSMENT_DEMO_PASSWORD='.$original);
        }
        $this->assertSame($counts, [ReviewerAccount::count(), AssessmentAssignment::count(), AggregateResult::count()]);
        $this->assertDatabaseCount('organizational_units', 6);
        $this->assertDatabaseCount('positions', 8);
        $this->assertDatabaseCount('employees', 36);
        $this->assertDatabaseCount('reviewer_categories', 7);
        $this->assertDatabaseCount('instrument_templates', 3);
        $this->assertDatabaseCount('instrument_versions', 4);
        $this->assertDatabaseCount('assessment_periods', 8);
        $this->assertDatabaseCount('development_plans', 4);
        $this->assertDatabaseCount('document_templates', 1);
        $this->assertDatabaseCount('users', 4);
        foreach (AdminRole::cases() as $role) {
            $user = User::where('email', AssessmentDemoSeeder::LOGINS[$role->value])->firstOrFail();
            $this->assertSame($role, $user->role);
            $this->assertTrue($user->active);
            $this->assertTrue(Hash::check($password, $user->password));
        }
        $hr = User::where('email', AssessmentDemoSeeder::LOGINS['hr'])->firstOrFail();
        $analyst = User::where('email', AssessmentDemoSeeder::LOGINS['analyst'])->firstOrFail();
        $periods = AssessmentPeriod::all()->keyBy('name');
        foreach ([
            AssessmentDemoSeeder::READY_PERIOD => PeriodStatus::Draft, 'DEMO · Persiapan Belum Lengkap' => PeriodStatus::Draft,
            'DEMO · Terjadwal' => PeriodStatus::Scheduled, 'DEMO · Pengisian Berjalan' => PeriodStatus::Open,
            'DEMO · Siap Diolah' => PeriodStatus::Closed, 'DEMO · Tinjau Publikasi' => PeriodStatus::Finalized,
            'DEMO · Hasil Terbit' => PeriodStatus::Published, 'DEMO · Riwayat Terarsip' => PeriodStatus::Archived,
        ] as $name => $status) {
            $this->assertSame($status, $periods[$name]->status);
        }
        $lifecycle = app(PeriodLifecycle::class);
        $this->assertTrue($lifecycle->configurationReadiness($hr, $periods[AssessmentDemoSeeder::READY_PERIOD])['ready']);
        $this->assertFalse($lifecycle->configurationReadiness($hr, $periods['DEMO · Persiapan Belum Lengkap'])['ready']);
        $active = $periods['DEMO · Pengisian Berjalan'];
        $this->assertSame(36, $active->participants()->count());
        $this->assertGreaterThan(0, $active->participantPlans()->count());
        $assignments = AssessmentAssignment::where('assessment_period_id', $active->id)->get();
        $this->assertCount(7, $assignments->pluck('reviewer_category_id')->unique());
        $this->assertCount(3, $assignments->pluck('instrument_version_id')->unique());
        $this->assertEqualsCanonicalizing(array_column(AssignmentStatus::cases(), 'value'), $assignments->map(fn ($assignment) => $assignment->status->value)->unique()->values()->all());
        $readiness = app(AssignmentReadiness::class)->rows($hr, $active);
        $this->assertEqualsCanonicalizing(['shortfall', 'waiting', 'complete'], $readiness->pluck('status')->unique()->values()->all());
        $accounts = ReviewerAccount::where('assessment_period_id', $active->id)->with('recipient')->get();
        $this->assertEqualsCanonicalizing(array_column(RecipientType::cases(), 'value'), $accounts->map(fn ($account) => $account->recipient->type->value)->unique()->values()->all());
        $this->assertGreaterThan(0, $accounts->whereNotNull('revoked_at')->count());
        $this->assertGreaterThan(0, $accounts->whereNotNull('expires_at')->filter(fn ($account) => $account->expires_at <= now())->count());
        $this->assertTrue($accounts->contains(fn ($account) => $account->usable() && ! app(ReviewerLetterSecrets::class)->available($hr, $account)));
        $this->assertGreaterThan(0, app(AssignmentMapping::class)->previewSelf($hr, $active->id)['missing']);
        $this->assertGreaterThan(0, Employee::whereNotNull('supervisor_id')->count());
        $this->assertNotNull(InstrumentVersion::whereNull('frozen_at')->first());
        $this->assertEqualsCanonicalizing(array_column(QuestionType::cases(), 'value'), array_values(array_unique(array_column(InstrumentDefinition::questions(InstrumentVersion::first()->definition), 'type'))));

        $latest = $periods['DEMO · Hasil Terbit'];
        $results = AggregateResult::published()->where('assessment_period_id', $latest->id)->get();
        $this->assertEqualsCanonicalizing(array_column(ResultStatus::cases(), 'value'), $results->map(fn ($result) => $result->report['overall']['status'])->unique()->values()->all());
        $valid = $results->first(fn ($result) => $result->report['overall']['status'] === ResultStatus::Valid->value);
        $analytics = app(PublishedAnalytics::class);
        $this->assertNotEmpty($analytics->historical($analyst, $valid));
        $this->assertEqualsCanonicalizing(['valid', 'suppressed'], $analytics->unitSummaries($analyst, $latest)->pluck('status')->unique()->values()->all());
        $this->assertCount(2, ReportExport::where('requested_by', $analyst->id)->get());
        $this->assertSame(0, ReportExport::whereIn('status', ['queued', 'ready'])->count());

        $account = $accounts->first(fn ($account) => $account->usable() && app(ReviewerLetterSecrets::class)->available($hr, $account));
        $credential = app(ReviewerLetterSecrets::class)->recover($hr, $account);
        $this->assertTrue(is_string($credential) && Hash::check($credential, $account->password));
        $this->post(route('reviewer.login'), ['username' => $account->username, 'password' => $credential])->assertRedirect(route('reviewer.home'));
        $this->get(route('reviewer.home'))->assertOk()->assertSee('Penugasan');
    }

    public function test_demo_does_not_overwrite_legacy_dataset(): void
    {
        OrganizationalUnit::create(['code' => 'DEMO-OFFICE', 'name' => 'Demo Lama', 'type' => 'Kantor']);
        try {
            $this->seed(AssessmentDemoSeeder::class);
            $this->fail('Legacy demo was overwritten.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('database demo lokal baru', $exception->getMessage());
            $this->assertDatabaseHas('organizational_units', ['code' => 'DEMO-OFFICE', 'name' => 'Demo Lama']);
            $this->assertDatabaseCount('users', 0);
        }
    }

    public function test_demo_refuses_production(): void
    {
        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        app(AssessmentDemoSeeder::class)->run();
    }
}
