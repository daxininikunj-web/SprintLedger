<?php

declare(strict_types=1);

namespace SprintLedger\Services;

use PDO;
use PDOException;
use RuntimeException;

/** Creates the first administrator only for the owner-run command-line workflow. */
final class AdminProvisioningService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function createInitialAdmin(string $name, string $email, string $password): int
    {
        $name = trim($name);
        $email = strtolower(trim($email));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            throw new RuntimeException('Name must be between 2 and 80 characters.');
        }
        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Please provide a valid email address.');
        }
        if (strlen($password) < 8 || strlen($password) > 4096) {
            throw new RuntimeException('Password must be at least 8 characters long.');
        }

        $this->pdo->beginTransaction();
        try {
            // The seeded admin role row is the common lock for competing CLI runs.
            $roleQuery = $this->pdo->prepare("SELECT id FROM roles WHERE name = 'admin' FOR UPDATE");
            $roleQuery->execute();
            $roleId = $roleQuery->fetchColumn();
            if ($roleId === false) {
                throw new RuntimeException('Required admin role is missing from the database.');
            }

            $adminCount = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE role_id = :role_id');
            $adminCount->execute(['role_id' => $roleId]);
            if ((int) $adminCount->fetchColumn() > 0) {
                throw new RuntimeException('An administrator already exists; no account was created.');
            }

            $insertUser = $this->pdo->prepare(
                'INSERT INTO users (name, email, password_hash, role_id)
                 VALUES (:name, :email, :password_hash, :role_id)'
            );
            $insertUser->execute([
                'name' => $name,
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role_id' => $roleId,
            ]);
            $userId = (int) $this->pdo->lastInsertId();

            $audit = $this->pdo->prepare(
                "INSERT INTO audit_logs (actor_user_id, action, target_type, target_id, details)
                 VALUES (:actor_id, 'ADMIN_BOOTSTRAP', 'user', :target_id, 'Created initial administrator from CLI.')"
            );
            $audit->execute(['actor_id' => $userId, 'target_id' => $userId]);
            $this->pdo->commit();
            return $userId;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception instanceof PDOException
                && $exception->getCode() === '23000'
                && (int) ($exception->errorInfo[1] ?? 0) === 1062
            ) {
                throw new RuntimeException('That email address is already in use; no account was created.');
            }
            throw $exception;
        }
    }
}
