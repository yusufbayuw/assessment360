<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\OrganizationalUnit;
use App\Models\User;
use App\Services\Assessment\ReportDelivery;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReportQueueTest extends TestCase
{
    use DatabaseMigrations;

    public function test_database_queue_builds_a_private_pdf_and_rechecks_a_revoked_role(): void
    {
        config(['queue.default' => 'database']);
        Storage::fake('local');
        $hr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        OrganizationalUnit::factory()->create();
        $delivery = app(ReportDelivery::class);

        $ready = $delivery->request($hr, 'units', 'pdf', []);
        $this->assertSame('queued', $ready->fresh()->status);
        $this->assertDatabaseCount('jobs', 1);
        Artisan::call('queue:work', ['--once' => true, '--sleep' => 0, '--tries' => 1]);
        $this->assertTrue($ready->fresh()->ready());
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($ready->path()));

        $pending = $delivery->request($hr, 'units', 'xlsx', []);
        $hr->update(['active' => false]);
        Artisan::call('queue:work', ['--once' => true, '--sleep' => 0, '--tries' => 1]);
        $this->assertSame('permission', $pending->fresh()->failure_code);
        Storage::disk('local')->assertMissing($pending->path());
    }
}
