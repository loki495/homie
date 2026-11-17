<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passkeys\Support\WebAuthn;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Unit', 'Browser');

/*
|--------------------------------------------------------------------------
| Passkey helpers
|--------------------------------------------------------------------------
|
| Fixtures insert straight into the `passkeys` table (shape defined by the laravel/passkeys
| migration) so the tests do not depend on a passkey factory. No real WebAuthn ceremony can run
| under Pest; forged assertions only prove the rejection paths.
*/

/**
 * Insert a passkey row for a user. The default credential column is a serialized webauthn
 * CredentialRecord the package can load, with a public key that is not a real COSE key, so any
 * assertion checked against it is rejected.
 *
 * @param  array<string, mixed>  $overrides
 * @return int the new passkey id
 */
function insertPasskey(User $user, array $overrides = []): int
{
    $row = array_merge([
        'user_id' => $user->id,
        'name' => 'Passkey '.Str::random(8),
        'credential_id' => Str::random(43),
        'credential' => null,
        'last_used_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);

    $row['credential'] ??= validCredentialRecordJson((string) $row['credential_id']);

    return (int) DB::table('passkeys')->insertGetId($row);
}

function validCredentialRecordJson(string $credentialId): string
{
    return WebAuthn::toJson(new CredentialRecord(
        publicKeyCredentialId: $credentialId,
        type: 'public-key',
        transports: [],
        attestationType: 'none',
        trustPath: new EmptyTrustPath,
        aaguid: Uuid::fromString('00000000-0000-0000-0000-000000000000'),
        credentialPublicKey: 'not-a-real-cose-key',
        userHandle: 'test-user-handle',
        counter: 0,
    ));
}

/**
 * Session data marking the password as recently confirmed (what password.confirm checks).
 *
 * @return array<string, int>
 */
function confirmedSession(): array
{
    return ['auth.password_confirmed_at' => time()];
}

/**
 * A structurally valid but cryptographically forged WebAuthn assertion body.
 *
 * @return array<string, mixed>
 */
function forgedPasskeyAssertion(?string $credentialId = null): array
{
    $credentialId ??= rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

    return [
        'credential' => [
            'id' => $credentialId,
            'rawId' => $credentialId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => rtrim(strtr(base64_encode('{"type":"webauthn.get","challenge":"AAAA","origin":"https://evil.example.test"}'), '+/', '-_'), '='),
                'authenticatorData' => rtrim(strtr(base64_encode(str_repeat("\0", 37)), '+/', '-_'), '='),
                'signature' => rtrim(strtr(base64_encode('not-a-real-signature'), '+/', '-_'), '='),
                'userHandle' => null,
            ],
        ],
    ];
}

/**
 * Boot the application in a child process with a controlled environment and run $code (which sees
 * $app, the bootstrapped application) in it. The child always gets an in-memory sqlite database
 * (rule 742) and an APP_KEY. proc_open drops empty env values: pass a whitespace value for "blank".
 *
 * @param  array<string, string>  $env
 * @return array{int, string, string} exit code, stdout, stderr
 */
function runInChildApp(string $code, array $env = []): array
{
    $script = "require getenv('HOMIE_BASE').'/vendor/autoload.php';\n"
        ."\$app = require getenv('HOMIE_BASE').'/bootstrap/app.php';\n"
        .$code;

    $process = proc_open(
        [PHP_BINARY, '-r', $script],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        base_path(),
        $env + [
            'HOMIE_BASE' => base_path(),
            'PATH' => (string) getenv('PATH'),
            'APP_ENV' => 'testing',
            'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'SESSION_DRIVER' => 'array',
            'CACHE_STORE' => 'array',
        ],
    );

    if ($process === false) {
        throw new RuntimeException('Could not start the child process.');
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);

    return [proc_close($process), $stdout, $stderr];
}
