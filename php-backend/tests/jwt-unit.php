<?php

declare(strict_types=1);

use SprintLedger\Http\HttpException;
use SprintLedger\Middleware\AuthMiddleware;
use SprintLedger\Services\JwtService;

require_once __DIR__ . '/../src/Http/HttpException.php';
require_once __DIR__ . '/../src/Services/JwtService.php';
require_once __DIR__ . '/../src/Middleware/AuthMiddleware.php';

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $label);
    }
    fwrite(STDOUT, 'PASS ' . $label . PHP_EOL);
};

$secret = bin2hex(random_bytes(32));
$jwt = new JwtService($secret);
$user = ['id' => 17, 'name' => 'Example User', 'email' => 'user@example.test', 'role' => 'user'];
$issued = $jwt->issue($user);
$claims = $jwt->verify($issued['token']);
$assert(is_array($claims) && $claims['sub'] === 17, 'valid JWT verifies');
$assert($issued['expiresIn'] === 900, 'access token expires in 15 minutes');
$assert($jwt->verify($issued['token'] . 'x') === null, 'tampered JWT is rejected');

$base64Url = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
$header = $base64Url(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
$expiredPayload = $base64Url(json_encode([
    'sub' => 17,
    'email' => 'user@example.test',
    'role' => 'user',
    'iat' => time() - 1200,
    'exp' => time() - 600,
], JSON_THROW_ON_ERROR));
$unsigned = $header . '.' . $expiredPayload;
$expired = $unsigned . '.' . $base64Url(hash_hmac('sha256', $unsigned, $secret, true));
$assert($jwt->verify($expired) === null, 'expired JWT is rejected');

try {
    new JwtService('short-secret');
    throw new RuntimeException('Weak JWT secret should have been rejected.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() !== 'JWT_SECRET must be a configured random secret of at least 32 bytes.') {
        throw $exception;
    }
    fwrite(STDOUT, 'PASS weak JWT secret is rejected' . PHP_EOL);
}

$middleware = (new ReflectionClass(AuthMiddleware::class))->newInstanceWithoutConstructor();
try {
    $middleware->requireRole(['id' => 17, 'role' => 'user'], 'admin');
    throw new RuntimeException('A regular user must not pass the admin role guard.');
} catch (HttpException $exception) {
    $assert($exception->statusCode === 403, 'regular user receives forbidden from role guard');
}
