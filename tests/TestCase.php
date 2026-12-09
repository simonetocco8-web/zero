<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(require base_path('tests/Fixtures/marketplace-rules.php'));
    }

    protected function migrateWithFreePlan(?string $database = null): void
    {
        $connection = DB::connection($database);
        $options = ['--force' => true] + ($database === null ? [] : ['--database' => $database]);
        if (! $connection->getSchemaBuilder()->hasTable('plans')) {
            $paths = array_map(fn (string $file): string => 'database/migrations/'.basename($file), glob(database_path('migrations/*.php')));
            $paths = array_values(array_filter($paths, fn (string $path): bool => $path <= 'database/migrations/2026_10_06_000002_create_retailers_plans_and_subscriptions.php'));
            $this->artisan('migrate', $options + ['--path' => $paths])->assertSuccessful();
            $connection->table('plans')->insert(['code' => 'free', 'currency' => 'EUR'] + config('plans.free'));
        }
        $this->artisan('migrate', $options)->assertSuccessful();
    }
}
