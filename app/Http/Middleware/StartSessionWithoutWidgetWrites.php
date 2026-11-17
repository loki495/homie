<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;

/**
 * Laravel's StartSession, except that a Livewire update made only of read-only card widgets does
 * not save the session.
 *
 * The database session driver does not lock: a request saves the whole payload it read when it
 * started. The dashboard's lazy and polling widgets can run for seconds (SSH, HTTP) and keep running
 * after the visitor navigates away, so one that finishes late would save an older payload over a
 * newer one and erase url.intended, auth.password_confirmed_at or a passkey registration challenge.
 * These widgets change nothing in the session, so skipping the save loses nothing. For the database
 * driver only last_activity is touched, which keeps an open dashboard from letting its session expire.
 */
class StartSessionWithoutWidgetWrites extends StartSession
{
    /** Components whose updates never write to the session. */
    private const array READ_ONLY_WIDGETS = ['card-api-widget', 'card-output-widget'];

    /**
     * Matched by route name and by the component names inside the snapshots, never by header.
     * Anything unexpected is false, so the session is saved as usual.
     */
    public static function isWidgetOnlyUpdate(Request $request): bool
    {
        if (! $request->routeIs('*livewire.update')) {
            return false;
        }

        $components = $request->input('components');

        if (! is_array($components) || $components === []) {
            return false;
        }

        foreach ($components as $component) {
            if (! in_array(self::componentName($component), self::READ_ONLY_WIDGETS, true)) {
                return false;
            }
        }

        return true;
    }

    protected function saveSession($request): void
    {
        if (! self::isWidgetOnlyUpdate($request)) {
            parent::saveSession($request);

            return;
        }

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table((string) config('session.table', 'sessions'))
                ->where('id', $request->session()->getId())
                ->update(['last_activity' => time()]);
        }
    }

    private static function componentName(mixed $component): ?string
    {
        if (! is_array($component) || ! is_string($component['snapshot'] ?? null)) {
            return null;
        }

        $snapshot = json_decode($component['snapshot'], true);
        $name = is_array($snapshot) && is_array($snapshot['memo'] ?? null) ? ($snapshot['memo']['name'] ?? null) : null;

        return is_string($name) ? $name : null;
    }
}
