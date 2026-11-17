<?php

declare(strict_types=1);

use Tests\TestCase;

/**
 * Intent (rule 742): a test run must abort before any database work unless the default connection is
 * sqlite with an in-memory database and no URL. The first groups prove the guard's decision
 * (assertIsolatedDatabase throws RuntimeException); the last group proves that booting the TestCase
 * against a real-looking connection really terminates the process with exit code 2 and a message on
 * stderr, in a child process so the parent run is never at risk.
 */
it('accepts an in-memory sqlite database', function () {
    TestCase::assertIsolatedDatabase('sqlite', ':memory:');
    TestCase::assertIsolatedDatabase('sqlite', ':memory:', '');

    expect(true)->toBeTrue();
});

it('rejects non-sqlite drivers', function (string $driver) {
    expect(fn () => TestCase::assertIsolatedDatabase($driver, 'homie'))
        ->toThrow(RuntimeException::class, 'not sqlite');
})->with(['mysql', 'mariadb', 'pgsql', 'sqlsrv']);

it('rejects a missing driver', function () {
    expect(fn () => TestCase::assertIsolatedDatabase(null, ':memory:'))
        ->toThrow(RuntimeException::class);
});

it('rejects sqlite file databases', function (?string $database) {
    expect(fn () => TestCase::assertIsolatedDatabase('sqlite', $database))
        ->toThrow(RuntimeException::class, 'not :memory:');
})->with([
    'the real project database' => '/var/www/html/database/database.sqlite',
    'a relative file' => 'database/database.sqlite',
    'a temp file' => '/tmp/test.sqlite',
    'empty string' => '',
    'null' => null,
]);

it('rejects a connection configured through a url', function () {
    expect(fn () => TestCase::assertIsolatedDatabase('sqlite', ':memory:', 'mysql://root@db/homie'))
        ->toThrow(RuntimeException::class, 'URL');
});

describe('booting the test case', function () {
    /**
     * @param  array<string, string>  $env
     * @return array{int, string}
     */
    function bootTestCaseWith(array $env): array
    {
        $code = <<<'PHP'
            $case = new class('guard') extends Tests\TestCase {
                public function boot(): void
                {
                    $this->refreshApplication();
                }
            };
            $case->boot();
            echo 'booted';
            PHP;

        // Bootstrapping happens inside TestCase::refreshApplication(), so only the autoloader is needed.
        $script = "require getenv('HOMIE_BASE').'/vendor/autoload.php';\n".$code;

        $process = proc_open(
            [PHP_BINARY, '-r', $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            $env + [
                'HOMIE_BASE' => base_path(),
                'PATH' => (string) getenv('PATH'),
                'APP_ENV' => 'testing',
                'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
            ],
        );

        expect($process)->not->toBeFalse();

        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        $exit = proc_close($process);

        return [$exit, $output];
    }

    it('aborts with exit code 2 for a mysql connection', function () {
        [$exit, $output] = bootTestCaseWith(['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'homie']);

        expect($exit)->toBe(2)
            ->and($output)->toContain('Refusing to run tests')
            ->and($output)->not->toContain('booted');
    });

    it('aborts with exit code 2 for a sqlite file', function () {
        [$exit, $output] = bootTestCaseWith(['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => '/tmp/homie-guard-check.sqlite']);

        expect($exit)->toBe(2)
            ->and($output)->toContain('not :memory:')
            ->and($output)->not->toContain('booted');
    });

    it('boots normally for sqlite in memory', function () {
        [$exit, $output] = bootTestCaseWith(['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:']);

        expect($exit)->toBe(0, $output)
            ->and($output)->toContain('booted');
    });
});
