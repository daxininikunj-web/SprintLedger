<?php

declare(strict_types=1);

namespace SprintLedger\Services;

use SprintLedger\Repositories\AdminRepository;

/** Provides the administrator dashboard's read-only data. */
final class AdminService
{
    public function __construct(private readonly AdminRepository $adminRepository)
    {
    }

    public function listUsers(): array
    {
        return ['users' => $this->adminRepository->listUsers()];
    }

    public function listAuditLogs(): array
    {
        return ['logs' => $this->adminRepository->listAuditLogs()];
    }
}
