<?php

declare(strict_types=1);

use SprintLedger\Database\ConnectionFactory;
use SprintLedger\Services\PasswordResetRateLimiter;
use SprintLedger\Services\PasswordResetService;
use SprintLedger\Services\ResetEmailDelivery;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once __DIR__ . '/../src/Database/ConnectionFactory.php';
require_once __DIR__ . '/../src/Services/PasswordResetRateLimiter.php';
require_once __DIR__ . '/../src/Services/ResetEmailDelivery.php';
require_once __DIR__ . '/../src/Services/PasswordResetService.php';
require_once __DIR__ . '/../src/Http/HttpException.php';

$input = json_decode((string) stream_get_contents(STDIN), true);
if (!is_array($input) || !is_string($input['token'] ?? null) || !is_string($input['password'] ?? null)) {
    exit(2);
}

try {
    $pdo = ConnectionFactory::fromEnvironment();
    $key = getenv('RESET_RATE_LIMIT_KEY');
    if ($key === false || $key === '') {
        exit(2);
    }
    $service = new PasswordResetService($pdo, new PasswordResetRateLimiter($pdo, $key), new ResetEmailDelivery());
    $service->confirm($input['token'], $input['password'], '127.0.0.1');
    fwrite(STDOUT, 'CONSUMED');
    exit(0);
} catch (SprintLedger\Http\HttpException $exception) {
    if ($exception->statusCode === 410) {
        fwrite(STDOUT, 'REJECTED');
        exit(0);
    }
    fwrite(STDOUT, 'ERROR');
    exit(1);
} catch (Throwable) {
    fwrite(STDOUT, 'ERROR');
    exit(1);
} finally {
    if (isset($input['password'])) {
        $input['password'] = '';
    }
    unset($input);
}
