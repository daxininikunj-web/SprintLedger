<?php

declare(strict_types=1);

namespace SprintLedger\Http;

use RuntimeException;

/** Builds the host-only refresh cookie using the configured frontend origin. */
final class AuthCookie
{
    public const NAME = 'sprintledger_refresh';
    public const PATH = '/api/auth';
    public const SAME_SITE = 'Lax';
    public const TTL_SECONDS = 7 * 24 * 60 * 60;

    public static function issue(string $token, string $expiresAt): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new RuntimeException('Refresh cookie value is invalid.');
        }

        $expiryTimestamp = strtotime($expiresAt . ' UTC');
        if ($expiryTimestamp === false) {
            throw new RuntimeException('Refresh cookie expiry is invalid.');
        }

        $maxAge = max(0, $expiryTimestamp - time());
        return self::NAME . '=' . $token
            . '; Path=' . self::PATH
            . '; Max-Age=' . $maxAge
            . '; Expires=' . gmdate('D, d M Y H:i:s', $expiryTimestamp) . ' GMT'
            . '; HttpOnly; SameSite=' . self::SAME_SITE
            . (self::usesSecureTransport() ? '; Secure' : '');
    }

    public static function clear(): string
    {
        return self::NAME . '='
            . '; Path=' . self::PATH
            . '; Max-Age=0'
            . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT'
            . '; HttpOnly; SameSite=' . self::SAME_SITE
            . (self::usesSecureTransport() ? '; Secure' : '');
    }

    /** Return the exact browser origin configured for this deployment. */
    public static function expectedOrigin(): string
    {
        $appUrl = getenv('APP_URL');
        if ($appUrl === false || $appUrl === '') {
            throw new RuntimeException('APP_URL must be configured for authentication cookies.');
        }

        $origin = self::normalizeOrigin($appUrl);
        if ($origin === null) {
            throw new RuntimeException('APP_URL must be a valid frontend origin.');
        }

        $parts = parse_url($origin);
        $environment = strtolower((string) (getenv('APP_ENV') ?: 'production'));
        $isDevelopment = in_array($environment, ['development', 'dev', 'test', 'testing'], true);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $isLoopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if (($parts['scheme'] ?? null) !== 'https' && !($isDevelopment && $isLoopback)) {
            throw new RuntimeException('Authentication cookies require HTTPS outside explicit loopback development.');
        }

        return $origin;
    }

    public static function normalizeOrigin(string $value): ?string
    {
        $parts = parse_url($value);
        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
        ) {
            return null;
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }
        $formattedHost = str_contains($host, ':') ? '[' . $host . ']' : $host;

        return $scheme . '://' . $formattedHost . ($port === null ? '' : ':' . $port);
    }

    private static function usesSecureTransport(): bool
    {
        $expectedOrigin = self::expectedOrigin();
        $parts = parse_url($expectedOrigin);
        if (!is_array($parts)) {
            throw new RuntimeException('APP_URL must be a valid frontend origin.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        return $scheme === 'https';
    }
}
