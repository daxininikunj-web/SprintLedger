<?php

declare(strict_types=1);

use SprintLedger\Database\ConnectionFactory;

require_once __DIR__ . '/../src/Database/ConnectionFactory.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This check can only run from the command line.\n");
    exit(1);
}

foreach (['DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306'] as $key => $default) {
    if (getenv($key) === false) {
        putenv($key . '=' . $default);
    }
}

if (getenv('DB_NAME') === false) {
    putenv('DB_NAME=sprintledger');
}

if (getenv('DB_USER') === false || getenv('DB_USER') === '') {
    fwrite(STDERR, "DB_USER is not set. Set it to the restricted application user before running this script.\n");
    exit(1);
}

if (getenv('DB_PASSWORD') === false) {
    fwrite(STDERR, "DB_PASSWORD is not set. Supply it in the current process environment before running this script.\n");
    exit(1);
}

try {
    $pdo = ConnectionFactory::fromEnvironment(false);
    $version = $pdo->query('SELECT VERSION()')->fetchColumn();
    fwrite(STDOUT, 'Connected to MySQL server version ' . $version . ".\n");
} catch (Throwable $exception) {
    // Do not print exception details because some drivers can include connection data.
    fwrite(STDERR, 'Connection failed (' . get_class($exception) . ', code ' . $exception->getCode() . '). Check the local settings and try again.' . "\n");
    exit(1);
} finally {
    unset($pdo);
}
