<div
    x-data="{
        supported: false,
        loading: false,
        error: null,
        updateSupport() {
            this.supported = Boolean(window.Passkeys?.isSupported());
        },
        init() {
            this.updateSupport();

            window.addEventListener('passkeys:ready', () => this.updateSupport(), { once: true });
        },
        async verify() {
            this.loading = true;
            this.error = null;

            try {
                const response = await window.Passkeys.verify({
                    routes: {
                        options: @js(route('passkey.login-options')),
                        submit: @js(route('passkey.login')),
                    },
                });

                window.location = response.redirect || '/';
            } catch (e) {
                if (e.constructor?.name !== 'UserCancelledError') {
                    this.error = e.message;
                }

                this.loading = false;
            }
        },
    }"
>
    <template x-if="supported">
        <div class="mb-4 space-y-2">
            <flux:button
                variant="outline"
                icon="finger-print"
                class="w-full"
                x-on:click="verify()"
                x-bind:disabled="loading"
            >
                <span x-show="!loading">Sign in with a passkey</span>
                <span x-show="loading" x-cloak>Authenticating...</span>
            </flux:button>

            <p x-show="error" x-text="error" x-cloak class="text-center text-sm text-rose-600 dark:text-rose-400"></p>

            <div class="flex items-center gap-3 pt-2 text-xs uppercase text-slate-400 dark:text-slate-500">
                <span class="h-px flex-1 bg-slate-200 dark:bg-slate-700"></span>
                <span>or use your password</span>
                <span class="h-px flex-1 bg-slate-200 dark:bg-slate-700"></span>
            </div>
        </div>
    </template>
</div>
