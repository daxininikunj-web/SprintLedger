<?php

declare(strict_types=1);

namespace SprintLedger\Database;

use PDO;
use RuntimeException;

final class ConnectionFactory
{
    public static function fromEnvironment(bool $selectDatabase = true): PDO
    {
        $host = self::requiredEnvironmentValue('DB_HOST');
        $port = self::requiredEnvironmentValue('DB_PORT');
        $database = getenv('DB_NAME') ?: 'sprintledger';
        $username = trim(self::requiredEnvironmentValue('DB_USER'));
        $password = getenv('DB_PASSWORD');

        if (strtolower($username) === 'root') {
            throw new RuntimeException('Use a restricted application database user, not root.');
        }

        if ($password === false || $password === '') {
            throw new RuntimeException('DB_PASSWORD is not set in the environment.');
        }

        $databasePart = $selectDatabase ? ';dbname=' . $database : '';
        $dsn = sprintf('mysql:host=%s;port=%s%s;charset=utf8mb4', $host, $port, $databasePart);

        return new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    private static function requiredEnvironmentValue(string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new RuntimeException($name . ' is not set in the environment.');
        }

        return $value;
    }
}
