<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\PasskeyFeature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Attached to the laravel/passkeys routes through config/passkeys.php. Evaluated per
 * request, so the routes stay registered and simply answer 404 while the feature is off.
 */
class EnsurePasskeysEnabled
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(PasskeyFeature::enabled(), 404);

        return $next($request);
    }
}
