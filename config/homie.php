<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Machine SSH key sync path
    |--------------------------------------------------------------------------
    |
    | Machine SSH keys are auto-synced here (plaintext, 0600) whenever a
    | machine is saved, so output-card commands can reference a predictable
    | path without duplicating key management. Overridden in testing so the
    | test suite never writes into the real storage/ssh directory.
    |
    */
    'ssh_key_path' => env('HOMIE_SSH_KEY_PATH', storage_path('ssh')),

    /*
    |--------------------------------------------------------------------------
    | Demo mode
    |--------------------------------------------------------------------------
    |
    | Off by default - this same image also runs the real dev/production
    | deployment, which must never be affected by any of this. When on, every
    | visitor gets their own private copy of demo_db_template_path (homie has
    | no per-user data model of its own, so this is the only way to isolate
    | concurrent public demo visitors from each other), and every visitor's
    | copy already has this same admin user seeded into it (see
    | BuildDemoTemplate) - the real login (RequireAuthentication) applies here
    | exactly as it does outside demo mode, using this shared credential
    | instead of a per-deployment one. See ResolveDemoDatabase.
    |
    */
    'demo_mode' => env('DEMO_MODE', false),
    'demo_db_template_path' => env('DEMO_DB_TEMPLATE_PATH', storage_path('demo-template.sqlite')),
    'demo_db_storage_path' => env('DEMO_DB_STORAGE_PATH', storage_path('demo-dbs')),
    'demo_admin_email' => env('DEMO_ADMIN_EMAIL', 'demo@example.test'),
    'demo_admin_password' => env('DEMO_ADMIN_PASSWORD', 'homie-demo'),

    // Opt-in owner auto-login (any deployment), see AutoLoginForTrustedRequests. All off by default.
    // Account to sign in as; defaults to the demo account in demo mode. Never created, must already exist.
    'auto_login_email' => env('AUTO_LOGIN_EMAIL'),
    'auto_login_lan' => (bool) env('AUTO_LOGIN_LAN', false),
    'auto_login_owner_email' => env('AUTO_LOGIN_OWNER_EMAIL'),

    /*
    |--------------------------------------------------------------------------
    | Demo mock arr-stack API
    |--------------------------------------------------------------------------
    |
    | Demo mode only. Two small mock services (docker-compose.yml: mock-sonarr,
    | mock-radarr - see docker/mock-arr-api/router.php) return canned, realistic-
    | shaped JSON for the Sonarr/Radarr endpoints App\Support\ApiProviders\
    | *Fetcher.php call, so a real API card pointed at one of them shows
    | plausible stats via the app's unmodified fetcher code. Defaults assume
    | the mock services are running as Docker Compose services named
    | mock-sonarr/mock-radarr on the same default network as this app
    | container - override if the demo stack's service names or ports differ.
    |
    */
    'demo_mock_sonarr_url' => env('DEMO_MOCK_SONARR_URL', 'http://mock-sonarr'),
    'demo_mock_radarr_url' => env('DEMO_MOCK_RADARR_URL', 'http://mock-radarr'),

    /*
    |--------------------------------------------------------------------------
    | Demo output-card SSH sandbox
    |--------------------------------------------------------------------------
    |
    | Demo mode only. A locked-down SSH target (docker-compose.yml:
    | output-sandbox, forced-command-only - see docker/ssh-sandbox/README.md
    | for the full threat model) for demo visitors to try the output-card
    | feature safely. The private key is deliberately NOT given a default
    | here or committed anywhere - it only ever exists in the deployed
    | instance's own .env, generated once for that specific deployment.
    | DemoDashboardSeeder skips seeding the corresponding Machine row
    | entirely if this is unset, rather than seeding one with no way to
    | actually connect. Stored base64-encoded in .env (DEMO_SANDBOX_SSH_PRIVATE_KEY)
    | rather than as a raw multi-line PEM value, to sidestep .env multi-line
    | parsing entirely rather than relying on it - decoded once here.
    */
    'demo_sandbox_host' => env('DEMO_SANDBOX_HOST', 'output-sandbox'),
    'demo_sandbox_port' => env('DEMO_SANDBOX_PORT', 2222),
    'demo_sandbox_ssh_user' => env('DEMO_SANDBOX_SSH_USER', 'sandbox'),
    'demo_sandbox_ssh_private_key' => env('DEMO_SANDBOX_SSH_PRIVATE_KEY')
        ? base64_decode((string) env('DEMO_SANDBOX_SSH_PRIVATE_KEY'))
        : null,

    /*
    |--------------------------------------------------------------------------
    | Passkeys (WebAuthn sign-in)
    |--------------------------------------------------------------------------
    |
    | On by default; HOMIE_PASSKEYS=false turns the login button, the Security
    | page link and every passkey route off. Always off in demo mode, see
    | App\Support\PasskeyFeature. APP_URL must be the https URL you browse to.
    |
    */
    'passkeys_enabled' => (bool) env('HOMIE_PASSKEYS', true),

    /*
    |--------------------------------------------------------------------------
    | Framing policy
    |--------------------------------------------------------------------------
    |
    | Space-separated origins allowed to embed the app in an <iframe>, sent as
    | the CSP frame-ancestors directive (see FrameAncestors). Defaults to the
    | app's own origin only; add the embedding dashboard's origin alongside
    | SESSION_SAME_SITE=none (see .env.example).
    |
    */
    'frame_ancestors' => env('HOMIE_FRAME_ANCESTORS', "'self'"),
];
