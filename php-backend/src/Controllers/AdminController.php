<?php

declare(strict_types=1);

namespace SprintLedger\Controllers;

use SprintLedger\Http\Request;
use SprintLedger\Http\Response;
use SprintLedger\Middleware\AuthMiddleware;
use SprintLedger\Services\AdminService;

/** Handles administrator-only read requests for dashboard data. */
final class AdminController
{
    public function __construct(
        private readonly AdminService $adminService,
        private readonly AuthMiddleware $authMiddleware
    ) {
    }

    public function users(Request $request): Response
    {
        $user = $this->authMiddleware->requireAuthenticatedUser($request);
        $this->authMiddleware->requireRole($user, 'admin');

        return Response::json($this->adminService->listUsers());
    }

    public function auditLogs(Request $request): Response
    {
        $user = $this->authMiddleware->requireAuthenticatedUser($request);
        $this->authMiddleware->requireRole($user, 'admin');

        return Response::json($this->adminService->listAuditLogs());
    }
}
