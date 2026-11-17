<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Intent: the password confirmation screen that the package's `password.confirm` middleware sends
 * users to before managing passkeys (Contract 5).
 *
 * Page: GET /confirm-password, route name password.confirm, requires a signed-in user (a guest goes
 * to the login page), shows the Livewire component `confirm-password`.
 * Component: a wrong password gives a validation error on `password` and leaves the session key
 * auth.password_confirmed_at untouched; the right password sets it to time() and redirects to the
 * intended URL (default '/'); the attempts are throttled like the login: 5 failed attempts per
 * user+IP per 60 seconds, the 6th is blocked with a throttle error even with the right password, and
 * another user is not locked out by it.
 *
 * ASSUMPTIONS (the Contract names neither): the public property is `password` and the submit method
 * is `confirmPassword()` (the Laravel starter kit's names); the validation and throttle errors are
 * attached to the `password` field; only failed attempts count towards the throttle and a success
 * clears the counter (as in the login component).
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();
});

describe('page', function (): void {
    it('lives at /confirm-password under the name password.confirm', function (): void {
        expect(route('password.confirm', absolute: false))->toBe('/confirm-password');
    });

    it('redirects a guest to the login page', function (): void {
        /** @var TestCase $this */
        $this->get('/confirm-password')->assertRedirect(route('login'));
    });

    it('shows the confirmation form to a signed-in user', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create())
            ->get('/confirm-password')
            ->assertOk()
            ->assertSeeLivewire('confirm-password');
    });
});

describe('confirming', function (): void {
    it('rejects a wrong password and leaves the confirmation untouched', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create(['password' => Hash::make('correct-password')]);
        $this->actingAs($user);
        $stale = time() - 100;
        session(['auth.password_confirmed_at' => $stale]);

        Livewire::test('confirm-password')
            ->set('password', 'wrong-password')
            ->call('confirmPassword')
            ->assertHasErrors(['password'])
            ->assertNoRedirect();

        expect(session('auth.password_confirmed_at'))->toBe($stale);
    });

    it('does not set a confirmation when none existed before', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create(['password' => Hash::make('correct-password')]));

        Livewire::test('confirm-password')
            ->set('password', 'wrong-password')
            ->call('confirmPassword')
            ->assertHasErrors(['password']);

        expect(session()->has('auth.password_confirmed_at'))->toBeFalse();
    });

    it('requires a password', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());

        Livewire::test('confirm-password')
            ->set('password', '')
            ->call('confirmPassword')
            ->assertHasErrors(['password']);

        expect(session()->has('auth.password_confirmed_at'))->toBeFalse();
    });

    it('does not accept another user\'s password', function (): void {
        /** @var TestCase $this */
        User::factory()->create(['password' => Hash::make('other-password')]);
        $this->actingAs(User::factory()->create(['password' => Hash::make('correct-password')]));

        Livewire::test('confirm-password')
            ->set('password', 'other-password')
            ->call('confirmPassword')
            ->assertHasErrors(['password']);

        expect(session()->has('auth.password_confirmed_at'))->toBeFalse();
    });

    it('records the confirmation time and redirects to the dashboard by default', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create(['password' => Hash::make('correct-password')]));
        $before = time();

        Livewire::test('confirm-password')
            ->set('password', 'correct-password')
            ->call('confirmPassword')
            ->assertHasNoErrors()
            ->assertRedirect('/');

        expect(session('auth.password_confirmed_at'))->toBeInt()->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual(time());
    });

    it('returns the user to the security page after confirming when that was the intended URL', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create(['password' => Hash::make('correct-password')]));
        session(['url.intended' => url('/security')]);

        Livewire::test('confirm-password')
            ->set('password', 'correct-password')
            ->call('confirmPassword')
            ->assertHasNoErrors()
            ->assertRedirect(url('/security'));

        expect(session()->has('auth.password_confirmed_at'))->toBeTrue();
    });

    it('redirects to the intended URL when one is stored', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create(['password' => Hash::make('correct-password')]));
        session(['url.intended' => '/some/where']);

        Livewire::test('confirm-password')
            ->set('password', 'correct-password')
            ->call('confirmPassword')
            ->assertRedirect('/some/where');

        expect(session()->has('auth.password_confirmed_at'))->toBeTrue();
    });
});

describe('throttle', function (): void {
    it('blocks the 6th attempt after five failures even with the right password', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create(['password' => Hash::make('correct-password')]));

        for ($i = 0; $i < 5; $i++) {
            Livewire::test('confirm-password')
                ->set('password', 'wrong-password')
                ->call('confirmPassword')
                ->assertHasErrors(['password']);
        }

        Livewire::test('confirm-password')
            ->set('password', 'correct-password')
            ->call('confirmPassword')
            ->assertHasErrors(['password'])
            ->assertNoRedirect();

        expect(session()->has('auth.password_confirmed_at'))->toBeFalse();
    });

    it('still accepts the right password on the 5th attempt', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create(['password' => Hash::make('correct-password')]));

        for ($i = 0; $i < 4; $i++) {
            Livewire::test('confirm-password')
                ->set('password', 'wrong-password')
                ->call('confirmPassword');
        }

        Livewire::test('confirm-password')
            ->set('password', 'correct-password')
            ->call('confirmPassword')
            ->assertHasNoErrors()
            ->assertRedirect('/');

        expect(session()->has('auth.password_confirmed_at'))->toBeTrue();
    });

    it('keeps the lockout per user, so another user can still confirm', function (): void {
        /** @var TestCase $this */
        $locked = User::factory()->create(['password' => Hash::make('correct-password')]);
        $other = User::factory()->create(['password' => Hash::make('other-correct-password')]);

        $this->actingAs($locked);
        for ($i = 0; $i < 5; $i++) {
            Livewire::test('confirm-password')->set('password', 'wrong-password')->call('confirmPassword');
        }

        $this->actingAs($other);
        Livewire::test('confirm-password')
            ->set('password', 'other-correct-password')
            ->call('confirmPassword')
            ->assertHasNoErrors()
            ->assertRedirect('/');
    });
});
