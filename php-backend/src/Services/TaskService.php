<?php

declare(strict_types=1);

namespace SprintLedger\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use SprintLedger\Http\HttpException;
use SprintLedger\Repositories\TaskRepository;
use Throwable;

/** Applies task validation, ownership rules, and transaction boundaries. */
final class TaskService
{
    private const VALID_STATUSES = ['todo', 'in-progress', 'done'];
    private const VALID_PRIORITIES = ['low', 'medium', 'high', 'urgent'];

    private readonly TaskRepository $tasks;

    public function __construct(private readonly PDO $pdo)
    {
        $this->tasks = new TaskRepository($pdo);
    }

    public function list(array $query, array $authUser): array
    {
        $role = (string) ($authUser['role'] ?? '');
        $userId = (int) ($authUser['id'] ?? 0);
        $status = $this->queryString($query, 'status', 'all');
        $priority = $this->queryString($query, 'priority', 'all');
        $search = trim($this->queryString($query, 'search', ''));
        $overdueValue = $this->queryString($query, 'overdue', '0');

        if ($status !== 'all' && !in_array($status, self::VALID_STATUSES, true)) {
            throw new HttpException(400, 'Invalid status filter.');
        }
        if ($priority !== 'all' && !in_array($priority, self::VALID_PRIORITIES, true)) {
            throw new HttpException(400, 'Invalid priority filter.');
        }
        if (!in_array($overdueValue, ['0', '1'], true)) {
            throw new HttpException(400, 'Invalid overdue filter.');
        }
        if (mb_strlen($search, 'UTF-8') > 200) {
            throw new HttpException(400, 'Search text cannot exceed 200 characters.');
        }

        $page = $this->positiveQueryInteger($query, 'page', 1, PHP_INT_MAX);
        $limit = $this->positiveQueryInteger($query, 'limit', 8, 50);
        if (($page - 1) > intdiv(PHP_INT_MAX, $limit)) {
            throw new HttpException(400, 'Page is too large.');
        }

        $ownerFilter = null;
        if ($role === 'admin') {
            $ownerValue = $this->queryString($query, 'ownerId', 'all');
            if ($ownerValue !== '' && $ownerValue !== 'all') {
                $ownerFilter = filter_var($ownerValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($ownerFilter === false) {
                    throw new HttpException(400, 'Invalid ownerId filter.');
                }
            }
        }

        // For a regular user we always pass their authenticated ID. Any
        // ownerId query value is ignored, so it can never broaden access.
        $scopeUserId = $role === 'admin' ? 0 : $userId;
        $result = $this->tasks->listTasks(
            ['status' => $status, 'priority' => $priority, 'search' => $search, 'overdue' => $overdueValue === '1'],
            $ownerFilter === null ? ($role === 'admin' ? null : $userId) : (int) $ownerFilter,
            $page,
            $limit,
            $scopeUserId
        );

        return [
            'tasks' => $result['tasks'],
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $result['total'],
                'totalPages' => max(1, (int) ceil($result['total'] / $limit)),
            ],
            'summary' => $result['summary'],
        ];
    }

    public function create(array $body, array $authUser): array
    {
        $this->rejectUnknownFields($body, ['title', 'description', 'status', 'priority', 'due_date', 'user_id']);
        $actorId = (int) $authUser['id'];
        $role = (string) $authUser['role'];
        $data = $this->validatedTaskFields($body, null);
        $ownerId = $actorId;

        if (array_key_exists('user_id', $body) && $body['user_id'] !== null) {
            $requestedOwner = $this->positiveId($body['user_id'], 'user_id');
            if ($role !== 'admin' && $requestedOwner !== $actorId) {
                throw new HttpException(403, 'Forbidden. You can only create tasks for yourself.');
            }
            $ownerId = $requestedOwner;
        }
        $data['user_id'] = $ownerId;

        return $this->transactional(function () use ($actorId, $role, $ownerId, $data): array {
            if (!$this->tasks->userExists($ownerId)) {
                throw new HttpException(400, 'Assigned owner user_id does not exist.');
            }
            $taskId = $this->tasks->insertTask($data);
            if ($role === 'admin' && $ownerId !== $actorId) {
                $this->tasks->recordAudit(
                    $actorId,
                    'ASSIGN_TASK',
                    $taskId,
                    'Admin created task assigned to user #' . $ownerId . '.'
                );
            }
            return $this->requiredTask($taskId);
        });
    }

