<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Mockery\MockInterface;
use Tests\TestCase;
use Webauthn\Exception\WebauthnException;

/**
 * Intent: access rules and handled failures of the package's management endpoints
 * passkey.registration-options (GET), passkey.store (POST) and passkey.destroy (DELETE).
 *
 * Guests are turned away (redirect to the login page, or 401 for JSON; the Contract allows either,
 * Contract 4) and nothing is created or deleted. A signed-in user without a recent password
 * confirmation is sent to password.confirm (HTML) or gets 423 (JSON, the framework's answer for the
 * password.confirm middleware); the data stays untouched. With confirmedSession() the endpoints work:
 * options are bound to the APP_URL host, a forged or malformed attestation is a handled 422 with
 * errors.credential and creates nothing, a user can delete their own passkey but never another
 * user's (403 or 404, the row stays). A WebauthnException on a passkey.* route is rendered as a 422
 * (JSON: message + errors.credential; HTML: redirect back with a credential error) and is not
 * reported (Contract 10). All endpoints answer 404 when PasskeyFeature is off.
 *
 * ASSUMPTION: the user-facing answer to a missing password confirmation for JSON is Laravel's 423.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();
    config(['homie.passkeys_enabled' => true, 'homie.demo_mode' => false]);
});

describe('guests', function (): void {
    it('are turned away from registration options', function (): void {
        /** @var TestCase $this */
        $this->get(route('passkey.registration-options'))->assertRedirect(route('login'));

        $json = $this->getJson(route('passkey.registration-options'));
        expect($json->status())->toBeIn([302, 401]);
        if ($json->status() === 302) {
            $json->assertRedirect(route('login'));
        }
    });

    it('cannot store a passkey', function (): void {
        /** @var TestCase $this */
        $response = $this->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Evil']);

        expect($response->status())->toBeIn([302, 401]);
        expect(DB::table('passkeys')->count())->toBe(0);
    });

    it('cannot delete a passkey', function (): void {
        /** @var TestCase $this */
        $id = insertPasskey(User::factory()->create());

        expect($this->deleteJson(route('passkey.destroy', $id))->status())->toBeIn([302, 401]);
        $this->delete(route('passkey.destroy', $id))->assertRedirect(route('login'));

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });
});

describe('signed-in users without a recent password confirmation', function (): void {
    it('are sent to the password confirmation screen for registration options', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->get(route('passkey.registration-options'))
            ->assertRedirect(route('password.confirm'));
    });

    it('get 423 json for registration options', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->getJson(route('passkey.registration-options'))
            ->assertStatus(423);
    });

    it('are sent to the password confirmation screen when deleting, and the row stays', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $id = insertPasskey($user);

        $this->actingAs($user)->delete(route('passkey.destroy', $id))->assertRedirect(route('password.confirm'));
        $this->actingAs($user)->deleteJson(route('passkey.destroy', $id))->assertStatus(423);

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });

    it('cannot store a passkey', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])
            ->assertStatus(423);

        expect(DB::table('passkeys')->count())->toBe(0);
    });

    it('treat an expired confirmation as unconfirmed', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->withSession(['auth.password_confirmed_at' => time() - (int) config('auth.password_timeout', 10800) - 60])
            ->getJson(route('passkey.registration-options'))
            ->assertStatus(423);
    });
});

describe('registration options', function (): void {
    it('are returned as json to a confirmed user, bound to the APP_URL host', function (): void {
        /** @var TestCase $this */
        $response = $this->actingAs(User::factory()->create())
            ->withSession(confirmedSession())
            ->getJson(route('passkey.registration-options'))
            ->assertOk()
            ->assertJsonStructure(['options' => ['challenge', 'rp' => ['id'], 'user']]);

        expect($response->json('options.rp.id'))->toBe('localhost');
    });

    it('exclude credentials the user already registered', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        insertPasskey($user, ['credential_id' => 'AAAA']);

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->getJson(route('passkey.registration-options'))
            ->assertOk()
            ->assertJsonCount(1, 'options.excludeCredentials');
    });
});

