<?php

declare(strict_types=1);

namespace SprintLedger\Repositories;

use PDO;

/** Contains the prepared SQL used by the task service. */
final class TaskRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{tasks: array, total: int, summary: array} */
    public function listTasks(array $filters, ?int $ownerId, int $page, int $limit, int $currentUserId): array
    {
        $conditions = [];
        $parameters = [];

        if ($ownerId !== null) {
            $conditions[] = 't.user_id = :owner_id';
            $parameters['owner_id'] = $ownerId;
        } elseif ($currentUserId > 0) {
            // A null owner filter is used only for an admin-wide listing.
            $conditions[] = 't.user_id = :current_user_id';
            $parameters['current_user_id'] = $currentUserId;
        }

        if ($filters['status'] !== 'all') {
            $conditions[] = 't.status = :status';
            $parameters['status'] = $filters['status'];
        }
        if ($filters['priority'] !== 'all') {
            $conditions[] = 't.priority = :priority';
            $parameters['priority'] = $filters['priority'];
        }
        if ($filters['search'] !== '') {
            $conditions[] = '(t.title LIKE :title_search OR t.description LIKE :description_search)';
            $pattern = '%' . $filters['search'] . '%';
            $parameters['title_search'] = $pattern;
            $parameters['description_search'] = $pattern;
        }
        if ($filters['overdue']) {
            $conditions[] = "t.status <> 'done' AND t.due_date IS NOT NULL AND t.due_date < UTC_DATE()";
        }

        $whereSql = $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions);
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM tasks t {$whereSql}");
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $sql = "SELECT t.id, t.title, t.description, t.status, t.priority, t.due_date,
                       t.user_id, t.created_at, t.updated_at,
                       u.name AS owner_name, u.email AS owner_email, r.name AS owner_role
                FROM tasks t
                INNER JOIN users u ON u.id = t.user_id
                INNER JOIN roles r ON r.id = u.role_id
                {$whereSql}
                ORDER BY CASE t.status WHEN 'in-progress' THEN 1 WHEN 'todo' THEN 2 ELSE 3 END,
                         CASE WHEN t.due_date IS NULL THEN 1 ELSE 0 END,
                         t.due_date ASC, t.id DESC
                LIMIT :limit OFFSET :offset";
        $statement = $this->pdo->prepare($sql);
        foreach ($parameters as $name => $value) {
            $statement->bindValue(':' . $name, $value);
        }
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
        $statement->execute();
        $tasks = $statement->fetchAll(PDO::FETCH_ASSOC);

        // The UI's summary is scoped by owner, but is intentionally independent
        // of status, priority, search, and pagination filters (Express behavior).
        $summaryConditions = [];
        $summaryParameters = [];
        if ($ownerId !== null) {
            $summaryConditions[] = 'user_id = :summary_owner_id';
            $summaryParameters['summary_owner_id'] = $ownerId;
        } elseif ($currentUserId > 0) {
            $summaryConditions[] = 'user_id = :summary_current_user_id';
            $summaryParameters['summary_current_user_id'] = $currentUserId;
        }
        $summaryWhere = $summaryConditions === [] ? '' : 'WHERE ' . implode(' AND ', $summaryConditions);
        $summaryStatement = $this->pdo->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(status = 'todo'), 0) AS todo,
                    COALESCE(SUM(status = 'in-progress'), 0) AS inProgress,
                    COALESCE(SUM(status = 'done'), 0) AS done,
                    COALESCE(SUM(status <> 'done' AND due_date IS NOT NULL AND due_date < UTC_DATE()), 0) AS overdue
             FROM tasks {$summaryWhere}"
        );
        $summaryStatement->execute($summaryParameters);
        $summary = $summaryStatement->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'tasks' => array_map([$this, 'normalizeTask'], $tasks),
            'total' => $total,
            'summary' => [
                'total' => (int) ($summary['total'] ?? 0),
                'todo' => (int) ($summary['todo'] ?? 0),
                'inProgress' => (int) ($summary['inProgress'] ?? 0),
                'done' => (int) ($summary['done'] ?? 0),
                'overdue' => (int) ($summary['overdue'] ?? 0),
            ],
        ];
    }

    public function findTask(int $taskId, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT * FROM tasks WHERE id = :id' . ($forUpdate ? ' FOR UPDATE' : '');
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['id' => $taskId]);
        $task = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($task) ? $task : null;
    }

    public function findTaskWithOwner(int $taskId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT t.id, t.title, t.description, t.status, t.priority, t.due_date,
                    t.user_id, t.created_at, t.updated_at,
                    u.name AS owner_name, u.email AS owner_email, r.name AS owner_role
             FROM tasks t INNER JOIN users u ON u.id = t.user_id
             INNER JOIN roles r ON r.id = u.role_id WHERE t.id = :id'
        );
        $statement->execute(['id' => $taskId]);
        $task = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($task) ? $this->normalizeTask($task) : null;
    }

    public function userExists(int $userId): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);
        return $statement->fetchColumn() !== false;
    }

    public function insertTask(array $task): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO tasks (title, description, status, priority, due_date, user_id)
             VALUES (:title, :description, :status, :priority, :due_date, :user_id)'
        );
        $statement->execute($task);
        return (int) $this->pdo->lastInsertId();
    }

    public function updateTask(int $taskId, array $task): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE tasks SET title = :title, description = :description, status = :status,
                              priority = :priority, due_date = :due_date, user_id = :user_id
             WHERE id = :id'
        );
        $statement->execute($task + ['id' => $taskId]);
    }

    public function deleteTask(int $taskId): void
    {
        $statement = $this->pdo->prepare('DELETE FROM tasks WHERE id = :id');
        $statement->execute(['id' => $taskId]);
    }

    public function recordAudit(int $actorId, string $action, int $taskId, string $details): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO audit_logs (actor_user_id, action, target_type, target_id, details)
             VALUES (:actor_id, :action, :target_type, :target_id, :details)'
        );
        $statement->execute([
            'actor_id' => $actorId,
            'action' => $action,
            'target_type' => 'task',
            'target_id' => $taskId,
            'details' => $details,
        ]);
    }

    public function insertSampleTasks(int $ownerId, array $samples): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO tasks (title, description, status, priority, due_date, user_id)
             VALUES (:title, :description, :status, :priority, :due_date, :user_id)'
        );
        foreach ($samples as $sample) {
            $statement->execute($sample + ['user_id' => $ownerId]);
        }
    }

    private function normalizeTask(array $task): array
    {
        foreach (['id', 'user_id'] as $numericField) {
            if (isset($task[$numericField])) {
                $task[$numericField] = (int) $task[$numericField];
            }
        }
        return $task;
    }
}
