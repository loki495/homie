<?php

declare(strict_types=1);

/**
 * Intent: the browser side of passkeys is wired through the existing Vite entry (Contract 9).
 * resources/js/passkeys.js imports Passkeys from '@laravel/passkeys' (default or named import), sets
 * window.Passkeys and dispatches the 'passkeys:ready' event; resources/js/app.js imports that file;
 * no new Vite input is added (vite.config.js still lists only resources/css/app.css and
 * resources/js/app.js); the npm dependency is declared. Asserted on file contents, since no
 * browser runs under Pest.
 */
function passkeyJsFile(string $relative): string
{
    $path = base_path($relative);
    expect(is_file($path))->toBeTrue("{$relative} does not exist");

    return (string) file_get_contents($path);
}

it('has a passkeys.js that imports Passkeys from @laravel/passkeys', function (): void {
    expect(passkeyJsFile('resources/js/passkeys.js'))
        ->toMatch('#import\s+(\{\s*Passkeys\s*\}|Passkeys)\s+from\s+[\'"]@laravel/passkeys[\'"]#');
});

it('exposes the library as window.Passkeys', function (): void {
    expect(passkeyJsFile('resources/js/passkeys.js'))->toMatch('#window\.Passkeys\s*=\s*Passkeys\b#');
});

it('announces readiness with a passkeys:ready event', function (): void {
    expect(passkeyJsFile('resources/js/passkeys.js'))
        ->toMatch('#dispatchEvent\(\s*new\s+(Custom)?Event\(\s*[\'"]passkeys:ready[\'"]#');
});

it('is imported by app.js', function (): void {
    expect(passkeyJsFile('resources/js/app.js'))->toMatch('#import\s+[\'"]\./passkeys(\.js)?[\'"]#');
});

it('adds no new vite input', function (): void {
    $config = passkeyJsFile('vite.config.js');

    expect($config)->toContain("input: ['resources/css/app.css', 'resources/js/app.js']")
        ->not->toContain('passkeys');
});

it('declares the @laravel/passkeys npm dependency', function (): void {
    $package = json_decode(passkeyJsFile('package.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($package['dependencies'] ?? [])->toHaveKey('@laravel/passkeys');
});
