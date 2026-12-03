<?php

declare(strict_types=1);

namespace SprintLedger\Services;

use PDO;
use PDOException;
use SprintLedger\Http\HttpException;

/** Authentication rules and SQL for users, JWTs, and refresh-token records. */
final class AuthService
{
    private const REFRESH_TTL_DAYS = 7;

    public function __construct(
        private readonly PDO $pdo,
        private readonly JwtService $jwt
    ) {
    }

    public static function fromEnvironment(PDO $pdo): self
    {
        $secret = getenv('JWT_SECRET');
        if ($secret === false || $secret === '') {
            throw new \RuntimeException('JWT_SECRET is not configured.');
        }

        return new self($pdo, new JwtService($secret));
    }

    public function register(string $name, string $email, string $password): array
    {
        $this->validateIdentity($name, $email, $password);
        $this->pdo->beginTransaction();
        try {
            // Registration always chooses the regular-user role on the server.
            $user = $this->insertUser($name, $email, $password, $this->roleId('user'), 'user');
            $session = $this->createSession($user);
            $this->pdo->commit();
            return $session;
        } catch (PDOException $exception) {
            $this->rollBackIfNeeded();
            $this->throwDuplicateEmailIfNeeded($exception);
            throw $exception;
        } catch (\Throwable $exception) {
            $this->rollBackIfNeeded();
            throw $exception;
        }
    }

    public function login(string $email, string $password): array
    {
        $this->pdo->beginTransaction();
        try {
            // Keep password verification and session creation serialized with
            // password resets, so an old password cannot create a later session.
            $statement = $this->pdo->prepare(
                'SELECT u.id, u.name, u.email, u.password_hash, r.name AS role
                 FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE u.email = :email FOR UPDATE'
            );
            $statement->execute(['email' => strtolower(trim($email))]);
            $row = $statement->fetch();

            if (!is_array($row) || !password_verify($password, (string) $row['password_hash'])) {
                throw new HttpException(401, 'Invalid email or password.');
            }

            $user = $this->publicUser($row);
            $session = $this->createSession($user);
            $this->pdo->commit();
            return $session;
        } catch (\Throwable $exception) {
            $this->rollBackIfNeeded();
            throw $exception;
        }
    }

    public function refresh(string $rawToken): array
    {
        $tokenHash = hash('sha256', $rawToken);
        $this->pdo->beginTransaction();
        try {
            // FOR UPDATE ensures two requests cannot successfully rotate one token.
            $statement = $this->pdo->prepare(
                'SELECT rt.id AS refresh_token_id, rt.user_id, rt.expires_at, rt.revoked_at,
                        u.id AS id, u.name, u.email, r.name AS role
                 FROM refresh_tokens rt
                 INNER JOIN users u ON u.id = rt.user_id
                 INNER JOIN roles r ON r.id = u.role_id
                 WHERE rt.token_hash = :token_hash FOR UPDATE'
            );
            $statement->execute(['token_hash' => $tokenHash]);
            $row = $statement->fetch();

            if (!is_array($row)) {
                throw new HttpException(401, 'Refresh token is invalid or expired. Please sign in again.');
            }

            if ($row['revoked_at'] !== null) {
                // A revoked token is a replay signal. Invalidate every active
                // refresh token for this account before rejecting the replay.
                $revokeAll = $this->pdo->prepare(
                    'UPDATE refresh_tokens SET revoked_at = UTC_TIMESTAMP()
                     WHERE user_id = :user_id AND revoked_at IS NULL'
                );
                $revokeAll->execute(['user_id' => $row['user_id']]);
                $this->pdo->commit();
                throw new HttpException(401, 'Refresh token is invalid or expired. Please sign in again.');
            }

            if (strtotime((string) $row['expires_at'] . ' UTC') <= time()) {
                throw new HttpException(401, 'Refresh token is invalid or expired. Please sign in again.');
            }

            $revoke = $this->pdo->prepare(
                'UPDATE refresh_tokens SET revoked_at = UTC_TIMESTAMP() WHERE id = :refresh_token_id AND revoked_at IS NULL'
            );
            $revoke->execute(['refresh_token_id' => $row['refresh_token_id']]);
            if ($revoke->rowCount() !== 1) {
                throw new HttpException(401, 'Refresh token is invalid or expired. Please sign in again.');
            }

            $session = $this->createSession($this->publicUser($row));
            $this->pdo->commit();
            return $session;
        } catch (\Throwable $exception) {
            $this->rollBackIfNeeded();
            throw $exception;
        }
    }

