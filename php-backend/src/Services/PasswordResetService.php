<?php

declare(strict_types=1);

namespace SprintLedger\Services;

use PDO;
use RuntimeException;
use SprintLedger\Http\HttpException;

/** Issues and consumes one-time password reset capabilities. */
final class PasswordResetService
{
    private const GENERIC_REQUEST_MESSAGE = 'If an account matches that email, reset instructions will be sent.';

    public function __construct(
        private readonly PDO $pdo,
        private readonly PasswordResetRateLimiter $rateLimiter,
        private readonly ResetEmailDelivery $emailDelivery
    ) {
    }

    public function request(string $email, string $clientIp): array
    {
        if ($this->rateLimiter->exceeded('request_ip', $clientIp, 30, 600)) {
            throw new HttpException(429, 'Too many password reset requests. Try again later.');
        }
        $email = strtolower(trim($email));
        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(400, 'Please provide a valid email address.');
        }

        // Per-email throttling silently suppresses delivery so the public
        // response cannot reveal whether an account exists.
        $emailLimited = $this->rateLimiter->exceeded('request_email', $email, 3, 3600);
        $this->pdo->beginTransaction();
        try {
            // Lock the account so simultaneous requests cannot leave two
            // outstanding unused links for one person.
            $findUser = $this->pdo->prepare('SELECT id, name, email FROM users WHERE email = :email FOR UPDATE');
            $findUser->execute(['email' => $email]);
            $user = $findUser->fetch();
            if (!is_array($user) || $emailLimited) {
                $this->pdo->commit();
                return ['ok' => true, 'message' => self::GENERIC_REQUEST_MESSAGE];
            }

            $rawToken = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $rawToken);
            $this->pdo->exec('DELETE FROM password_reset_tokens WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 30 DAY');
            // Invalidate earlier unused links before adding the new capability.
            $invalidate = $this->pdo->prepare(
                'UPDATE password_reset_tokens SET expires_at = UTC_TIMESTAMP()
                 WHERE user_id = :user_id AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()'
            );
            $invalidate->execute(['user_id' => $user['id']]);

            $insert = $this->pdo->prepare(
                'INSERT INTO password_reset_tokens (user_id, token_hash, expires_at)
                 VALUES (:user_id, :token_hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 MINUTE))'
            );
            $insert->execute(['user_id' => $user['id'], 'token_hash' => $tokenHash]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            $this->rollBackIfNeeded();
            throw $exception;
        }

        try {
            $this->emailDelivery->sendPasswordReset($email, (string) $user['name'], $rawToken);
        } catch (\Throwable) {
            // The public response is intentionally identical for known and
            // unknown addresses. No email, token, URL or provider detail is logged.
            error_log('[SprintLedger password reset] email delivery failed.');
        }

        return ['ok' => true, 'message' => self::GENERIC_REQUEST_MESSAGE];
    }

    public function validate(string $rawToken, string $clientIp): array
    {
        $this->applyIpRateLimit('validate', $clientIp, 60);
        if ($rawToken === '' || strlen($rawToken) > 256) {
            throw new HttpException(410, 'Reset link is invalid or expired.');
        }
        if ($this->rateLimiter->exceeded('validate_token', $rawToken, 10, 600)) {
            throw new HttpException(429, 'Too many reset attempts. Try again later.');
        }
        $valid = $this->findUsableToken($rawToken) !== null;
        if (!$valid) {
            throw new HttpException(410, 'Reset link is invalid or expired.');
        }

        return ['valid' => true];
    }

    public function confirm(string $rawToken, string $password, string $clientIp): array
    {
        $this->applyIpRateLimit('confirm', $clientIp, 20);
        if ($rawToken === '' || strlen($rawToken) > 256) {
            throw new HttpException(410, 'Reset link is invalid or expired.');
        }
        if (strlen($password) < 8 || strlen($password) > 4096) {
            throw new HttpException(400, 'Password must be at least 8 characters long.');
        }
        if ($this->rateLimiter->exceeded('confirm_token', $rawToken, 5, 600)) {
            throw new HttpException(429, 'Too many reset attempts. Try again later.');
        }

        $tokenHash = hash('sha256', $rawToken);
        $this->pdo->beginTransaction();
        try {
            // Locking the token row serializes simultaneous consumption attempts.
            $select = $this->pdo->prepare(
                'SELECT id, user_id FROM password_reset_tokens
                 WHERE token_hash = :token_hash AND used_at IS NULL
                   AND expires_at > UTC_TIMESTAMP() FOR UPDATE'
            );
            $select->execute(['token_hash' => $tokenHash]);
            $token = $select->fetch();
            if (!is_array($token)) {
                throw new HttpException(410, 'Reset link is invalid or expired.');
            }

            $consume = $this->pdo->prepare(
                'UPDATE password_reset_tokens SET used_at = UTC_TIMESTAMP()
                 WHERE id = :id AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()'
            );
            $consume->execute(['id' => $token['id']]);
            if ($consume->rowCount() !== 1) {
                throw new HttpException(410, 'Reset link is invalid or expired.');
            }

            $updatePassword = $this->pdo->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :user_id');
            $updatePassword->execute([
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'user_id' => $token['user_id'],
            ]);
            if ($updatePassword->rowCount() !== 1) {
                throw new RuntimeException('Password reset could not update the account.');
            }

            $revokeSessions = $this->pdo->prepare(
                'UPDATE refresh_tokens SET revoked_at = UTC_TIMESTAMP()
                 WHERE user_id = :user_id AND revoked_at IS NULL'
            );
            $revokeSessions->execute(['user_id' => $token['user_id']]);

            $audit = $this->pdo->prepare(
                "INSERT INTO audit_logs (actor_user_id, action, target_type, target_id, details)
                 VALUES (:actor_id, 'PASSWORD_RESET', 'user', :target_id, 'Password changed using a reset link.')"
            );
            $audit->execute(['actor_id' => $token['user_id'], 'target_id' => $token['user_id']]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            $this->rollBackIfNeeded();
            throw $exception;
        }

        return ['ok' => true];
    }

    private function applyIpRateLimit(string $operation, string $clientIp, int $limit): void
    {
        if ($this->rateLimiter->exceeded($operation . '_ip', $clientIp, $limit, 600)) {
            throw new HttpException(429, 'Too many reset attempts. Try again later.');
        }
    }

    private function findUsableToken(string $rawToken): ?array
    {
        if ($rawToken === '' || strlen($rawToken) > 256) {
            return null;
        }
        $statement = $this->pdo->prepare(
            'SELECT id FROM password_reset_tokens
             WHERE token_hash = :token_hash AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()'
        );
        $statement->execute(['token_hash' => hash('sha256', $rawToken)]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    private function rollBackIfNeeded(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }
}
