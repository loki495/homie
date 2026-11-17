<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The passkey switch: the HOMIE_PASSKEYS flag, always off in demo mode (the demo
 * shares one public admin login, so a passkey there would be meaningless).
 */
final class PasskeyFeature
{
    public static function enabled(): bool
    {
        return (bool) config('homie.passkeys_enabled') && ! config('homie.demo_mode');
    }
}
