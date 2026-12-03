<?php

declare(strict_types=1);

use SprintLedger\Database\ConnectionFactory;
use SprintLedger\Controllers\AuthController;
use SprintLedger\Controllers\AdminController;
use SprintLedger\Controllers\PasswordResetController;
use SprintLedger\Controllers\TaskController;
use SprintLedger\Http\HttpException;
use SprintLedger\Http\Request;
use SprintLedger\Http\Response;
use SprintLedger\Middleware\AuthMiddleware;
use SprintLedger\Middleware\AuthRequestGuard;
use SprintLedger\Services\AuthService;
use SprintLedger\Services\AdminService;
use SprintLedger\Services\PasswordResetRateLimiter;
use SprintLedger\Services\PasswordResetService;
use SprintLedger\Services\ResetEmailDelivery;
use SprintLedger\Services\TaskService;
use SprintLedger\Repositories\AdminRepository;

require_once __DIR__ . '/../src/Http/Request.php';
require_once __DIR__ . '/../src/Http/Response.php';
require_once __DIR__ . '/../src/Http/HttpException.php';
require_once __DIR__ . '/../src/Http/AuthCookie.php';
require_once __DIR__ . '/../src/Database/ConnectionFactory.php';
require_once __DIR__ . '/../src/Services/JwtService.php';
require_once __DIR__ . '/../src/Services/AuthService.php';
require_once __DIR__ . '/../src/Services/PasswordResetRateLimiter.php';
require_once __DIR__ . '/../src/Services/ResetEmailDelivery.php';
require_once __DIR__ . '/../src/Services/PasswordResetService.php';
require_once __DIR__ . '/../src/Repositories/TaskRepository.php';
require_once __DIR__ . '/../src/Repositories/AdminRepository.php';
require_once __DIR__ . '/../src/Services/TaskService.php';
require_once __DIR__ . '/../src/Middleware/AuthMiddleware.php';
require_once __DIR__ . '/../src/Middleware/AuthRequestGuard.php';
require_once __DIR__ . '/../src/Controllers/AuthController.php';
require_once __DIR__ . '/../src/Controllers/PasswordResetController.php';
require_once __DIR__ . '/../src/Controllers/TaskController.php';
require_once __DIR__ . '/../src/Services/AdminService.php';
require_once __DIR__ . '/../src/Controllers/AdminController.php';

// This front controller is the single PHP entry point: every API request is
// inspected here and sent to the matching handler.
$request = Request::fromGlobals();

if ($request->path() === '/api/health') {
    if ($request->method() !== 'GET') {
        Response::json(
            ['error' => 'Method not allowed.'],
            405,
            ['Allow' => 'GET']
        )->send();
        exit;
    }

    $healthCheckStage = 'pdo_connect';

    try {
        // Creating PDO opens the configured MySQL connection. SELECT 1 checks
        // that the connection can execute a simple query, without reading data.
        $pdo = ConnectionFactory::fromEnvironment();
        $healthCheckStage = 'database_probe';
        $pdo->query('SELECT 1')->fetchColumn();
        unset($pdo);

        Response::json([
            'ok' => true,
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        ])->send();
    } catch (Throwable $exception) {
        // Temporary diagnostics contain names/presence and numeric error codes
        // only. Never log environment values, exception messages from PDO, or a DSN.
        $environmentStatus = [];
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $name) {
            $value = getenv($name);
            $environmentStatus[] = $name . '=' . ($value === false || $value === '' ? 'missing' : 'set');
        }

        $safeReason = '';
        if ($exception instanceof RuntimeException) {
            $knownConfigurationErrors = [
                'DB_HOST is not set in the environment.',
                'DB_PORT is not set in the environment.',
                'DB_USER is not set in the environment.',
                'DB_PASSWORD is not set in the environment.',
                'Use a restricted application database user, not root.',
            ];
            if (in_array($exception->getMessage(), $knownConfigurationErrors, true)) {
                $safeReason = '; configuration=' . $exception->getMessage();
            }
        }

        $pdoCodes = '';
        if ($exception instanceof PDOException) {
            $sqlState = $exception->errorInfo[0] ?? $exception->getCode();
            $driverCode = $exception->errorInfo[1] ?? 'unknown';
            $pdoCodes = '; sqlstate=' . (string) $sqlState . '; driver_code=' . (string) $driverCode;
        }

        error_log(
            '[SprintLedger health diagnostic] stage=' . $healthCheckStage
            . '; exception=' . get_class($exception)
            . '; code=' . (string) $exception->getCode()
            . $pdoCodes
            . $safeReason
            . '; environment=' . implode(',', $environmentStatus)
        );

        // Keep database errors, credentials, and stack details out of HTTP output.
        Response::json(
            ['ok' => false, 'error' => 'Service temporarily unavailable.'],
            503
        )->send();
    }

    exit;
}

