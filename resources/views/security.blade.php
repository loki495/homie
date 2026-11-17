<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">

        <title>{{ config('app.name') }} — Security</title>

        <script>
            if (
                localStorage.getItem('homie-theme') === 'dark'
                || (!('homie-theme' in localStorage) && window.matchMedia('(prefers-color-scheme: dark)').matches)
            ) {
                document.documentElement.classList.add('dark');
            }
        </script>

        @fluxAppearance

        @vite(['resources/css/app.css', 'resources/js/app.js'])

        @livewireStyles
    </head>
    <body>
        <div class="mx-auto min-h-screen max-w-lg bg-slate-100 px-4 py-8 dark:bg-slate-900">
            <a href="{{ route('home') }}" class="mb-4 inline-block text-sm font-semibold text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200">&larr; Back to dashboard</a>

            <div class="rounded-lg border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-800">
                <h1 class="mb-4 text-lg font-semibold text-slate-800 dark:text-slate-100">Security</h1>
                <livewire:passkey-manager />
            </div>
        </div>

        @livewireScripts
        @fluxScripts
    </body>
</html>
