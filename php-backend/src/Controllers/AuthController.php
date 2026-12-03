<?php

declare(strict_types=1);

namespace SprintLedger\Controllers;

use SprintLedger\Http\HttpException;
use SprintLedger\Http\Request;
use SprintLedger\Http\Response;
use SprintLedger\Middleware\AuthMiddleware;
use SprintLedger\Services\AuthService;

/** Maps the existing React authentication routes onto AuthService methods. */
final class AuthController
{
    public function __construct(private readonly AuthService $authService)
    {
    }

    public function register(Request $request): Response
    {
        $body = $request->json();
        $session = $this->authService->register(
            $this->stringField($body, 'name'),
            $this->stringField($body, 'email'),
            $this->stringField($body, 'password', false)
        );

        return Response::json($session, 201);
    }

    public function login(Request $request): Response
    {
        $body = $request->json();
        $email = $this->stringField($body, 'email');
        $password = $this->stringField($body, 'password', false);
        if ($email === '' || $password === '') {
            throw new HttpException(400, 'Email and password are required.');
        }

        return Response::json($this->authService->login($email, $password));
    }

    public function refresh(Request $request): Response
    {
        $token = $this->stringField($request->json(), 'refreshToken');
        if ($token === '') {
            throw new HttpException(400, 'Refresh token is required.');
        }

        return Response::json($this->authService->refresh($token));
    }

    public function logout(Request $request): Response
    {
        $body = $request->json();
        $token = is_string($body['refreshToken'] ?? null) ? $body['refreshToken'] : null;
        $this->authService->logout($token);

        return Response::json(['ok' => true]);
    }

    public function me(Request $request, AuthMiddleware $middleware): Response
    {
        return Response::json(['user' => $middleware->requireAuthenticatedUser($request)]);
    }

    private function stringField(array $body, string $name, bool $trim = true): string
    {
        $value = $body[$name] ?? '';
        if (!is_string($value)) {
            throw new HttpException(400, 'Invalid ' . $name . ' value.');
        }

        return $trim ? trim($value) : $value;
    }
}