    public function update(int $taskId, array $body, array $authUser): array
    {
        $this->rejectUnknownFields($body, ['title', 'description', 'status', 'priority', 'due_date', 'user_id']);
        if ($body === []) {
            throw new HttpException(400, 'At least one task field must be supplied.');
        }

        return $this->transactional(function () use ($taskId, $body, $authUser): array {
            $existing = $this->tasks->findTask($taskId, true);
            if ($existing === null) {
                throw new HttpException(404, 'Task not found.');
            }

            $actorId = (int) $authUser['id'];
            $role = (string) $authUser['role'];
            $previousOwnerId = (int) $existing['user_id'];
            if ($role !== 'admin' && $previousOwnerId !== $actorId) {
                throw new HttpException(403, 'Forbidden. You can only modify your own tasks.');
            }

            $data = $this->validatedTaskFields($body, $existing);
            $ownerId = $previousOwnerId;
            if (array_key_exists('user_id', $body)) {
                $ownerId = $body['user_id'] === null
                    ? $previousOwnerId
                    : $this->positiveId($body['user_id'], 'user_id');
                if ($role !== 'admin' && $ownerId !== $actorId) {
                    throw new HttpException(403, 'Forbidden. Only admins can reassign task ownership.');
                }
                if (!$this->tasks->userExists($ownerId)) {
                    throw new HttpException(400, 'Target owner user_id does not exist.');
                }
            }
            $data['user_id'] = $ownerId;
            $this->tasks->updateTask($taskId, $data);

            if ($role === 'admin' && ($previousOwnerId !== $actorId || $ownerId !== $previousOwnerId)) {
                $this->tasks->recordAudit(
                    $actorId,
                    'ADMIN_UPDATE_TASK',
                    $taskId,
                    'Admin updated task previously owned by user #' . $previousOwnerId . '.'
                );
            }

            return $this->requiredTask($taskId);
        });
    }

    public function delete(int $taskId, array $authUser): array
    {
        return $this->transactional(function () use ($taskId, $authUser): array {
            $existing = $this->tasks->findTask($taskId, true);
            if ($existing === null) {
                throw new HttpException(404, 'Task not found.');
            }

            $actorId = (int) $authUser['id'];
            $role = (string) $authUser['role'];
            $ownerId = (int) $existing['user_id'];
            if ($role !== 'admin' && $ownerId !== $actorId) {
                throw new HttpException(403, 'Forbidden. You can only delete your own tasks.');
            }

            if ($role === 'admin') {
                $this->tasks->recordAudit(
                    $actorId,
                    'ADMIN_DELETE_TASK',
                    $taskId,
                    'Admin deleted task owned by user #' . $ownerId . '.'
                );
            }
            $this->tasks->deleteTask($taskId);
            return ['deleted' => true, 'id' => $taskId];
        });
    }

    public function seed(array $authUser): array
    {
        $ownerId = (int) $authUser['id'];
        $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
        $date = static fn (int $days): string => $today->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
        $samples = [
            ['title' => 'Finalize the quarterly project update', 'description' => 'Gather progress, key decisions, and upcoming milestones for the stakeholder review.', 'status' => 'done', 'priority' => 'high', 'due_date' => $date(-1)],
            ['title' => 'Prepare the client onboarding checklist', 'description' => 'Document the information and approvals needed before a new client kickoff.', 'status' => 'in-progress', 'priority' => 'urgent', 'due_date' => $date(1)],
            ['title' => 'Review the customer feedback summary', 'description' => 'Group recent feedback into themes and identify follow-up actions for the team.', 'status' => 'in-progress', 'priority' => 'high', 'due_date' => $date(2)],
            ['title' => 'Schedule the next team planning session', 'description' => 'Confirm availability, share the agenda, and invite project contributors.', 'status' => 'todo', 'priority' => 'medium', 'due_date' => $date(4)],
            ['title' => 'Update the project delivery timeline', 'description' => 'Reflect current milestones, dependencies, and target completion dates.', 'status' => 'todo', 'priority' => 'medium', 'due_date' => $date(6)],
            ['title' => 'Share the monthly performance report', 'description' => 'Collect team metrics and prepare a concise summary for business stakeholders.', 'status' => 'todo', 'priority' => 'low', 'due_date' => $date(9)],
        ];

        $this->transactional(function () use ($ownerId, $samples): void {
            $this->tasks->insertSampleTasks($ownerId, $samples);
        });
        return ['inserted' => count($samples)];
    }

