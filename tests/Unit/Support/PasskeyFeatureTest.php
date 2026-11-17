<?php

declare(strict_types=1);

use App\Http\Middleware\EnsurePasskeysEnabled;
use App\Support\PasskeyFeature;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Intent: the passkey feature switch. PasskeyFeature::enabled() is the HOMIE_PASSKEYS flag
 * (config homie.passkeys_enabled, default true) AND NOT demo mode (the demo shares one public admin
 * login, so a passkey there would be meaningless). EnsurePasskeysEnabled aborts 404 when the switch is
 * off, evaluated at request time. Demo mode is exercised through the middleware class and the switch
 * directly, not through HTTP requests, because a demo-mode request repoints the database
 * (ResolveDemoDatabase) which these tests must not touch.
 */
it('is enabled when the flag is on and demo mode is off', function () {
    config(['homie.passkeys_enabled' => true, 'homie.demo_mode' => false]);

    expect(PasskeyFeature::enabled())->toBeTrue();
});

it('is disabled when the flag is off', function () {
    config(['homie.passkeys_enabled' => false, 'homie.demo_mode' => false]);

    expect(PasskeyFeature::enabled())->toBeFalse();
});

it('is disabled in demo mode even when the flag is on', function () {
    config(['homie.passkeys_enabled' => true, 'homie.demo_mode' => true]);

    expect(PasskeyFeature::enabled())->toBeFalse();
});

it('is disabled when the flag is off and demo mode is on', function () {
    config(['homie.passkeys_enabled' => false, 'homie.demo_mode' => true]);

    expect(PasskeyFeature::enabled())->toBeFalse();
});

it('follows config changes at call time', function () {
    config(['homie.passkeys_enabled' => true, 'homie.demo_mode' => false]);
    expect(PasskeyFeature::enabled())->toBeTrue();

    config(['homie.passkeys_enabled' => false]);
    expect(PasskeyFeature::enabled())->toBeFalse();
});

describe('config default', function () {
    it('is on when HOMIE_PASSKEYS is unset', function () {
        [$exit, $out, $err] = runInChildApp(
            "\$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); echo json_encode(config('homie.passkeys_enabled'));",
        );

        expect($exit)->toBe(0, $err)->and($out)->toBe('true');
    });

    it('is off when HOMIE_PASSKEYS is false', function () {
        [$exit, $out, $err] = runInChildApp(
            "\$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); echo json_encode(config('homie.passkeys_enabled'));",
            ['HOMIE_PASSKEYS' => 'false'],
        );

        expect($exit)->toBe(0, $err)->and($out)->toBe('false');
    });
});

describe('EnsurePasskeysEnabled middleware', function () {
    function runEnsurePasskeysEnabled(): Response
    {
        return (new EnsurePasskeysEnabled)->handle(
            Request::create('/passkeys/login/options'),
            fn (): Response => new Response('passed'),
        );
    }

    it('lets the request through when the feature is enabled', function () {
        config(['homie.passkeys_enabled' => true, 'homie.demo_mode' => false]);

        expect(runEnsurePasskeysEnabled()->getContent())->toBe('passed');
    });

    it('aborts 404 when the flag is off', function () {
        config(['homie.passkeys_enabled' => false, 'homie.demo_mode' => false]);

        try {
            runEnsurePasskeysEnabled();
            $this->fail('Expected a 404 HttpException.');
        } catch (HttpException $e) {
            expect($e->getStatusCode())->toBe(404);
        }
    });

    it('aborts 404 in demo mode', function () {
        config(['homie.passkeys_enabled' => true, 'homie.demo_mode' => true]);

        try {
            runEnsurePasskeysEnabled();
            $this->fail('Expected a 404 HttpException.');
        } catch (HttpException $e) {
            expect($e->getStatusCode())->toBe(404);
        }
    });

    it('is attached to the package passkey routes through config', function () {
        expect(config('passkeys.middleware'))->toContain('web')->toContain(EnsurePasskeysEnabled::class);

        foreach (['passkey.login-options', 'passkey.login', 'passkey.registration-options', 'passkey.store', 'passkey.destroy'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);

            expect($route)->not->toBeNull()
                ->and($route?->gatherMiddleware())->toContain(EnsurePasskeysEnabled::class);
        }
    });
});

describe('relying party configuration', function () {
    it('binds passkeys to the host of APP_URL', function () {
        expect(config('passkeys.relying_party_id'))->toBe(parse_url((string) config('app.url'), PHP_URL_HOST))
            ->toBe('localhost')
            ->and(config('passkeys.allowed_origins'))->toBe([config('app.url')])
            ->toBe(['http://localhost']);
    });

    it('derives the relying party from a configured APP_URL', function () {
        [$exit, $out, $err] = runInChildApp(
            "\$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); echo json_encode([config('passkeys.relying_party_id'), config('passkeys.allowed_origins')]);",
            ['APP_URL' => 'https://homie.example.test'],
        );

        expect($exit)->toBe(0, $err)
            ->and(json_decode($out, true))->toBe(['homie.example.test', ['https://homie.example.test']]);
    });
});