    public function logout(?string $rawToken): bool
    {
        if ($rawToken === null || trim($rawToken) === '') {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                'SELECT id, revoked_at FROM refresh_tokens WHERE token_hash = :token_hash FOR UPDATE'
            );
            $statement->execute(['token_hash' => hash('sha256', trim($rawToken))]);
            $row = $statement->fetch();
            if (!is_array($row)) {
                $this->pdo->commit();
                return false;
            }

            if ($row['revoked_at'] === null) {
                $revoke = $this->pdo->prepare(
                    'UPDATE refresh_tokens SET revoked_at = UTC_TIMESTAMP() WHERE id = :id AND revoked_at IS NULL'
                );
                $revoke->execute(['id' => $row['id']]);
                if ($revoke->rowCount() !== 1) {
                    throw new HttpException(401, 'Refresh token is invalid or expired. Please sign in again.');
                }
            }

            $this->pdo->commit();
            return true;
        } catch (\Throwable $exception) {
            $this->rollBackIfNeeded();
            throw $exception;
        }
    }

    /** Validate the signature, then reload the user's current role from MySQL. */
    public function authenticatedUser(string $token): ?array
    {
        $claims = $this->jwt->verify($token);
        if ($claims === null) {
            return null;
        }

        $statement = $this->pdo->prepare(
            'SELECT u.id, u.name, u.email, r.name AS role
             FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE u.id = :id'
        );
        $statement->execute(['id' => $claims['sub']]);
        $user = $statement->fetch();

        return is_array($user) ? $this->publicUser($user) : null;
    }

    private function validateIdentity(string $name, string $email, string $password): void
    {
        $name = trim($name);
        $email = strtolower(trim($email));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            throw new HttpException(400, 'Name must be between 2 and 80 characters.');
        }
        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(400, 'Please provide a valid email address.');
        }
        if (strlen($password) < 8) {
            throw new HttpException(400, 'Password must be at least 8 characters long.');
        }
    }

    private function roleId(string $role): int
    {
        $statement = $this->pdo->prepare('SELECT id FROM roles WHERE name = :name');
        $statement->execute(['name' => $role]);
        $id = $statement->fetchColumn();
        if ($id === false) {
            throw new \RuntimeException('Required role is missing from the database.');
        }

        return (int) $id;
    }

    private function insertUser(string $name, string $email, string $password, int $roleId, string $role): array
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO users (name, email, password_hash, role_id)
             VALUES (:name, :email, :password_hash, :role_id)'
        );
        $statement->execute([
            'name' => trim($name),
            'email' => strtolower(trim($email)),
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role_id' => $roleId,
        ]);

        return [
            'id' => (int) $this->pdo->lastInsertId(),
            'name' => trim($name),
            'email' => strtolower(trim($email)),
            'role' => $role,
        ];
    }

    private function createSession(array $user): array
    {
        $access = $this->jwt->issue($user);
        $refreshToken = bin2hex(random_bytes(32));
        $refreshExpiresAt = gmdate('Y-m-d H:i:s', time() + self::REFRESH_TTL_DAYS * 86400);
        $statement = $this->pdo->prepare(
            'INSERT INTO refresh_tokens (user_id, token_hash, expires_at)
             VALUES (:user_id, :token_hash, :expires_at)'
        );
        $statement->execute([
            'user_id' => $user['id'],
            'token_hash' => hash('sha256', $refreshToken),
            'expires_at' => $refreshExpiresAt,
        ]);

        return [
            'user' => $user,
            'accessToken' => $access['token'],
            'expiresIn' => $access['expiresIn'],
            'expiresAt' => $access['expiresAt'],
            'refreshToken' => $refreshToken,
            'refreshTokenExpiresAt' => $refreshExpiresAt,
        ];
    }

    private function publicUser(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'email' => (string) $row['email'],
            'role' => (string) $row['role'],
        ];
    }

    private function rollBackIfNeeded(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function throwDuplicateEmailIfNeeded(PDOException $exception): void
    {
        // Match MySQL's duplicate-key code specifically, not other SQLSTATE 23000
        // cases such as a missing foreign-key parent.
        $driverCode = $exception->errorInfo[1] ?? null;
        if ($exception->getCode() === '23000' && (int) $driverCode === 1062) {
            throw new HttpException(409, 'An account with this email already exists.');
        }
    }
}