    private function validatedTaskFields(array $input, ?array $existing): array
    {
        $title = array_key_exists('title', $input) ? $input['title'] : ($existing['title'] ?? '');
        if (!is_string($title)) {
            throw new HttpException(400, 'Task title must be a string.');
        }
        $title = trim($title);
        $titleLength = mb_strlen($title, 'UTF-8');
        if ($titleLength < 2 || $titleLength > 160) {
            throw new HttpException(400, 'Task title must be between 2 and 160 characters.');
        }

        $description = array_key_exists('description', $input) ? $input['description'] : ($existing['description'] ?? '');
        if (!is_string($description)) {
            throw new HttpException(400, 'Description must be a string.');
        }
        $description = trim($description);
        if (mb_strlen($description, 'UTF-8') > 4000) {
            throw new HttpException(400, 'Description cannot exceed 4000 characters.');
        }

        $status = array_key_exists('status', $input) ? $input['status'] : ($existing['status'] ?? 'todo');
        if (!is_string($status) || !in_array($status, self::VALID_STATUSES, true)) {
            throw new HttpException(400, 'Status must be todo, in-progress, or done.');
        }
        $priority = array_key_exists('priority', $input) ? $input['priority'] : ($existing['priority'] ?? 'medium');
        if (!is_string($priority) || !in_array($priority, self::VALID_PRIORITIES, true)) {
            throw new HttpException(400, 'Priority must be low, medium, high, or urgent.');
        }

        $dueDate = array_key_exists('due_date', $input) ? $input['due_date'] : ($existing['due_date'] ?? null);
        if (is_string($dueDate)) {
            $dueDate = trim($dueDate);
        }
        if ($dueDate === '') {
            $dueDate = null;
        }
        if ($dueDate !== null && (!is_string($dueDate) || !$this->isValidDate($dueDate))) {
            throw new HttpException(400, 'Due date must be a valid date formatted as YYYY-MM-DD.');
        }

        return [
            'title' => $title,
            'description' => $description,
            'status' => $status,
            'priority' => $priority,
            'due_date' => $dueDate,
        ];
    }

    private function isValidDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        return $date !== false
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $date->format('Y-m-d') === $value;
    }

    private function positiveId(mixed $value, string $field): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new HttpException(400, $field . ' must be a positive integer.');
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($number === false) {
            throw new HttpException(400, $field . ' must be a positive integer.');
        }
        return (int) $number;
    }

    private function queryString(array $query, string $field, string $default): string
    {
        $value = $query[$field] ?? $default;
        if (!is_string($value) && !is_int($value)) {
            throw new HttpException(400, 'Query parameters must have a single value.');
        }
        return (string) $value;
    }

    private function positiveQueryInteger(array $query, string $field, int $default, int $maximum): int
    {
        $value = $this->queryString($query, $field, (string) $default);
        if (!preg_match('/^[1-9][0-9]*$/', $value)) {
            throw new HttpException(400, 'Invalid ' . $field . ' value.');
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $maximum]]);
        if ($number === false) {
            throw new HttpException(400, 'Invalid ' . $field . ' value.');
        }
        return (int) $number;
    }

    private function rejectUnknownFields(array $body, array $allowed): void
    {
        $unknown = array_diff(array_keys($body), $allowed);
        if ($unknown !== []) {
            throw new HttpException(400, 'Request contains unsupported task fields.');
        }
    }

    private function requiredTask(int $taskId): array
    {
        $task = $this->tasks->findTaskWithOwner($taskId);
        if ($task === null) {
            throw new \RuntimeException('Task insert or update could not be read back.');
        }
        return ['task' => $task];
    }

    private function transactional(callable $operation): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $operation();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