describe('storing a passkey with invalid input', function (): void {
    afterEach(function (): void {
        expect(DB::table('passkeys')->count())->toBe(0);
    });

    it('rejects an empty body', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->withSession(confirmedSession())
            ->postJson(route('passkey.store'), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'credential']);
    });

    it('rejects a missing name', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->withSession(confirmedSession())
            ->postJson(route('passkey.store'), forgedPasskeyAssertion())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    });

    it('rejects an oversized name', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->withSession(confirmedSession())
            ->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => str_repeat('a', 256)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    });

    it('rejects a credential of the wrong type', function (): void {
        /** @var TestCase $this */
        $payload = forgedPasskeyAssertion() + ['name' => 'Laptop'];
        $payload['credential']['type'] = 'password';

        $this->actingAs(User::factory()->create())
            ->withSession(confirmedSession())
            ->postJson(route('passkey.store'), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential.type']);
    });

    it('rejects a submission when no registration options were issued', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->withSession(confirmedSession())
            ->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);
    });

    it('rejects a forged attestation after options were issued, as a handled 422', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())->withSession(confirmedSession());

        $this->getJson(route('passkey.registration-options'))->assertOk();

        $this->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);
    });
});

describe('a WebauthnException on a passkey route', function (): void {
    it('is rendered as a handled 422 with errors.credential for json and not reported', function (): void {
        /** @var TestCase $this */
        Exceptions::fake();
        $this->mock(StorePasskey::class, function (MockInterface $mock): void {
            $mock->shouldReceive('__invoke')->once()->andThrow(new WebauthnException('The attestation is invalid.'));
        });

        $this->actingAs(User::factory()->create())->withSession(confirmedSession());
        $this->getJson(route('passkey.registration-options'))->assertOk();

        $this->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential'])
            ->assertJsonStructure(['message', 'errors' => ['credential']]);

        expect(DB::table('passkeys')->count())->toBe(0);
        Exceptions::assertNotReported(WebauthnException::class);
    });

    it('redirects back with a credential error for a non-json request', function (): void {
        /** @var TestCase $this */
        Exceptions::fake();
        $this->mock(StorePasskey::class, function (MockInterface $mock): void {
            $mock->shouldReceive('__invoke')->once()->andThrow(new WebauthnException('The attestation is invalid.'));
        });

        $this->actingAs(User::factory()->create())->withSession(confirmedSession());
        $this->getJson(route('passkey.registration-options'))->assertOk();

        $this->from(url('/'))
            ->post(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])
            ->assertRedirect(url('/'))
            ->assertSessionHasErrors('credential');

        Exceptions::assertNotReported(WebauthnException::class);
    });
});

describe('deleting a passkey', function (): void {
    it('removes the user\'s own passkey and leaves the others alone', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $gone = insertPasskey($user);
        $kept = insertPasskey($user);

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->deleteJson(route('passkey.destroy', $gone))
            ->assertOk();

        $this->assertDatabaseMissing('passkeys', ['id' => $gone]);
        $this->assertDatabaseHas('passkeys', ['id' => $kept]);
    });

    it('refuses to delete another user\'s passkey', function (): void {
        /** @var TestCase $this */
        $attacker = User::factory()->create();
        $victim = User::factory()->create();
        $victimPasskey = insertPasskey($victim);

        $response = $this->actingAs($attacker)
            ->withSession(confirmedSession())
            ->deleteJson(route('passkey.destroy', $victimPasskey));

        expect($response->status())->toBeIn([403, 404]);
        $this->assertDatabaseHas('passkeys', ['id' => $victimPasskey, 'user_id' => $victim->id]);
    });

    it('answers 404 for a passkey that does not exist', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->withSession(confirmedSession())
            ->deleteJson(route('passkey.destroy', 999999))
            ->assertNotFound();
    });
});

describe('feature switch', function (): void {
    it('answers 404 on every management endpoint when the feature is off', function (): void {
        /** @var TestCase $this */
        config(['homie.passkeys_enabled' => false]);
        $user = User::factory()->create();
        $id = insertPasskey($user);

        $this->actingAs($user)->withSession(confirmedSession());

        $this->getJson(route('passkey.registration-options'))->assertNotFound();
        $this->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])->assertNotFound();
        $this->deleteJson(route('passkey.destroy', $id))->assertNotFound();

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });
});
