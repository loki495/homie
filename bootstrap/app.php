<?php

declare(strict_types=1);

use App\Http\Middleware\AutoLoginForTrustedRequests;
use App\Http\Middleware\FrameAncestors;
use App\Http\Middleware\RequireAuthentication;
use App\Http\Middleware\ResolveDemoDatabase;
use App\Http\Middleware\StartSessionWithoutWidgetWrites;
use App\Http\Middleware\UseStaticAssetsForRemoteHost;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Log;
use Webauthn\Exception\WebauthnException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Trust the Traefik reverse proxy so $request->ip() resolves the real
        // client IP from X-Forwarded-For instead of Traefik's own docker-network IP.
        // No longer load-bearing for security: CSRF used to be waived for
        // private-range IPs, which made a spoofable header the only thing
        // standing between a request and an unprotected POST. That bypass is
        // gone (see SESSION_SAME_SITE in .env.example) and Laravel's normal
        // token check now runs on every request, so this only affects the
        // accuracy of logged/reported client IPs. With '*', $request->ip() is
        // client-controllable, so never use it for a trust decision (auto-login
        // reads REMOTE_ADDR for that).
        //
        // TRUSTED_PROXIES narrows that: a comma list of addresses/CIDRs, or '*' (the
        // default, also for a blank value) to keep existing deployments unchanged. WebAuthn
        // needs the forwarded https scheme and host to match APP_URL, so list your proxy.
        // This callback runs before Laravel loads .env, so load it here (a no-op when
        // the variables are already set or the configuration is cached).
        (new LoadEnvironmentVariables)->bootstrap(app());

        $trustedProxies = array_values(array_filter(array_map(trim(...), explode(',', (string) Env::get('TRUSTED_PROXIES', '*')))));

        $middleware->trustProxies(at: $trustedProxies === [] || in_array('*', $trustedProxies, true) ? '*' : $trustedProxies);

        $middleware->prependToGroup('web', UseStaticAssetsForRemoteHost::class);
        $middleware->prependToGroup('web', FrameAncestors::class);

        // Must run before StartSession, not just before RequireAuthentication:
        // the session handler holds the DB connection it resolved at
        // construction, and DB::purge('sqlite') cannot reach that reference, so
        // appended, the session is saved to the pre-repoint database and login
        // bounces back to /login. Livewire::test() skips the middleware
        // pipeline; tests/Browser/AuthenticationTest.php covers the ordering.
        $middleware->prependToGroup('web', ResolveDemoDatabase::class);

        // Read-only card widget updates must not save the session: the database driver does not
        // lock, so a slow one finishing late would erase newer session data (see the class).
        $middleware->web(replace: [StartSession::class => StartSessionWithoutWidgetWrites::class]);

        // RequireAuthentication needs Auth::guard()->check(), which needs the
        // session already started - stays appended (after StartSession).
        // Auto-login (demo mode + opt-in only) must land before the auth gate below.
        $middleware->appendToGroup('web', AutoLoginForTrustedRequests::class);
        $middleware->appendToGroup('web', RequireAuthentication::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Replaces Laravel's default (expectsJson), so keep that as well: the passkey
        // endpoints are called with fetch() and need JSON validation errors, not a redirect.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // A rejected WebAuthn ceremony (forged, replayed or malformed assertion) is expected
        // input from a client, not a server fault: answer a handled 422 instead of a 500.
        $exceptions->dontReport(WebauthnException::class);

        $exceptions->render(function (WebauthnException $e, Request $request) {
            if (! $request->routeIs('passkey.*')) {
                return null;
            }

            Log::warning('Passkey ceremony rejected.', ['exception' => $e::class, 'message' => $e->getMessage()]);

            $message = __('Passkey verification failed. Please try again.');

            return $request->expectsJson()
                ? response()->json(['message' => $message, 'errors' => ['credential' => [$message]]], 422)
                : back()->withErrors(['credential' => $message]);
        });
    })->create();
