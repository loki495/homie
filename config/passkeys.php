<?php

declare(strict_types=1);

use App\Http\Middleware\EnsurePasskeysEnabled;

/*
| laravel/passkeys settings (merged over the package defaults). The relying party is the host of
| APP_URL, so APP_URL must be the exact https URL you browse to (WebAuthn needs a secure origin,
| except on localhost).
*/
return [
    'relying_party_id' => parse_url((string) config('app.url'), PHP_URL_HOST),

    'allowed_origins' => [
        config('app.url'),
    ],

    // EnsurePasskeysEnabled answers 404 on every passkey route while the feature is off.
    'middleware' => ['web', EnsurePasskeysEnabled::class],
];
