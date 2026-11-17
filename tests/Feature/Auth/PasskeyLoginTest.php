<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Mockery\MockInterface;
use Tests\TestCase;
use Webauthn\Exception\WebauthnException;

/**
 * Intent: the two guest endpoints of passkey sign-in, passkey.login-options (GET) and
 * passkey.login (POST), as served by laravel/passkeys behind homie's RequireAuthentication gate.
 *
 * Happy path: a guest reaches the options endpoint (RequireAuthentication must exempt both routes,
 * Contract 4) and gets browser-ready JSON bound to the APP_URL host (rpId = localhost in tests) with
 * the challenge stored in the session.
 * Sad paths: every malformed, forged or session-less assertion is a handled 422 JSON answer with
 * errors.credential (never a 500, never a login); the non-JSON variant redirects back with a
 * credential error; a WebauthnException thrown by the verifier is rendered as that same 422 and is not
 * reported (Contract 10); signed-in users are redirected by the guest-only middleware; the package
 * throttle (6 per minute) answers 429; both routes answer 404 when PasskeyFeature is off (checked per
 * request). Demo mode is not exercised over HTTP, because a demo-mode request repoints the database
 * (ResolveDemoDatabase); the demo switch itself is covered in tests/Unit/Support/PasskeyFeatureTest.php.
 *
 * No real WebAuthn ceremony runs under Pest; only rejection paths can be proven here.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();
    config(['homie.passkeys_enabled' => true, 'homie.demo_mode' => false]);
});

describe('login options endpoint', function (): void {
    it('returns json options whose rpId is the host of APP_URL, to a guest', function (): void {
        /** @var TestCase $this */
        $this->assertGuest();

        $response = $this->getJson(route('passkey.login-options'))
            ->assertOk()
            ->assertJsonStructure(['options' => ['challenge', 'rpId']]);

        expect($response->json('options.rpId'))->toBe('localhost')
            ->and($response->json('options.challenge'))->toBeString()->not->toBe('');
    });

    it('stores the challenge in the session', function (): void {
        /** @var TestCase $this */
        $this->getJson(route('passkey.login-options'))->assertOk();

        expect(session('passkey.verification_options'))->not->toBeNull();
    });

    it('issues a fresh challenge on every request', function (): void {
        /** @var TestCase $this */
        $first = $this->getJson(route('passkey.login-options'))->assertOk()->json('options.challenge');
        $second = $this->getJson(route('passkey.login-options'))->assertOk()->json('options.challenge');

        expect($first)->not->toBe($second);
    });

    it('is reachable by a plain (non-json) guest request without being sent to the login page', function (): void {
        /** @var TestCase $this */
        $this->get(route('passkey.login-options'))->assertOk();
    });

    it('redirects an already signed-in user instead of issuing options', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();

        $this->actingAs($user)->getJson(route('passkey.login-options'))->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
    });
});

