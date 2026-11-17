<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\PasskeyAuthenticatable;

/*
 * Intent: the User model is a laravel/passkeys PasskeyUser with a passkeys() has-many relation,
 * and the passkeys table has the documented shape and constraints (fk cascade, unique credential
 * id). Fixtures go through the table directly, so these tests do not depend on a passkey factory.
 * ASSUMPTION: the related model is Laravel\Passkeys\Passkey (laravel/passkeys ^0.2.0).
 * Homie's users table has no email verification requirement; the user is created through the factory.
 */

test('the user model implements the PasskeyUser contract and uses the trait', function (): void {
    expect(User::factory()->make())->toBeInstanceOf(PasskeyUser::class)
        ->and(class_uses_recursive(User::class))->toHaveKey(PasskeyAuthenticatable::class);
});

test('passkeys() is a has-many relation of Passkey models', function (): void {
    $user = User::factory()->create();

    expect($user->passkeys())->toBeInstanceOf(HasMany::class)
        ->and($user->passkeys()->getRelated())->toBeInstanceOf(Passkey::class)
        ->and($user->passkeys()->getForeignKeyName())->toBe('user_id');
});

test('passkeys() returns only the user\'s own passkeys', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $a = insertPasskey($user, ['name' => 'Laptop']);
    $b = insertPasskey($user, ['name' => 'Phone']);
    insertPasskey($other, ['name' => 'Foreign']);

    expect($user->passkeys()->pluck('id')->sort()->values()->all())->toBe([$a, $b])
        ->and($user->passkeys()->count())->toBe(2)
        ->and($other->passkeys()->count())->toBe(1);
});

test('a user without passkeys has an empty relation', function (): void {
    $user = User::factory()->create();

    expect($user->passkeys)->toHaveCount(0)
        ->and($user->hasPasskeysEnabled())->toBeFalse();
});

test('hasPasskeysEnabled follows stored passkeys', function (): void {
    $user = User::factory()->create();
    insertPasskey($user);

    expect($user->hasPasskeysEnabled())->toBeTrue();
});

test('the credential column is decoded to an array and last_used_at to a date', function (): void {
    $user = User::factory()->create();
    insertPasskey($user, [
        'credential' => json_encode(['aaguid' => 'abc', 'counter' => 3], JSON_THROW_ON_ERROR),
        'last_used_at' => now(),
    ]);

    $passkey = $user->passkeys()->firstOrFail();

    expect($passkey->credential)->toBe(['aaguid' => 'abc', 'counter' => 3])
        ->and($passkey->last_used_at)->toBeInstanceOf(DateTimeInterface::class);
});

test('the passkey user handle is stable per user and different between users', function (): void {
    $a = User::factory()->create();
    $b = User::factory()->create();

    expect($a->getPasskeyUserHandle())->toBe($a->fresh()->getPasskeyUserHandle())
        ->and($a->getPasskeyUserHandle())->not->toBe($b->getPasskeyUserHandle())
        ->and(strlen((string) $a->getPasskeyUserHandle()))->toBe(32);
});

describe('passkeys table', function (): void {
    test('has the documented columns', function (): void {
        expect(Schema::hasTable('passkeys'))->toBeTrue()
            ->and(Schema::hasColumns('passkeys', [
                'id', 'user_id', 'name', 'credential_id', 'credential', 'last_used_at', 'created_at', 'updated_at',
            ]))->toBeTrue();
    });

    test('deleting a user cascades to their passkeys only', function (): void {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $gone = insertPasskey($user);
        $kept = insertPasskey($other);

        $user->delete();

        $this->assertDatabaseMissing('passkeys', ['id' => $gone]);
        $this->assertDatabaseHas('passkeys', ['id' => $kept]);
    });

    test('credential ids are unique', function (): void {
        $user = User::factory()->create();
        insertPasskey($user, ['credential_id' => 'duplicate-id']);

        expect(fn (): int => insertPasskey(User::factory()->create(), ['credential_id' => 'duplicate-id']))
            ->toThrow(QueryException::class);

        expect(DB::table('passkeys')->where('credential_id', 'duplicate-id')->count())->toBe(1);
    });

    test('a passkey cannot point at a user that does not exist', function (): void {
        $ghost = new User;
        $ghost->id = 987654;

        expect(Schema::hasTable('passkeys'))->toBeTrue();
        expect(fn (): int => insertPasskey($ghost))->toThrow(QueryException::class);
    });
});
