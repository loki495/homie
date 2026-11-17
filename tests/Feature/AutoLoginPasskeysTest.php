<?php

declare(strict_types=1);

use App\Models\User;
use Tests\TestCase;

/**
 * Intent: the opt-in owner auto-login (AutoLoginForTrustedRequests, see AutoLoginTest) keeps working,
 * and keeps its safety properties, now that passkeys are installed and the passkey routes sit behind
 * the same web middleware (Contract 11). A LAN peer, also one behind a trusted docker proxy (172.16.0.0/12), or the
 * Cloudflare Access owner header signs the owner in; a spoofed X-Forwarded-For from a public (or
 * untrusted) peer does not; an auto-logged-in request to the guest-only passkey endpoints is
 * redirected, never a 500; a Cloudflare-routed request without an Access identity stays a guest and
 * can still fetch passkey login options; every other passkey route is unreachable to a guest.
 * Config keys: homie.auto_login_lan, homie.auto_login_email, homie.auto_login_owner_email.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();
    config(['homie.passkeys_enabled' => true, 'homie.demo_mode' => false]);

    User::factory()->create(['email' => 'owner@example.com']);
    config(['homie.auto_login_lan' => true, 'homie.auto_login_email' => 'owner@example.com']);
});

describe('signing the owner in', function (): void {
    it('still signs the owner in for a direct LAN request', function (): void {
        /** @var TestCase $this */
        $this->call('GET', '/', server: ['REMOTE_ADDR' => '192.168.1.50'])->assertOk();

        $this->assertAuthenticated();
        expect(auth()->user()?->email)->toBe('owner@example.com');
    });

    it('signs the owner in for a LAN client forwarded by a trusted docker proxy', function (): void {
        /** @var TestCase $this */
        $this->call('GET', '/', server: ['REMOTE_ADDR' => '172.18.0.17', 'HTTP_X_FORWARDED_FOR' => '192.168.1.50'])->assertOk();

        $this->assertAuthenticated();
    });

    it('signs the owner in when Cloudflare Access asserts the owner email', function (): void {
        /** @var TestCase $this */
        config(['homie.auto_login_lan' => false, 'homie.auto_login_owner_email' => 'me@example.com']);

        $this->withHeaders(['CF-Connecting-IP' => '1.2.3.4', 'Cf-Access-Authenticated-User-Email' => 'me@example.com'])
            ->get('/')
            ->assertOk();

        $this->assertAuthenticated();
    });

    it('does not sign in on a mismatching Cloudflare Access email', function (): void {
        /** @var TestCase $this */
        config(['homie.auto_login_lan' => false, 'homie.auto_login_owner_email' => 'me@example.com']);

        $this->withHeaders(['CF-Connecting-IP' => '1.2.3.4', 'Cf-Access-Authenticated-User-Email' => 'other@example.com'])
            ->get('/')
            ->assertRedirect('/login');

        $this->assertGuest();
    });

    it('ignores a spoofed X-Forwarded-For from an untrusted public peer', function (): void {
        /** @var TestCase $this */
        $this->call('GET', '/', server: ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '192.168.1.50'])
            ->assertRedirect('/login');

        $this->assertGuest();
    });

    it('ignores a spoofed X-Forwarded-For from a peer just outside the trusted docker range', function (): void {
        /** @var TestCase $this */
        $this->call('GET', '/', server: ['REMOTE_ADDR' => '172.32.0.1', 'HTTP_X_FORWARDED_FOR' => '192.168.1.50'])
            ->assertRedirect('/login');

        $this->assertGuest();
    });
});

describe('guest-only passkey endpoints for an auto-logged-in request', function (): void {
    it('redirects the options request instead of failing', function (): void {
        /** @var TestCase $this */
        $response = $this->call('GET', route('passkey.login-options'), server: ['REMOTE_ADDR' => '192.168.1.50']);

        $response->assertRedirect('/');
        $this->assertAuthenticated();
    });

    it('redirects the login post instead of failing', function (): void {
        /** @var TestCase $this */
        $response = $this->call('POST', route('passkey.login'), forgedPasskeyAssertion(), server: ['REMOTE_ADDR' => '192.168.1.50']);

        $response->assertRedirect('/');
        $this->assertAuthenticated();
    });
});

describe('guests without an auto-login identity', function (): void {
    it('keeps a Cloudflare-routed request without an Access identity a guest and gives it login options', function (): void {
        /** @var TestCase $this */
        $this->call('GET', route('passkey.login-options'), server: [
            'REMOTE_ADDR' => '192.168.1.50',
            'HTTP_CF_CONNECTING_IP' => '1.2.3.4',
            'HTTP_CF_RAY' => 'abc123-AMS',
            'HTTP_ACCEPT' => 'application/json',
        ])->assertOk()->assertJsonStructure(['options' => ['challenge', 'rpId']]);

        $this->assertGuest();
    });

    it('shows a Cloudflare-routed guest the login page with the passkey button', function (): void {
        /** @var TestCase $this */
        $this->call('GET', route('login'), server: ['REMOTE_ADDR' => '192.168.1.50', 'HTTP_CF_RAY' => 'abc123-AMS'])
            ->assertOk()
            ->assertSee('Sign in with a passkey');

        $this->assertGuest();
    });

    it('does not let a public guest reach the management endpoints', function (): void {
        /** @var TestCase $this */
        $id = insertPasskey(User::query()->where('email', 'owner@example.com')->firstOrFail());
        $server = ['REMOTE_ADDR' => '203.0.113.9'];

        $this->call('GET', route('passkey.registration-options'), server: $server)->assertRedirect(route('login'));
        $this->call('POST', route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Evil'], server: $server)->assertRedirect(route('login'));
        $this->call('DELETE', route('passkey.destroy', $id), server: $server)->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });
});
