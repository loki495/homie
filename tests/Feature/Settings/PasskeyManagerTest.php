<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Intent: the `Security` tab of the Manage sidebar (Contract 7): the Livewire single-file component
 * `passkey-manager`, and the sidebar showing the tab only while PasskeyFeature::enabled().
 *
 * List: only the signed-in user's passkeys (name, created, last used), the empty state text
 * `No passkeys yet`, and the `<x-passkey-registration />` control labelled `Add passkey`, whose
 * Alpine code calls $wire.ensurePasswordConfirmed() before window.Passkeys.register.
 * Deleting: confirmDelete(int $passkeyId) selects a passkey, deletePasskey(DeletePasskey $action)
 * deletes the selected one, cancelDelete() clears the selection. The public property
 * deletingPasskeyId is locked (a client cannot set it) and null by default. Another user's passkey id
 * answers 404 and nothing is deleted. confirmDelete, deletePasskey and ensurePasswordConfirmed(): bool
 * need a password confirmation within config('auth.password_timeout', 10800) seconds in the session
 * key auth.password_confirmed_at; when it lapsed they redirect to route('password.confirm') with
 * url.intended set to '/' and change nothing; ensurePasswordConfirmed returns true when confirmed.
 *
 * ASSUMPTIONS: the `created` and `last used` values are shown in some date format the Contract does
 * not name, so the test accepts a few common formats (see passkeyDateForms()); the sidebar tab is
 * asserted by the word `Security` (absent from the sidebar today). Livewire::test() skips route
 * middleware, so the confirmation gate asserted here is the component's own check.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();
    config(['homie.passkeys_enabled' => true, 'homie.demo_mode' => false]);
});

/**
 * @return list<string> the forms a rendered date may take
 */
function passkeyDateForms(Carbon $date): array
{
    return [
        $date->diffForHumans(),
        $date->format('Y-m-d'),
        $date->format('M j, Y'),
        $date->format('F j, Y'),
        $date->format('j M Y'),
        $date->format('d M Y'),
        $date->format('d/m/Y'),
        $date->format('m/d/Y'),
        $date->format('D, M j, Y'),
        $date->toDayDateTimeString(),
        $date->toDateTimeString(),
    ];
}

function passkeyHtmlShowsDate(string $html, Carbon $date): bool
{
    foreach (passkeyDateForms($date) as $form) {
        if (str_contains($html, $form) || str_contains($html, htmlspecialchars($form))) {
            return true;
        }
    }

    return false;
}

describe('list', function (): void {
    it('shows the empty state when the user has no passkeys', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());

        Livewire::test('passkey-manager')->assertSee('No passkeys yet');
    });

    it('lists the user\'s own passkeys and drops the empty state', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        insertPasskey($user, ['name' => 'Work laptop']);
        insertPasskey($user, ['name' => 'Phone', 'last_used_at' => now()->subDay()]);
        $this->actingAs($user);

        Livewire::test('passkey-manager')
            ->assertSee('Work laptop')
            ->assertSee('Phone')
            ->assertDontSee('No passkeys yet');
    });

    it('never lists another user\'s passkeys', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        insertPasskey(User::factory()->create(), ['name' => 'Someone else laptop']);
        $this->actingAs($user);

        Livewire::test('passkey-manager')
            ->assertDontSee('Someone else laptop')
            ->assertSee('No passkeys yet');
    });

    it('shows when a passkey was created and last used', function (): void {
        /** @var TestCase $this */
        $created = Carbon::parse('2023-02-14 09:30:00');
        $used = Carbon::parse('2024-07-23 18:45:00');
        $user = User::factory()->create();
        insertPasskey($user, ['name' => 'Dated key', 'created_at' => $created, 'last_used_at' => $used]);
        $this->actingAs($user);

        $html = Livewire::test('passkey-manager')->html();

        expect(passkeyHtmlShowsDate($html, $created))->toBeTrue('created date not rendered')
            ->and(passkeyHtmlShowsDate($html, $used))->toBeTrue('last used date not rendered');
    });

    it('renders the Add passkey control that confirms the password before registering', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());

        Livewire::test('passkey-manager')
            ->assertSee('Add passkey')
            ->assertSeeHtml('ensurePasswordConfirmed')
            ->assertSeeHtml('Passkeys.register');
    });
});

