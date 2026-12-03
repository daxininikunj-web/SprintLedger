<?php

declare(strict_types=1);

namespace SprintLedger\Middleware;

use SprintLedger\Http\AuthCookie;
use SprintLedger\Http\HttpException;
use SprintLedger\Http\Request;

/** Rejects cross-origin requests that issue or consume the refresh cookie. */
final class AuthRequestGuard
{
    public function requireSameOriginAndCsrfHeader(Request $request): void
    {
        $expectedOrigin = AuthCookie::expectedOrigin();
        $requestOrigin = $request->header('Origin');
        $normalizedRequestOrigin = is_string($requestOrigin)
            ? AuthCookie::normalizeOrigin($requestOrigin)
            : null;

        if ($normalizedRequestOrigin === null || !hash_equals($expectedOrigin, $normalizedRequestOrigin)) {
            throw new HttpException(403, 'Request origin is not allowed.');
        }

        if (!hash_equals('1', $request->header('X-SprintLedger-CSRF') ?? '')) {
            throw new HttpException(403, 'Cross-site request protection check failed.');
        }

        $fetchSite = $request->header('Sec-Fetch-Site');
        if ($fetchSite !== null && $fetchSite !== 'same-origin') {
            throw new HttpException(403, 'Request origin is not allowed.');
        }
    }
}