describe('login with an invalid assertion', function (): void {
    it('rejects an empty body with a validation error for the guest', function (): void {
        /** @var TestCase $this */
        $this->postJson(route('passkey.login'), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);

        $this->assertGuest();
    });

    it('rejects a credential missing its id', function (): void {
        /** @var TestCase $this */
        $payload = forgedPasskeyAssertion();
        unset($payload['credential']['id']);

        $this->postJson(route('passkey.login'), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential.id']);

        $this->assertGuest();
    });

    it('rejects a credential whose type is not public-key', function (): void {
        /** @var TestCase $this */
        $payload = forgedPasskeyAssertion();
        $payload['credential']['type'] = 'password';

        $this->postJson(route('passkey.login'), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential.type']);

        $this->assertGuest();
    });

    it('rejects a credential that is not an array', function (): void {
        /** @var TestCase $this */
        $this->postJson(route('passkey.login'), ['credential' => 'nope'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);

        $this->assertGuest();
    });

    it('rejects an assertion when no options were issued first', function (): void {
        /** @var TestCase $this */
        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential'])
            ->assertJsonStructure(['message', 'errors' => ['credential']]);

        $this->assertGuest();
    });

    it('rejects a forged assertion for an unknown credential after options were issued', function (): void {
        /** @var TestCase $this */
        $this->getJson(route('passkey.login-options'))->assertOk();

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);

        $this->assertGuest();
    });

    it('handles a forged assertion that names a real stored credential as a 422 and records no use', function (): void {
        /** @var TestCase $this */
        Exceptions::fake();

        $user = User::factory()->create();
        insertPasskey($user, ['credential_id' => 'AAAA']);

        $this->getJson(route('passkey.login-options'))->assertOk();

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion('AAAA'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);

        $this->assertGuest();
        $this->assertDatabaseHas('passkeys', ['user_id' => $user->id, 'credential_id' => 'AAAA', 'last_used_at' => null]);
        Exceptions::assertNotReported(WebauthnException::class);
    });

    it('renders a WebauthnException from the verifier as a handled 422 and does not report it', function (): void {
        /** @var TestCase $this */
        Exceptions::fake();
        $this->mock(VerifyPasskey::class, function (MockInterface $mock): void {
            $mock->shouldReceive('__invoke')->once()->andThrow(new WebauthnException('The assertion is invalid.'));
        });

        $this->getJson(route('passkey.login-options'))->assertOk();

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential'])
            ->assertJsonStructure(['message', 'errors' => ['credential']]);

        $this->assertGuest();
        Exceptions::assertNotReported(WebauthnException::class);
    });

    it('options are single use, a replayed submission is rejected', function (): void {
        /** @var TestCase $this */
        $this->getJson(route('passkey.login-options'))->assertOk();

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertStatus(422);
        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);

        $this->assertGuest();
    });

    it('answers a non-json form post with a redirect back and a credential error', function (): void {
        /** @var TestCase $this */
        $this->from(url('/login'))
            ->post(route('passkey.login'), forgedPasskeyAssertion())
            ->assertRedirect(url('/login'))
            ->assertSessionHasErrors('credential');

        $this->assertGuest();
    });

    it('redirects an already signed-in user posting instead of failing', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('passkey.login'), forgedPasskeyAssertion())->assertRedirect('/');
        $this->actingAs($user)->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
    });
});

describe('throttle', function (): void {
    it('answers the login post with 429 after six requests a minute', function (): void {
        /** @var TestCase $this */
        for ($i = 0; $i < 6; $i++) {
            $this->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertStatus(422);
        }

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertStatus(429);

        $this->assertGuest();
    });

    it('answers the options endpoint with 429 after six requests a minute', function (): void {
        /** @var TestCase $this */
        for ($i = 0; $i < 6; $i++) {
            $this->getJson(route('passkey.login-options'))->assertOk();
        }

        $this->getJson(route('passkey.login-options'))->assertStatus(429);
    });
});

describe('feature switch', function (): void {
    it('answers 404 on the options endpoint when the feature is off, even for a guest', function (): void {
        /** @var TestCase $this */
        config(['homie.passkeys_enabled' => false]);

        $this->getJson(route('passkey.login-options'))->assertNotFound();
        $this->get(route('passkey.login-options'))->assertNotFound();
    });

    it('answers 404 on the login post when the feature is off', function (): void {
        /** @var TestCase $this */
        config(['homie.passkeys_enabled' => false]);

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertNotFound();
        $this->post(route('passkey.login'), forgedPasskeyAssertion())->assertNotFound();

        $this->assertGuest();
    });

    it('evaluates the switch per request, not once at boot', function (): void {
        /** @var TestCase $this */
        config(['homie.passkeys_enabled' => false]);
        $this->getJson(route('passkey.login-options'))->assertNotFound();

        config(['homie.passkeys_enabled' => true]);
        $this->getJson(route('passkey.login-options'))->assertOk();
    });
});
