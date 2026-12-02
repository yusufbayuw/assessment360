<?php

namespace Tests\Feature;

use App\Enums\PeriodStatus;
use App\Models\AggregateResult;
use App\Models\AssessmentPeriod;
use Database\Seeders\AssessmentDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_is_repeatable_and_contains_live_and_published_examples(): void
    {
        $this->seed(AssessmentDemoSeeder::class);
        $this->seed(AssessmentDemoSeeder::class);
        $this->assertDatabaseCount('assessment_periods', 2);
        $this->assertDatabaseCount('assessment_drafts', 8);
        $this->assertDatabaseCount('reviewer_accounts', 8);
        $this->assertSame(8, AggregateResult::published()->count());
        $this->assertSame(1, AssessmentPeriod::where('status', PeriodStatus::Open->value)->count());
    }

    public function test_demo_refuses_production(): void
    {
        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        app(AssessmentDemoSeeder::class)->run();
    }
}
