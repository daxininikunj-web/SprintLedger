<?php

declare(strict_types=1);

namespace SprintLedger\Controllers;

use SprintLedger\Http\HttpException;
use SprintLedger\Http\Request;
use SprintLedger\Http\Response;
use SprintLedger\Middleware\AuthMiddleware;
use SprintLedger\Services\TaskService;

/** Translates authenticated HTTP task requests to service calls and JSON. */
final class TaskController
{
    public function __construct(
        private readonly TaskService $taskService,
        private readonly AuthMiddleware $authMiddleware
    ) {
    }

    public function index(Request $request): Response
    {
        $user = $this->authMiddleware->requireAuthenticatedUser($request);
        $query = [];
        foreach (['status', 'priority', 'search', 'ownerId', 'overdue', 'page', 'limit'] as $key) {
            // Reading through Request rejects query values such as status[]=todo.
            $value = $request->query($key, '');
            if ($value !== '') {
                $query[$key] = $value;
            }
        }

        return Response::json($this->taskService->list($query, $user));
    }

    public function create(Request $request): Response
    {
        $user = $this->authMiddleware->requireAuthenticatedUser($request);
        return Response::json($this->taskService->create($request->json(), $user), 201);
    }

    public function update(Request $request, string $id): Response
    {
        $user = $this->authMiddleware->requireAuthenticatedUser($request);
        $taskId = $this->parseTaskId($id);
        return Response::json($this->taskService->update($taskId, $request->json(), $user));
    }

    public function delete(Request $request, string $id): Response
    {
        $user = $this->authMiddleware->requireAuthenticatedUser($request);
        $taskId = $this->parseTaskId($id);
        return Response::json($this->taskService->delete($taskId, $user));
    }

    public function seed(Request $request): Response
    {
        $user = $this->authMiddleware->requireAuthenticatedUser($request);
        return Response::json($this->taskService->seed($user), 201);
    }

    private function parseTaskId(string $value): int
    {
        $taskId = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($taskId === false) {
            throw new HttpException(400, 'Invalid task ID.');
        }
        return (int) $taskId;
    }
}
