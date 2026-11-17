<?php

declare(strict_types=1);

use App\Models\User;
use Tests\TestCase;

/**
 * Intent: the standalone Security page, GET /security, route name `security` (Contract 7b). It is where
 * the Livewire component `passkey-manager` lives.
 *
 * AMENDMENT reason: the package keeps the passkey registration challenge in the session, which has no
 * locking on the database driver. On the dashboard the lazy card widgets and the 10 s poll are
 * concurrent Livewire requests that save an older session payload and wipe it, so registration failed
 * with 422 "Passkey registration session expired". The page therefore must hold no lazy dashboard
 * widget and no polling.
 *
 * Access: a guest is redirected to the login page (RequireAuthentication); a signed-in user sees the
 * page; it answers 404 when PasskeyFeature is off (EnsurePasskeysEnabled, checked per request); demo
 * mode is covered by the PasskeyFeature unit test, not over HTTP (ResolveDemoDatabase repoints the
 * database).
 * Content: the passkey-manager component (the user's own passkeys or `No passkeys yet`, the
 * `Add passkey` control), a `Back to dashboard` link to the dashboard (route('home') or '/'), the theme
 * script and the page shell (same style as confirm-password). No `wire:poll`, and none of the card
 * widgets (card-api-widget, card-output-widget, card-trigger-widget), the dashboard or the sidebar.
 *
 * ASSUMPTION: the theme script is recognizable by the localStorage key `homie-theme`, as on the login
 * and dashboard pages.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();
    config(['homie.passkeys_enabled' => true, 'homie.demo_mode' => false]);
});

it('lives at /security under the name security', function (): void {
    expect(route('security', absolute: false))->toBe('/security');
});

describe('access', function (): void {
    it('redirects a guest to the login page', function (): void {
        /** @var TestCase $this */
        $this->get('/security')->assertRedirect(route('login'));
    });

    it('shows the page to a signed-in user', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->get('/security')
            ->assertOk()
            ->assertSeeLivewire('passkey-manager');
    });

    it('answers 404 to a signed-in user when passkeys are disabled', function (): void {
        /** @var TestCase $this */
        config(['homie.passkeys_enabled' => false]);

        $this->actingAs(User::factory()->create())->get('/security')->assertNotFound();
    });

    it('evaluates the switch per request', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());

        config(['homie.passkeys_enabled' => false]);
        $this->get('/security')->assertNotFound();

        config(['homie.passkeys_enabled' => true]);
        $this->get('/security')->assertOk();
    });
});

describe('content', function (): void {
    it('lists the user\'s own passkeys and the Add passkey control', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        insertPasskey($user, ['name' => 'Work laptop']);
        insertPasskey(User::factory()->create(), ['name' => 'Someone else laptop']);

        $this->actingAs($user)
            ->get('/security')
            ->assertOk()
            ->assertSee('Work laptop')
            ->assertDontSee('Someone else laptop')
            ->assertDontSee('No passkeys yet')
            ->assertSee('Add passkey');
    });

    it('shows the empty state for a user without passkeys', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->get('/security')
            ->assertOk()
            ->assertSee('No passkeys yet');
    });

    it('has a Back to dashboard link to the dashboard', function (): void {
        /** @var TestCase $this */
        $html = (string) $this->actingAs(User::factory()->create())->get('/security')->assertOk()->assertSee('Back to dashboard')->getContent();

        expect($html)->toMatch('#<a\b[^>]*href="('.preg_quote(url('/'), '#').'/?|/)"[^>]*>\s*(<[^>]+>\s*)*[^<]*Back to dashboard#');
    });

    it('carries the theme script and the page shell', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->get('/security')
            ->assertOk()
            ->assertSee('homie-theme', false)
            ->assertSee('<!DOCTYPE html>', false)
            ->assertSee('</html>', false);
    });
});

describe('race guard: nothing that can overwrite the session challenge', function (): void {
    it('has no polling', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->get('/security')
            ->assertOk()
            ->assertDontSee('wire:poll', false);
    });

    it('contains no card widget, dashboard or sidebar component', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/security')->assertOk();

        foreach (['card-api-widget', 'card-output-widget', 'card-trigger-widget', 'dashboard', 'sidebar'] as $component) {
            $this->actingAs($user)->get('/security')->assertSeeLivewire('passkey-manager')->assertDontSeeLivewire($component);
        }

        expect((string) $response->getContent())
            ->not->toContain('card-api-widget')
            ->not->toContain('card-output-widget')
            ->not->toContain('card-trigger-widget');
    });
});
