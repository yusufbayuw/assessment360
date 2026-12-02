<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$connection}.database");
        $url = $app['config']->get("database.connections.{$connection}.url");
        $memory = $connection === 'sqlite' && $database === ':memory:';
        $disposableServer = in_array($connection, ['mysql', 'mariadb'], true)
            && getenv('ASSESSMENT_TEST_DISPOSABLE') === '1'
            && is_string($database) && preg_match('/^assessment360_test_[a-z0-9_]+$/D', $database);

        $expectedConnection = getenv('ASSESSMENT_TEST_EXPECT_CONNECTION');
        if ($expectedConnection !== false && $expectedConnection !== $connection) {
            throw new RuntimeException('Tests did not use the expected database connection.');
        }

        if (! $app->environment('testing') || filled($url) || (! $memory && ! $disposableServer)) {
            throw new RuntimeException('Tests require SQLite memory or an explicitly marked disposable test schema.');
        }

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->withoutVite();
    }
}
