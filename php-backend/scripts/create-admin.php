<?php

declare(strict_types=1);

use SprintLedger\Database\ConnectionFactory;
use SprintLedger\Services\AdminProvisioningService;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../src/Database/ConnectionFactory.php';
require_once __DIR__ . '/../src/Services/AdminProvisioningService.php';

$input = stream_get_contents(STDIN);
$details = json_decode(is_string($input) ? $input : '', true);
if (!is_array($details)
    || !is_string($details['name'] ?? null)
    || !is_string($details['email'] ?? null)
    || !is_string($details['password'] ?? null)
) {
    fwrite(STDERR, "Use the Windows PowerShell create-admin.ps1 command to enter credentials securely." . PHP_EOL);
    exit(2);
}

try {
    $pdo = ConnectionFactory::fromEnvironment();
    $userId = (new AdminProvisioningService($pdo))->createInitialAdmin(
        $details['name'],
        $details['email'],
        $details['password']
    );
    fwrite(STDOUT, 'Initial administrator created. User ID: ' . $userId . PHP_EOL);
} catch (Throwable $exception) {
    // Known validation and duplicate/admin errors are safe. Infrastructure failures
    // are intentionally generic; never print an exception that could contain a DSN.
    $safeMessages = [
        'Name must be between 2 and 80 characters.',
        'Please provide a valid email address.',
        'Password must be at least 8 characters long.',
        'An administrator already exists; no account was created.',
        'That email address is already in use; no account was created.',
        'Required admin role is missing from the database.',
    ];
    $message = in_array($exception->getMessage(), $safeMessages, true)
        ? $exception->getMessage()
        : 'Administrator provisioning failed. Check PHP and database configuration.';
    error_log('[SprintLedger admin provisioning] failed; exception=' . get_class($exception)
        . '; code=' . (string) $exception->getCode());
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
} finally {
    if (isset($details['password'])) {
        $details['password'] = '';
    }
    unset($input, $details);
}
