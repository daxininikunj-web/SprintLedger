<?php

declare(strict_types=1);

namespace SprintLedger\Middleware;

use SprintLedger\Http\HttpException;
use SprintLedger\Http\Request;
use SprintLedger\Services\AuthService;

/** Converts a Bearer access token into a current, database-backed user identity. */
final class AuthMiddleware
{
    public function __construct(private readonly AuthService $authService)
    {
    }

    public function requireAuthenticatedUser(Request $request): array
    {
        $authorization = $request->header('Authorization') ?? '';
        if (!str_starts_with($authorization, 'Bearer ')) {
            throw new HttpException(401, 'Authentication required. Provide a valid Bearer token.');
        }

        $token = trim(substr($authorization, strlen('Bearer ')));
        $user = $token === '' ? null : $this->authService->authenticatedUser($token);
        if ($user === null) {
            throw new HttpException(401, 'Session expired or invalid token. Please sign in or refresh.');
        }

        return $user;
    }

    /** Recheck the live database role instead of trusting a role supplied by a client. */
    public function requireRole(array $user, string $role): void
    {
        if (($user['role'] ?? null) !== $role) {
            throw new HttpException(403, 'Forbidden. Required role is not available.');
        }
    }
}
