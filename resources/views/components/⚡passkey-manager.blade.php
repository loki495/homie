<?php

use Illuminate\Database\Eloquent\Collection;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Passkey;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public ?int $deletingPasskeyId = null;

    /**
     * Mirrors the password.confirm middleware, which only guards the package's HTTP endpoints.
     */
    public function ensurePasswordConfirmed(): bool
    {
        $confirmedAt = (int) session('auth.password_confirmed_at', 0);

        if (time() - $confirmedAt < (int) config('auth.password_timeout', 10800)) {
            return true;
        }

        session(['url.intended' => route('security')]);
        $this->redirectRoute('password.confirm');

        return false;
    }

    public function confirmDelete(int $passkeyId): void
    {
        if (! $this->ensurePasswordConfirmed()) {
            return;
        }

        $this->deletingPasskeyId = auth()->user()->passkeys()->findOrFail($passkeyId)->id;
    }

    public function deletePasskey(DeletePasskey $action): void
    {
        if ($this->deletingPasskeyId === null || ! $this->ensurePasswordConfirmed()) {
            return;
        }

        $action(auth()->user(), auth()->user()->passkeys()->findOrFail($this->deletingPasskeyId));

        $this->deletingPasskeyId = null;
    }

    public function cancelDelete(): void
    {
        $this->deletingPasskeyId = null;
    }

    /**
     * @return Collection<int, Passkey>
     */
    public function passkeys(): Collection
    {
        return auth()->user()->passkeys()->latest()->get();
    }
};
?>

<div class="space-y-4">
    <p class="text-sm text-slate-400 dark:text-slate-500">
        Passkeys let you sign in with your fingerprint, face or device PIN instead of a password. Adding or
        removing one asks for your password first.
    </p>

    @php($passkeys = $this->passkeys())

    @if ($passkeys->isEmpty())
        <p class="rounded-xl border border-dashed border-slate-300 p-4 text-center text-sm text-slate-400 dark:border-slate-600 dark:text-slate-500">
            No passkeys yet
        </p>
    @else
        <ul class="space-y-2">
            @foreach ($passkeys as $passkey)
                <li wire:key="passkey-{{ $passkey->id }}" class="rounded-xl border border-slate-200 p-3 dark:border-slate-700">
                    <div class="flex items-center justify-between gap-3">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-semibold text-slate-800 dark:text-slate-100">{{ $passkey->name }}</p>
                            <p class="text-xs text-slate-400 dark:text-slate-500">
                                Added {{ $passkey->created_at?->format('M j, Y') }}
                                · Last used {{ $passkey->last_used_at?->format('M j, Y') ?? 'never' }}
                            </p>
                        </div>

                        @if ($deletingPasskeyId !== $passkey->id)
                            <flux:button
                                icon="trash"
                                variant="ghost"
                                size="sm"
                                class="!text-rose-500 hover:!text-rose-600 dark:!text-rose-400 dark:hover:!text-rose-300"
                                wire:click="confirmDelete({{ $passkey->id }})"
                                aria-label="Delete passkey {{ $passkey->name }}"
                            />
                        @endif
                    </div>

                    @if ($deletingPasskeyId === $passkey->id)
                        <div class="mt-3 flex items-center justify-between gap-3 rounded-lg bg-rose-50 p-3 dark:bg-rose-950/30">
                            <p class="text-sm text-rose-700 dark:text-rose-300">Delete this passkey?</p>
                            <div class="flex gap-2">
                                <flux:button size="sm" variant="ghost" wire:click="cancelDelete">Cancel</flux:button>
                                <flux:button size="sm" variant="primary" wire:click="deletePasskey">Delete</flux:button>
                            </div>
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    <x-passkey-registration />
</div>
