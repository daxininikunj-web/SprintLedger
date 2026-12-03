<?php

declare(strict_types=1);

namespace SprintLedger\Services;

use RuntimeException;

/** Creates and verifies the app's short-lived HS256 access tokens. */
final class JwtService
{
    public const ACCESS_TTL_SECONDS = 900;

    public function __construct(private readonly string $secret)
    {
        if (strlen($secret) < 32 || str_contains($secret, 'replace_with')) {
            throw new RuntimeException('JWT_SECRET must be a configured random secret of at least 32 bytes.');
        }
    }

    /** @param array{id:int,name:string,email:string,role:string} $user */
    public function issue(array $user): array
    {
        $now = time();
        $expiresAt = $now + self::ACCESS_TTL_SECONDS;
        $header = $this->encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payload = $this->encode(json_encode([
            'sub' => $user['id'],
            'email' => $user['email'],
            'role' => $user['role'],
            'iat' => $now,
            'exp' => $expiresAt,
        ], JSON_THROW_ON_ERROR));
        $unsigned = $header . '.' . $payload;
        $signature = $this->encode(hash_hmac('sha256', $unsigned, $this->secret, true));

        return [
            'token' => $unsigned . '.' . $signature,
            'expiresIn' => self::ACCESS_TTL_SECONDS,
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
        ];
    }

    /** Return verified claims, or null when any part of the token is invalid. */
    public function verify(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || in_array('', $parts, true)) {
            return null;
        }

        [$headerPart, $payloadPart, $signaturePart] = $parts;
        $headerJson = $this->decode($headerPart);
        $payloadJson = $this->decode($payloadPart);
        $signature = $this->decode($signaturePart);
        if ($headerJson === null || $payloadJson === null || $signature === null) {
            return null;
        }

        try {
            $header = json_decode($headerJson, true, 16, JSON_THROW_ON_ERROR);
            $claims = json_decode($payloadJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($header) || ($header['alg'] ?? null) !== 'HS256') {
            return null;
        }

        $expectedSignature = hash_hmac('sha256', $headerPart . '.' . $payloadPart, $this->secret, true);
        if (!hash_equals($expectedSignature, $signature)) {
            return null;
        }

        if (!is_array($claims)
            || !isset($claims['sub'], $claims['email'], $claims['role'], $claims['iat'], $claims['exp'])
            || !is_int($claims['sub']) || $claims['sub'] < 1
            || !is_string($claims['email'])
            || !in_array($claims['role'], ['admin', 'user'], true)
            || !is_int($claims['iat']) || !is_int($claims['exp'])
            || $claims['iat'] > time() || $claims['exp'] <= time()
        ) {
            return null;
        }

        return $claims;
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function decode(string $value): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        return $decoded === false ? null : $decoded;
    }
}
