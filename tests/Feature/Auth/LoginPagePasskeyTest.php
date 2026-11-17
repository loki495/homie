<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Intent: the passkey button on the login page (Contract 6). With PasskeyFeature::enabled() the
 * server-rendered login page contains the label `Sign in with a passkey` and the URLs of
 * route('passkey.login-options') and route('passkey.login') (the `<x-passkey-verify />` component
 * inside the `login` Livewire component). With the feature off (flag off, or demo mode) none of it
 * is rendered. The existing password login keeps working in both states.
 *
 * The URL check accepts the raw URL or its JSON-escaped form (`\/`), and checks the login URL is
 * present on its own, not only as the prefix of the options URL. Redirect-after-login behaviour of
 * the script (window.location to response.redirect or '/') is browser-side and not testable here.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite();
    config(['homie.passkeys_enabled' => true, 'homie.demo_mode' => false]);
});

function loginHtmlContainsUrl(string $html, string $url): bool
{
    foreach ([$url, addcslashes($url, '/')] as $form) {
        if (preg_match('#'.preg_quote($form, '#').'(?![A-Za-z0-9/_\\\\-])#', $html) === 1) {
            return true;
        }
    }

    return false;
}

describe('with passkeys enabled', function (): void {
    it('shows the passkey button label in the server HTML', function (): void {
        /** @var TestCase $this */
        $this->get(route('login'))->assertOk()->assertSee('Sign in with a passkey');
    });

    it('wires the button to the login-options and login routes', function (): void {
        /** @var TestCase $this */
        $html = (string) $this->get(route('login'))->assertOk()->getContent();

        expect(loginHtmlContainsUrl($html, route('passkey.login-options')))->toBeTrue('login-options URL missing')
            ->and(loginHtmlContainsUrl($html, route('passkey.login')))->toBeTrue('login URL missing');
    });

    it('renders the passkey button inside the login component', function (): void {
        Livewire::test('login')->assertSee('Sign in with a passkey');
    });

    it('keeps the password form next to the passkey button', function (): void {
        /** @var TestCase $this */
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Email')
            ->assertSee('Password')
            ->assertSee('Log in');
    });

    it('still logs in with a password', function (): void {
        $user = User::factory()->create(['password' => Hash::make('correct-password')]);

        Livewire::test('login')
            ->set('email', $user->email)
            ->set('password', 'correct-password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect('/');

        expect(auth()->user()?->is($user))->toBeTrue();
    });
});

describe('with passkeys disabled', function (): void {
    it('renders no passkey button and no passkey URLs when the flag is off', function (): void {
        /** @var TestCase $this */
        config(['homie.passkeys_enabled' => false]);

        $html = (string) $this->get(route('login'))->assertOk()->assertDontSee('Sign in with a passkey')->getContent();

        expect(loginHtmlContainsUrl($html, route('passkey.login-options')))->toBeFalse()
            ->and(loginHtmlContainsUrl($html, route('passkey.login')))->toBeFalse();
    });

    it('renders no passkey button in demo mode', function (): void {
        config(['homie.demo_mode' => true]);

        Livewire::test('login')->assertDontSee('Sign in with a passkey');
    });

    it('still shows the password form and logs in with a password when the flag is off', function (): void {
        /** @var TestCase $this */
        config(['homie.passkeys_enabled' => false]);
        $user = User::factory()->create(['password' => Hash::make('correct-password')]);

        $this->get(route('login'))->assertOk()->assertSee('Log in');

        Livewire::test('login')
            ->set('email', $user->email)
            ->set('password', 'correct-password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect('/');
    });
});
