<?php

declare(strict_types=1);

namespace SprintLedger\Services;

use PDO;
use RuntimeException;

/** Persistent, privacy-preserving fixed-window limits shared by PHP workers. */
final class PasswordResetRateLimiter
{
    public function __construct(private readonly PDO $pdo, private readonly string $key)
    {
        if (strlen($key) < 32) {
            throw new RuntimeException('RESET_RATE_LIMIT_KEY must contain at least 32 characters.');
        }
    }

    /** Returns true after the supplied limit has been exceeded. */
    public function exceeded(string $operation, string $subject, int $limit, int $windowSeconds): bool
    {
        $now = time();
        $windowStart = gmdate('Y-m-d H:i:s', intdiv($now, $windowSeconds) * $windowSeconds);
        $subjectHash = hash_hmac('sha256', $subject, $this->key);

        // Bound storage growth by pruning only expired rows in this dedicated table.
        $this->pdo->exec('DELETE FROM password_reset_rate_limits WHERE window_start < UTC_TIMESTAMP() - INTERVAL 2 DAY');

        // Every stored subject is an HMAC. Raw IP addresses, emails and tokens
        // are never written to the rate-limit table.
        $upsert = $this->pdo->prepare(
            'INSERT INTO password_reset_rate_limits (operation, subject_hash, window_start, attempts)
             VALUES (:operation, :subject_hash, :window_start, 1)
             ON DUPLICATE KEY UPDATE attempts = attempts + 1'
        );
        $upsert->execute([
            'operation' => $operation,
            'subject_hash' => $subjectHash,
            'window_start' => $windowStart,
        ]);

        $lookup = $this->pdo->prepare(
            'SELECT attempts FROM password_reset_rate_limits
             WHERE operation = :operation AND subject_hash = :subject_hash AND window_start = :window_start'
        );
        $lookup->execute([
            'operation' => $operation,
            'subject_hash' => $subjectHash,
            'window_start' => $windowStart,
        ]);

        return (int) $lookup->fetchColumn() > $limit;
    }
}
