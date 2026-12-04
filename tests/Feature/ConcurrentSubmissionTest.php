<?php

namespace Tests\Feature;

use App\Models\AssessmentResponse;
use App\Services\Assessment\AssignmentMapping;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReviewerCredentials;
use App\Services\Assessment\ReviewerSubmissions;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class ConcurrentSubmissionTest extends TestCase
{
    public function test_two_independent_connections_can_commit_one_response_only(): void
    {
        $connection = DB::getDefaultConnection();
        $sqlite = $connection === 'sqlite';
        $fixture = sys_get_temp_dir().DIRECTORY_SEPARATOR.'assessment360-concurrency-'.bin2hex(random_bytes(10));
        $database = $sqlite ? $fixture.'.sqlite' : config("database.connections.{$connection}.database");
        $start = $fixture.'.start';
        $processes = [];
        $readyFiles = [$fixture.'.one', $fixture.'.two'];

        if ($sqlite) {
            touch($database);
        } else {
            $this->assertContains($connection, ['mysql', 'mariadb']);
            $this->assertSame('1', getenv('ASSESSMENT_TEST_DISPOSABLE'));
            $this->assertMatchesRegularExpression('/^assessment360_test_[a-z0-9_]+$/D', $database);
        }

        try {
            if ($sqlite) {
                config(['database.connections.sqlite.database' => $database]);
            }
            DB::purge($connection);
            $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
            $scenario = new AssessmentScenario;
            app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
            app(PeriodLifecycle::class)->advance($scenario->period->id);
            $reviewer = app(ReviewerCredentials::class)->issue($scenario->hr, $scenario->period->id, [
                'type' => 'external_unidentified', 'quantity' => 1,
            ], (string) Str::uuid())[0]['account'];
            app(AssignmentMapping::class)->confirm($scenario->hr, $scenario->period->id, [[
                'reviewer_account_id' => $reviewer->id,
                'period_employee_id' => $scenario->period->participants()->value('id'),
                'reviewer_category_id' => $scenario->category->id,
            ]]);
            $assignment = $reviewer->assignments()->firstOrFail();
            app(ReviewerSubmissions::class)->saveDraft($reviewer, $assignment->id, 0, ['helps' => 5], review: true);

            foreach ($readyFiles as $ready) {
                $process = new Process([
                    PHP_BINARY, base_path('tests/Support/parallel-submit.php'),
                    (string) $reviewer->id, (string) $assignment->id, $ready, $start,
                ], base_path(), [
                    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => config('app.key'),
                    'DB_CONNECTION' => $connection, 'DB_DATABASE' => $database, 'DB_URL' => '',
                    'DB_HOST' => (string) config("database.connections.{$connection}.host"),
                    'DB_PORT' => (string) config("database.connections.{$connection}.port"),
                    'DB_USERNAME' => (string) config("database.connections.{$connection}.username"),
                    'DB_PASSWORD' => (string) config("database.connections.{$connection}.password"),
                    'DB_SOCKET' => (string) config("database.connections.{$connection}.unix_socket"),
                    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
                ]);
                $process->setTimeout(35);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 25;
            do {
                clearstatcache();
                if (is_file($readyFiles[0]) && is_file($readyFiles[1])) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            $this->assertFileExists($readyFiles[0]);
            $this->assertFileExists($readyFiles[1]);
            touch($start);

            $statuses = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $statuses[] = trim($process->getOutput());
            }
            sort($statuses);

            $this->assertSame(['409', 'submitted'], $statuses);
            $this->assertSame(1, AssessmentResponse::count());
        } finally {
            foreach ($processes as $process) {
                $process->stop(0);
            }
            if (! $sqlite) {
                RefreshDatabaseState::$migrated = false;
                // The schema was explicitly verified disposable above. Do not bypass production rollback guards.
                Artisan::call('db:wipe', ['--force' => true]);
            }
            DB::purge($connection);
            $paths = $sqlite ? [$database, $database.'-wal', $database.'-shm', $database.'-journal'] : [];
            foreach ([...$paths, $start, ...$readyFiles] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}