// Keep the route table explicit: request paths never become class or file names.
$authRoutes = [
    '/api/auth/register' => 'POST',
    '/api/auth/login' => 'POST',
    '/api/auth/refresh' => 'POST',
    '/api/auth/logout' => 'POST',
    '/api/auth/me' => 'GET',
];

$passwordResetRoutes = [
    '/api/auth/password-reset/request' => 'POST',
    '/api/auth/password-reset/validate' => 'POST',
    '/api/auth/password-reset/confirm' => 'POST',
];

if (array_key_exists($request->path(), $passwordResetRoutes)) {
    $requiredMethod = $passwordResetRoutes[$request->path()];
    if ($request->method() !== $requiredMethod) {
        Response::json(['error' => 'Method not allowed.'], 405, ['Allow' => $requiredMethod])->send();
        exit;
    }

    try {
        $pdo = ConnectionFactory::fromEnvironment();
        $rateKey = getenv('RESET_RATE_LIMIT_KEY');
        if ($rateKey === false || $rateKey === '') {
            throw new RuntimeException('RESET_RATE_LIMIT_KEY is not configured.');
        }
        $service = new PasswordResetService(
            $pdo,
            new PasswordResetRateLimiter($pdo, $rateKey),
            new ResetEmailDelivery()
        );
        $controller = new PasswordResetController($service);
        $response = match ($request->path()) {
            '/api/auth/password-reset/request' => $controller->request($request),
            '/api/auth/password-reset/validate' => $controller->validate($request),
            '/api/auth/password-reset/confirm' => $controller->confirm($request),
        };
        $response->send();
    } catch (HttpException $exception) {
        Response::json(['error' => $exception->getMessage()], $exception->statusCode)->send();
    } catch (Throwable $exception) {
        error_log('[SprintLedger password reset] request unavailable; exception=' . get_class($exception)
            . '; code=' . (string) $exception->getCode());
        Response::json(['error' => 'Password reset service temporarily unavailable.'], 503)->send();
    }

    exit;
}

if (array_key_exists($request->path(), $authRoutes)) {
    $requiredMethod = $authRoutes[$request->path()];
    if ($request->method() !== $requiredMethod) {
        Response::json(
            ['error' => 'Method not allowed.'],
            405,
            ['Allow' => $requiredMethod]
        )->send();
        exit;
    }

    try {
        $pdo = ConnectionFactory::fromEnvironment();
        $authService = AuthService::fromEnvironment($pdo);
        $controller = new AuthController($authService, new AuthRequestGuard());
        $middleware = new AuthMiddleware($authService);

        $response = match ($request->path()) {
            '/api/auth/register' => $controller->register($request),
            '/api/auth/login' => $controller->login($request),
            '/api/auth/refresh' => $controller->refresh($request),
            '/api/auth/logout' => $controller->logout($request),
            '/api/auth/me' => $controller->me($request, $middleware),
        };
        $response->send();
    } catch (HttpException $exception) {
        Response::json(['error' => $exception->getMessage()], $exception->statusCode)->send();
    } catch (Throwable $exception) {
        // Log only exception location and PDO numeric diagnostics, never messages or SQL data.
        $pdoDiagnostics = '';
        if ($exception instanceof PDOException) {
            $errorInfo = $exception->errorInfo ?? null;
            $rawSqlState = is_array($errorInfo) ? ($errorInfo[0] ?? null) : null;
            $rawDriverCode = is_array($errorInfo) ? ($errorInfo[1] ?? null) : null;
            $sqlState = is_string($rawSqlState) && preg_match('/^[A-Z0-9]{5}$/D', $rawSqlState) === 1
                ? $rawSqlState
                : 'unknown';
            $driverCode = (is_int($rawDriverCode) || (is_string($rawDriverCode) && ctype_digit($rawDriverCode)))
                ? (string) $rawDriverCode
                : 'unknown';
            $pdoDiagnostics = '; sqlstate=' . $sqlState . '; driver_code=' . $driverCode;
        }

        error_log('[SprintLedger auth] request failed; exception=' . get_class($exception)
            . '; code=' . (string) $exception->getCode()
            . '; source=' . basename($exception->getFile())
            . '; line=' . $exception->getLine()
            . $pdoDiagnostics);
        Response::json(['error' => 'Authentication service temporarily unavailable.'], 503)->send();
    }

    exit;
}

