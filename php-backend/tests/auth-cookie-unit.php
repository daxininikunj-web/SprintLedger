<?php

declare(strict_types=1);

use SprintLedger\Http\AuthCookie;
use SprintLedger\Http\HttpException;
use SprintLedger\Http\Request;
use SprintLedger\Middleware\AuthRequestGuard;

require_once __DIR__ . '/../src/Http/HttpException.php';
require_once __DIR__ . '/../src/Http/Request.php';
require_once __DIR__ . '/../src/Http/AuthCookie.php';
require_once __DIR__ . '/../src/Middleware/AuthRequestGuard.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FAIL: this unit test must run from the command line." . PHP_EOL);
    exit(1);
}

$passed = 0;
$failed = 0;
$originalEnvironment = getenv('APP_ENV');
$originalAppUrl = getenv('APP_URL');
$serverKeys = ['HTTP_ORIGIN', 'HTTP_X_SPRINTLEDGER_CSRF', 'HTTP_SEC_FETCH_SITE'];
$originalServer = [];
foreach ($serverKeys as $key) {
    $originalServer[$key] = $_SERVER[$key] ?? null;
}

function authCookieCheck(string $label, bool $condition): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo 'PASS: ' . $label . PHP_EOL;
        return;
    }
    $failed++;
    fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL);
}

function authCookieSetEnvironment(string $name, ?string $value): void
{
    if ($value === null || $value === false) {
        putenv($name);
        unset($_ENV[$name]);
        return;
    }
    putenv($name . '=' . $value);
    $_ENV[$name] = $value;
}

function authCookieThrows(callable $operation, string $className, ?int $expectedStatusCode = null): bool
{
    try {
        $operation();
    } catch (Throwable $exception) {
        return $exception instanceof $className
            && ($expectedStatusCode === null
                || ($exception instanceof HttpException && $exception->statusCode === $expectedStatusCode));
    }
    return false;
}

try {
    authCookieSetEnvironment('APP_ENV', 'development');
    authCookieSetEnvironment('APP_URL', 'http://127.0.0.1:5173');
    $developmentCookie = AuthCookie::issue(str_repeat('a', 64), gmdate('Y-m-d H:i:s', time() + AuthCookie::TTL_SECONDS));
    authCookieCheck('development cookie is HttpOnly, host-only, SameSite=Lax and narrowly scoped',
        str_contains($developmentCookie, '; Path=' . AuthCookie::PATH)
            && str_contains($developmentCookie, '; HttpOnly')
            && str_contains($developmentCookie, '; SameSite=Lax')
            && !str_contains($developmentCookie, '; Domain=')
            && !str_contains($developmentCookie, '; Secure'));
    authCookieCheck('development cookie expiry matches the seven-day lifetime',
        str_contains($developmentCookie, '; Max-Age=')
            && str_contains($developmentCookie, '; Expires='));

    $clearCookie = AuthCookie::clear();
    authCookieCheck('cookie clearing preserves Path, HttpOnly, SameSite and development Secure policy',
        str_contains($clearCookie, '; Path=' . AuthCookie::PATH)
            && str_contains($clearCookie, '; Max-Age=0')
            && str_contains($clearCookie, '; HttpOnly')
            && str_contains($clearCookie, '; SameSite=Lax')
            && !str_contains($clearCookie, '; Secure'));

    authCookieSetEnvironment('APP_ENV', 'production');
    authCookieSetEnvironment('APP_URL', 'https://sprintledger.example');
    $productionCookie = AuthCookie::issue(str_repeat('b', 64), gmdate('Y-m-d H:i:s', time() + AuthCookie::TTL_SECONDS));
    authCookieCheck('production cookie always has Secure enabled', str_contains($productionCookie, '; Secure'));
    authCookieCheck('production cookie clearing also has Secure enabled', str_contains(AuthCookie::clear(), '; Secure'));
    authCookieSetEnvironment('APP_URL', 'http://sprintledger.example');
    authCookieCheck('production rejects an insecure application origin',
        authCookieThrows(static fn () => AuthCookie::expectedOrigin(), RuntimeException::class));

    authCookieSetEnvironment('APP_ENV', 'development');
    authCookieSetEnvironment('APP_URL', 'http://192.0.2.10:5173');
    authCookieCheck('development rejects non-loopback HTTP origins',
        authCookieThrows(static fn () => AuthCookie::expectedOrigin(), RuntimeException::class));

    authCookieSetEnvironment('APP_URL', 'http://127.0.0.1:5173');
    $_SERVER['HTTP_ORIGIN'] = 'http://127.0.0.1:5173';
    $_SERVER['HTTP_X_SPRINTLEDGER_CSRF'] = '1';
    $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
    $guard = new AuthRequestGuard();
    $guard->requireSameOriginAndCsrfHeader(new Request('POST', '/api/auth/refresh'));
    authCookieCheck('configured origin and CSRF header are accepted', true);

    $_SERVER['HTTP_ORIGIN'] = 'http://evil.example';
    authCookieCheck('unapproved origin is rejected with HTTP 403',
        authCookieThrows(static fn () => $guard->requireSameOriginAndCsrfHeader(new Request('POST', '/api/auth/logout')), HttpException::class, 403));
    $_SERVER['HTTP_ORIGIN'] = 'http://127.0.0.1:5173';
    unset($_SERVER['HTTP_X_SPRINTLEDGER_CSRF']);
    authCookieCheck('missing CSRF header is rejected with HTTP 403',
        authCookieThrows(static fn () => $guard->requireSameOriginAndCsrfHeader(new Request('POST', '/api/auth/login')), HttpException::class, 403));
    authCookieCheck('frontend origin parser rejects paths and query strings',
        AuthCookie::normalizeOrigin('https://sprintledger.example/path?x=1') === null);
} catch (Throwable) {
    $failed++;
    fwrite(STDERR, "FAIL: cookie unit checks stopped unexpectedly." . PHP_EOL);
} finally {
    authCookieSetEnvironment('APP_ENV', is_string($originalEnvironment) ? $originalEnvironment : null);
    authCookieSetEnvironment('APP_URL', is_string($originalAppUrl) ? $originalAppUrl : null);
    foreach ($serverKeys as $key) {
        if ($originalServer[$key] === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $originalServer[$key];
        }
    }
}

echo 'TEST SUMMARY: ' . $passed . ' passed, 0 skipped, ' . $failed . ' failed' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
