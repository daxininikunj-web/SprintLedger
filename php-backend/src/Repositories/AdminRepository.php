<?php

declare(strict_types=1);

namespace SprintLedger\Repositories;

use PDO;

/** Contains the read-only SQL used by the administrator dashboard. */
final class AdminRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<int, array<string, int|string>> */
    public function listUsers(): array
    {
        $statement = $this->pdo->query(
            "SELECT u.id, u.name, u.email, r.name AS role, u.created_at,
                    COUNT(t.id) AS total_tasks,
                    COALESCE(SUM(t.status = 'todo'), 0) AS todo_count,
                    COALESCE(SUM(t.status = 'in-progress'), 0) AS in_progress_count,
                    COALESCE(SUM(t.status = 'done'), 0) AS done_count
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             LEFT JOIN tasks t ON t.user_id = u.id
             GROUP BY u.id, u.name, u.email, r.name, u.created_at
             ORDER BY u.created_at DESC, u.id DESC"
        );

        $users = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as &$user) {
            foreach (['id', 'total_tasks', 'todo_count', 'in_progress_count', 'done_count'] as $field) {
                $user[$field] = (int) $user[$field];
            }
        }
        unset($user);

        return $users;
    }

    /** @return array<int, array<string, int|string|null>> */
    public function listAuditLogs(): array
    {
        // The fixed limit bounds response size. LEFT JOIN preserves log rows
        // safely if the related actor record is unavailable.
        $statement = $this->pdo->query(
            "SELECT al.id, al.action, al.target_type, al.target_id, al.details, al.created_at,
                    COALESCE(actor.name, 'Unavailable user') AS actor_name,
                    COALESCE(actor.email, '') AS actor_email
             FROM audit_logs al
             LEFT JOIN users actor ON actor.id = al.actor_user_id
             ORDER BY al.created_at DESC, al.id DESC
             LIMIT 100"
        );

        $logs = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($logs as &$log) {
            $log['id'] = (int) $log['id'];
            $log['target_id'] = $log['target_id'] === null ? null : (int) $log['target_id'];
        }
        unset($log);

        return $logs;
    }
}
