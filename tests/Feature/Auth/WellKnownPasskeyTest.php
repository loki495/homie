<?php

declare(strict_types=1);

use App\Models\User;
use Tests\TestCase;

/**
 * Intent: the passkey endpoints discovery document at /.well-known/passkey-endpoints (Contract 8a),
 * route name well-known.passkeys. It is public JSON {enroll, manage}, both route('security') =
 * url('/security'), the standalone Security page that holds the passkey manager. AMENDMENT: both were
 * url('/') while the manager sat in the dashboard sidebar; it moved out because the dashboard's
 * concurrent Livewire requests overwrote the registration challenge in the session. The document is
 * read-only (GET) and answers 404 when PasskeyFeature is off. Demo mode is covered by the
 * PasskeyFeature unit test, not over HTTP.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();
    config(['homie.passkeys_enabled' => true, 'homie.demo_mode' => false]);
});

it('is named well-known.passkeys and lives at the well-known path', function (): void {
    expect(route('well-known.passkeys', absolute: false))->toBe('/.well-known/passkey-endpoints');
});

it('serves enroll and manage as the application root to a guest', function (): void {
    /** @var TestCase $this */
    $this->assertGuest();

    $this->getJson('/.well-known/passkey-endpoints')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertExactJson(['enroll' => url('/security'), 'manage' => url('/security')]);
});

it('serves a non-json guest request too, without a login redirect', function (): void {
    /** @var TestCase $this */
    $this->get('/.well-known/passkey-endpoints')
        ->assertOk()
        ->assertJson(['enroll' => url('/security'), 'manage' => url('/security')]);
});

it('is served to a signed-in user as well', function (): void {
    /** @var TestCase $this */
    $this->actingAs(User::factory()->create())
        ->getJson('/.well-known/passkey-endpoints')
        ->assertOk()
        ->assertExactJson(['enroll' => url('/security'), 'manage' => url('/security')]);
});

it('only answers GET', function (): void {
    /** @var TestCase $this */
    $this->postJson('/.well-known/passkey-endpoints')->assertStatus(405);
});

it('answers 404 when the feature is off', function (): void {
    /** @var TestCase $this */
    config(['homie.passkeys_enabled' => false]);

    $this->getJson('/.well-known/passkey-endpoints')->assertNotFound();
    $this->actingAs(User::factory()->create())->getJson('/.well-known/passkey-endpoints')->assertNotFound();
});