$adminRoutes = [
    '/api/admin/users' => 'users',
    '/api/admin/audit-logs' => 'auditLogs',
];

if (array_key_exists($request->path(), $adminRoutes)) {
    if ($request->method() !== 'GET') {
        Response::json(['error' => 'Method not allowed.'], 405, ['Allow' => 'GET'])->send();
        exit;
    }

    try {
        $pdo = ConnectionFactory::fromEnvironment();
        $authService = AuthService::fromEnvironment($pdo);
        $middleware = new AuthMiddleware($authService);
        $controller = new AdminController(
            new AdminService(new AdminRepository($pdo)),
            $middleware
        );

        $response = match ($adminRoutes[$request->path()]) {
            'users' => $controller->users($request),
            'auditLogs' => $controller->auditLogs($request),
        };
        $response->send();
    } catch (HttpException $exception) {
        Response::json(['error' => $exception->getMessage()], $exception->statusCode)->send();
    } catch (Throwable $exception) {
        error_log('[SprintLedger admin] request failed; exception=' . get_class($exception)
            . '; code=' . (string) $exception->getCode());
        Response::json(['error' => 'Administrator service temporarily unavailable.'], 503)->send();
    }

    exit;
}

// Task routes are explicit and use the same PDO connection and authentication
// middleware as auth routes. The static /seed route is checked before IDs.
$taskId = null;
$taskRoute = null;
if ($request->path() === '/api/tasks') {
    $taskRoute = 'collection';
} elseif ($request->path() === '/api/tasks/seed') {
    $taskRoute = 'seed';
} elseif (preg_match('~^/api/tasks/([^/]+)$~', $request->path(), $taskMatch) === 1) {
    $taskRoute = 'item';
    $taskId = $taskMatch[1];
}

if ($taskRoute !== null) {
    $allowedMethods = match ($taskRoute) {
        'collection' => ['GET', 'POST'],
        'seed' => ['POST'],
        'item' => ['PATCH', 'DELETE'],
    };
    if (!in_array($request->method(), $allowedMethods, true)) {
        Response::json(
            ['error' => 'Method not allowed.'],
            405,
            ['Allow' => implode(', ', $allowedMethods)]
        )->send();
        exit;
    }

    try {
        $pdo = ConnectionFactory::fromEnvironment();
        $authService = AuthService::fromEnvironment($pdo);
        $middleware = new AuthMiddleware($authService);
        $controller = new TaskController(new TaskService($pdo), $middleware);

        $response = match ([$taskRoute, $request->method()]) {
            ['collection', 'GET'] => $controller->index($request),
            ['collection', 'POST'] => $controller->create($request),
            ['seed', 'POST'] => $controller->seed($request),
            ['item', 'PATCH'] => $controller->update($request, (string) $taskId),
            ['item', 'DELETE'] => $controller->delete($request, (string) $taskId),
        };
        $response->send();
    } catch (HttpException $exception) {
        Response::json(['error' => $exception->getMessage()], $exception->statusCode)->send();
    } catch (Throwable $exception) {
        // Keep internals out of both the API response and logs for this route.
        error_log('[SprintLedger tasks] request failed; exception=' . get_class($exception)
            . '; code=' . (string) $exception->getCode());
        Response::json(['error' => 'Task service temporarily unavailable.'], 503)->send();
    }

    exit;
}

Response::json(['error' => 'Not found.'], 404)->send();