describe('deleting', function (): void {
    it('has no passkey selected by default', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());

        Livewire::test('passkey-manager')->assertSet('deletingPasskeyId', null);
    });

    it('locks deletingPasskeyId against client updates', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $id = insertPasskey($user);
        $this->actingAs($user);

        expect(fn () => Livewire::test('passkey-manager')->set('deletingPasskeyId', $id))
            ->toThrow(CannotUpdateLockedPropertyException::class);

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });

    it('selects a passkey on confirmDelete without deleting it', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $id = insertPasskey($user);
        $this->actingAs($user);
        session(confirmedSession());

        Livewire::test('passkey-manager')
            ->call('confirmDelete', $id)
            ->assertSet('deletingPasskeyId', $id)
            ->assertNoRedirect();

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });

    it('deletes the selected passkey and keeps the others', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $mine = insertPasskey($user, ['name' => 'Work laptop']);
        $kept = insertPasskey($user, ['name' => 'Phone']);
        $this->actingAs($user);
        session(confirmedSession());

        Livewire::test('passkey-manager')
            ->call('confirmDelete', $mine)
            ->call('deletePasskey')
            ->assertDontSee('Work laptop')
            ->assertSee('Phone');

        $this->assertDatabaseMissing('passkeys', ['id' => $mine]);
        $this->assertDatabaseHas('passkeys', ['id' => $kept]);
    });

    it('cancelDelete clears the selection and deletes nothing', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $id = insertPasskey($user);
        $this->actingAs($user);
        session(confirmedSession());

        Livewire::test('passkey-manager')
            ->call('confirmDelete', $id)
            ->call('cancelDelete')
            ->assertSet('deletingPasskeyId', null);

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });

    it('deletes nothing when deletePasskey runs after the selection was cancelled', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $id = insertPasskey($user);
        $this->actingAs($user);
        session(confirmedSession());

        $component = Livewire::test('passkey-manager')->call('confirmDelete', $id)->call('cancelDelete');

        try {
            $component->call('deletePasskey');
        } catch (Throwable) {
            // The outcome for "nothing selected" is not in the Contract; the row must stay either way.
        }

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });

    it('answers 404 for another user\'s passkey and deletes nothing', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());
        session(confirmedSession());
        $foreign = insertPasskey(User::factory()->create(), ['name' => 'Foreign']);

        $component = Livewire::test('passkey-manager');
        $component->call('confirmDelete', $foreign)->assertStatus(404);
        $component->assertSet('deletingPasskeyId', null);

        $this->assertDatabaseHas('passkeys', ['id' => $foreign]);
    });

    it('answers 404 for a passkey id that does not exist', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $mine = insertPasskey($user);
        $this->actingAs($user);
        session(confirmedSession());

        Livewire::test('passkey-manager')->call('confirmDelete', 999999)->assertStatus(404);

        $this->assertDatabaseHas('passkeys', ['id' => $mine]);
    });
});

describe('without a recent password confirmation', function (): void {
    it('sends confirmDelete to password.confirm, with / as the intended url, and selects nothing', function (): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $id = insertPasskey($user);
        $this->actingAs($user);

        Livewire::test('passkey-manager')
            ->call('confirmDelete', $id)
            ->assertRedirect(route('password.confirm'))
            ->assertSet('deletingPasskeyId', null);

        expect(session('url.intended'))->toBeIn(['/', url('/')]);
        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });

    it('sends deletePasskey to password.confirm when the confirmation lapsed after the selection', function (string $lapse): void {
        /** @var TestCase $this */
        $user = User::factory()->create();
        $id = insertPasskey($user);
        $this->actingAs($user);
        session(confirmedSession());

        $component = Livewire::test('passkey-manager')->call('confirmDelete', $id);

        if ($lapse === 'forgotten') {
            session()->forget('auth.password_confirmed_at');
        } else {
            session(['auth.password_confirmed_at' => time() - (int) config('auth.password_timeout', 10800) - 60]);
        }

        $component->call('deletePasskey')->assertRedirect(route('password.confirm'));

        expect(session('url.intended'))->toBeIn(['/', url('/')]);
        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    })->with(['forgotten', 'expired']);
});

describe('ensurePasswordConfirmed', function (): void {
    it('returns true without redirecting when the password was confirmed recently', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());
        session(confirmedSession());

        Livewire::test('passkey-manager')
            ->call('ensurePasswordConfirmed')
            ->assertReturned(true)
            ->assertNoRedirect();
    });

    it('is still true just inside the password timeout', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());
        session(['auth.password_confirmed_at' => time() - (int) config('auth.password_timeout', 10800) + 60]);

        Livewire::test('passkey-manager')
            ->call('ensurePasswordConfirmed')
            ->assertReturned(true)
            ->assertNoRedirect();
    });

    it('returns false and redirects to password.confirm when never confirmed', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());

        Livewire::test('passkey-manager')
            ->call('ensurePasswordConfirmed')
            ->assertReturned(false)
            ->assertRedirect(route('password.confirm'));

        expect(session('url.intended'))->toBeIn(['/', url('/')]);
    });

    it('returns false and redirects when the confirmation is older than the timeout', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());
        session(['auth.password_confirmed_at' => time() - (int) config('auth.password_timeout', 10800) - 60]);

        Livewire::test('passkey-manager')
            ->call('ensurePasswordConfirmed')
            ->assertReturned(false)
            ->assertRedirect(route('password.confirm'));
    });

    it('honours a shorter configured timeout', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());
        config(['auth.password_timeout' => 60]);
        session(['auth.password_confirmed_at' => time() - 600]);

        Livewire::test('passkey-manager')
            ->call('ensurePasswordConfirmed')
            ->assertReturned(false)
            ->assertRedirect(route('password.confirm'));
    });
});

describe('Security tab in the Manage sidebar', function (): void {
    it('is shown when passkeys are enabled', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());

        Livewire::test('sidebar')->assertSee('Security');
    });

    it('is hidden, with its content, when passkeys are disabled', function (): void {
        /** @var TestCase $this */
        config(['homie.passkeys_enabled' => false]);
        $user = User::factory()->create();
        insertPasskey($user, ['name' => 'Work laptop']);
        $this->actingAs($user);

        Livewire::test('sidebar')
            ->assertDontSee('Security')
            ->assertDontSee('Add passkey')
            ->assertDontSee('Work laptop');
    });

    it('is hidden in demo mode', function (): void {
        /** @var TestCase $this */
        config(['homie.demo_mode' => true]);
        $this->actingAs(User::factory()->create());

        Livewire::test('sidebar')->assertDontSee('Security');
    });

    it('is part of the rendered dashboard page only when enabled', function (): void {
        /** @var TestCase $this */
        $this->actingAs(User::factory()->create());

        $this->get('/')->assertOk()->assertSee('Security');

        config(['homie.passkeys_enabled' => false]);

        $this->get('/')->assertOk()->assertDontSee('Security');
    });
});
