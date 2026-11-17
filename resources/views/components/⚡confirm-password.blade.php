<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Validate;
use Livewire\Component;

new class extends Component
{
    #[Validate('required|string')]
    public string $password = '';

    public function confirmPassword(): void
    {
        $this->validate();

        $user = Auth::guard('web')->user();
        $throttleKey = 'confirm-password|'.$user->getAuthIdentifier().'|'.request()->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'password' => "Too many attempts. Try again in {$seconds} seconds.",
            ]);
        }

        if (! Auth::guard('web')->validate(['email' => $user->email, 'password' => $this->password])) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages([
                'password' => 'The password is incorrect.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        session(['auth.password_confirmed_at' => time()]);

        $this->redirectIntended('/', navigate: false);
    }
};
?>

<div class="flex min-h-screen items-center justify-center bg-slate-100 px-4 dark:bg-slate-900">
    <div class="w-full max-w-sm rounded-lg border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-800">
        <h1 class="mb-2 text-center text-lg font-semibold text-slate-800 dark:text-slate-100">Confirm your password</h1>
        <p class="mb-6 text-center text-sm text-slate-500 dark:text-slate-400">
            This is a secure area. Confirm your password to continue.
        </p>

        <form wire:submit="confirmPassword" class="space-y-4">
            <flux:input wire:model="password" type="password" label="Password" autofocus autocomplete="current-password" />

            <flux:button type="submit" variant="primary" class="w-full">Confirm</flux:button>
        </form>
    </div>
</div>
