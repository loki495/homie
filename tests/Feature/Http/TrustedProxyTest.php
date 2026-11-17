<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Intent: bootstrap/app.php configures Laravel's TrustProxies from the env var TRUSTED_PROXIES
 * (Contract 10), so the forwarded https scheme and host (needed by WebAuthn behind Traefik or a
 * Cloudflare tunnel) are honored only from trusted proxies.
 *
 * Parsing: a comma separated list (whitespace trimmed, empty entries dropped) becomes the list of
 * trusted proxies; `*` trusts all; unset or blank (only whitespace/commas) means `*`, which keeps
 * existing deployments unchanged. Checked in a child process (runInChildApp, so the result does not
 * depend on this suite's own pins); proc_open drops empty env values, so "blank" is passed as
 * whitespace. The child points the environment path at a directory without a .env so a developer's
 * own .env cannot leak in.
 * Request level: phpunit.xml pins TRUSTED_PROXIES=127.0.0.1,172.16.0.0/12. X-Forwarded-* headers from
 * 127.0.0.1 or a 172.16.0.0/12 peer are honored (https, host, client ip); from any other peer (public,
 * or just outside the range) they are ignored.
 *
 * ASSUMPTIONS: (1) the parsed list is read from Illuminate\Http\Middleware\TrustProxies's static
 * $alwaysTrustProxies after the HTTP kernel is resolved, `*` being either '*' or ['*']; (2) a value
 * only in a .env FILE (not in the process environment) is honored too. Laravel resolves the HTTP kernel
 * (which runs the withMiddleware callback) before it loads .env, so an implementation that merely calls
 * env() there would silently ignore .env; the last parsing test pins the real-world flow.
 *
 * @param  array<string, string>  $env
 */
function trustedProxiesFor(array $env, ?string $dotEnvContents = null): mixed
{
    $dir = null;
    $path = '/nonexistent-homie-env-dir';

    if ($dotEnvContents !== null) {
        $dir = sys_get_temp_dir().'/homie-env-'.bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir.'/.env', $dotEnvContents);
        $path = $dir;
    }

    try {
        [$exit, $out, $err] = runInChildApp(
            '$app->useEnvironmentPath(getenv("HOMIE_ENV_DIR"));'
            .'$app->make(Illuminate\\Contracts\\Http\\Kernel::class);'
            .'echo json_encode((new ReflectionProperty(Illuminate\\Http\\Middleware\\TrustProxies::class, "alwaysTrustProxies"))->getValue());',
            $env + ['HOMIE_ENV_DIR' => $path],
        );
    } finally {
        if ($dir !== null) {
            @unlink($dir.'/.env');
            @rmdir($dir);
        }
    }

    expect($exit)->toBe(0, $err);

    $value = json_decode($out, true, flags: JSON_THROW_ON_ERROR);

    return $value === ['*'] ? '*' : $value;
}

describe('TRUSTED_PROXIES parsing', function (): void {
    it('trusts every proxy when unset, so existing deployments are unchanged', function (): void {
        expect(trustedProxiesFor([]))->toBe('*');
    });

    it('trusts every proxy for the wildcard', function (): void {
        expect(trustedProxiesFor(['TRUSTED_PROXIES' => '*']))->toBe('*');
    });

    it('treats a blank value as the wildcard', function (string $blank): void {
        expect(trustedProxiesFor(['TRUSTED_PROXIES' => $blank]))->toBe('*');
    })->with([' ', '   ', ' , ,']);

    it('parses a comma separated list', function (): void {
        expect(trustedProxiesFor(['TRUSTED_PROXIES' => '127.0.0.1,172.16.0.0/12']))->toBe(['127.0.0.1', '172.16.0.0/12']);
    });

    it('trims whitespace around the entries', function (): void {
        expect(trustedProxiesFor(['TRUSTED_PROXIES' => ' 10.0.0.5 , 192.168.0.0/16 ']))->toBe(['10.0.0.5', '192.168.0.0/16']);
    });

    it('drops empty entries', function (): void {
        expect(trustedProxiesFor(['TRUSTED_PROXIES' => '10.0.0.5,,192.168.0.0/16,']))->toBe(['10.0.0.5', '192.168.0.0/16']);
    });

    it('accepts a single address', function (): void {
        expect(trustedProxiesFor(['TRUSTED_PROXIES' => '10.0.0.5']))->toBe(['10.0.0.5']);
    });

    it('reads the value from a .env file when the process environment has none', function (): void {
        expect(trustedProxiesFor([], "TRUSTED_PROXIES=\"10.0.0.5, 192.168.0.0/16\"\n"))->toBe(['10.0.0.5', '192.168.0.0/16']);
    });
});

describe('forwarded headers at request level (TRUSTED_PROXIES=127.0.0.1,172.16.0.0/12)', function (): void {
    beforeEach(function (): void {
        /** @var TestCase $this */
        $this->withoutVite();

        Route::get('/__proxy-probe', fn () => response()->json([
            'secure' => request()->isSecure(),
            'scheme' => request()->getScheme(),
            'host' => request()->getHost(),
            'ip' => request()->ip(),
            'url' => url('/'),
        ]));
    });

    $forwarded = [
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'homie.example.test',
        'X-Forwarded-Port' => '443',
        'X-Forwarded-For' => '198.51.100.7',
    ];

    it('are honored from the local proxy 127.0.0.1', function () use ($forwarded): void {
        /** @var TestCase $this */
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->getJson('/__proxy-probe', $forwarded)
            ->assertOk()
            ->assertJson([
                'secure' => true,
                'scheme' => 'https',
                'host' => 'homie.example.test',
                'ip' => '198.51.100.7',
                'url' => 'https://homie.example.test',
            ]);
    });

    it('are honored from a docker bridge proxy in 172.16.0.0/12', function (string $proxy) use ($forwarded): void {
        /** @var TestCase $this */
        $this->withServerVariables(['REMOTE_ADDR' => $proxy])
            ->getJson('/__proxy-probe', $forwarded)
            ->assertOk()
            ->assertJson(['secure' => true, 'host' => 'homie.example.test', 'ip' => '198.51.100.7']);
    })->with(['172.18.0.17', '172.16.0.1', '172.31.255.254']);

    it('are ignored from a public peer', function () use ($forwarded): void {
        /** @var TestCase $this */
        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->getJson('/__proxy-probe', $forwarded)
            ->assertOk();

        expect($response->json('secure'))->toBeFalse()
            ->and($response->json('scheme'))->toBe('http')
            ->and($response->json('host'))->not->toBe('homie.example.test')
            ->and($response->json('ip'))->toBe('203.0.113.9')
            ->and($response->json('url'))->not->toContain('homie.example.test');
    });

    it('are ignored from peers just outside 172.16.0.0/12', function (string $peer) use ($forwarded): void {
        /** @var TestCase $this */
        $response = $this->withServerVariables(['REMOTE_ADDR' => $peer])
            ->getJson('/__proxy-probe', $forwarded)
            ->assertOk();

        expect($response->json('secure'))->toBeFalse()
            ->and($response->json('ip'))->toBe($peer);
    })->with(['172.15.255.255', '172.32.0.1', '10.0.0.5', '192.168.1.6']);

    it('never let a spoofed forwarded host from a public peer reach generated urls', function (): void {
        /** @var TestCase $this */
        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->getJson('/__proxy-probe', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example.test'])
            ->assertOk();

        expect(json_encode($response->json()))->not->toContain('evil.example.test');
    });
});
