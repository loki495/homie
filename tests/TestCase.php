<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Rule 742: refuse to run against anything but an in-memory SQLite database.
     *
     * Public and static so the guard itself can be unit tested.
     *
     * @throws RuntimeException
     */
    public static function assertIsolatedDatabase(?string $driver, ?string $database, ?string $url = null): void
    {
        if ($driver !== 'sqlite') {
            throw new RuntimeException(sprintf(
                'Refusing to run tests: database driver [%s] is not sqlite (rule 742).',
                $driver ?? 'null',
            ));
        }

        if ($url !== null && $url !== '') {
            throw new RuntimeException('Refusing to run tests: the database connection is configured through a URL (rule 742).');
        }

        if ($database !== ':memory:') {
            throw new RuntimeException(sprintf(
                'Refusing to run tests: sqlite database [%s] is not :memory: (rule 742).',
                $database ?? 'null',
            ));
        }
    }

    /**
     * Runs right after the application is created and before the test traits
     * (RefreshDatabase) can migrate anything; aborts the whole run on a real database.
     */
    #[\Override]
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        $connection = (string) $this->app['config']->get('database.default');
        $config = (array) $this->app['config']->get("database.connections.{$connection}", []);

        try {
            self::assertIsolatedDatabase(
                is_string($config['driver'] ?? null) ? $config['driver'] : null,
                is_string($config['database'] ?? null) ? $config['database'] : null,
                is_string($config['url'] ?? null) ? $config['url'] : null,
            );
        } catch (RuntimeException $e) {
            fwrite(STDERR, PHP_EOL.$e->getMessage().PHP_EOL);

            exit(2);
        }
    }
}
