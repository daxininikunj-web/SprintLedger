<?php

declare(strict_types=1);

namespace SprintLedger\Controllers;

use SprintLedger\Http\HttpException;
use SprintLedger\Http\AuthCookie;
use SprintLedger\Http\Request;
use SprintLedger\Http\Response;
use SprintLedger\Middleware\AuthMiddleware;
use SprintLedger\Middleware\AuthRequestGuard;
use SprintLedger\Services\AuthService;

/** Maps the existing React authentication routes onto AuthService methods. */
final class AuthController
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly AuthRequestGuard $requestGuard
    )
    {
    }

    public function register(Request $request): Response
    {
        $this->requestGuard->requireSameOriginAndCsrfHeader($request);
        $body = $request->json();
        $session = $this->authService->register(
            $this->stringField($body, 'name'),
            $this->stringField($body, 'email'),
            $this->stringField($body, 'password', false)
        );

        return $this->sessionResponse($session, 201);
    }

    public function login(Request $request): Response
    {
        $this->requestGuard->requireSameOriginAndCsrfHeader($request);
        $body = $request->json();
        $email = $this->stringField($body, 'email');
        $password = $this->stringField($body, 'password', false);
        if ($email === '' || $password === '') {
            throw new HttpException(400, 'Email and password are required.');
        }

        return $this->sessionResponse($this->authService->login($email, $password));
    }

    public function refresh(Request $request): Response
    {
        $this->requestGuard->requireSameOriginAndCsrfHeader($request);
        $token = $request->cookie(AuthCookie::NAME);
        if ($token === null) {
            return Response::json(
                ['error' => 'Refresh token is invalid or expired. Please sign in again.'],
                401,
                ['Set-Cookie' => AuthCookie::clear()]
            );
        }

        try {
            return $this->sessionResponse($this->authService->refresh($token));
        } catch (HttpException $exception) {
            if ($exception->statusCode === 401) {
                return Response::json(
                    ['error' => $exception->getMessage()],
                    401,
                    ['Set-Cookie' => AuthCookie::clear()]
                );
            }
            throw $exception;
        }
    }

    public function logout(Request $request): Response
    {
        $this->requestGuard->requireSameOriginAndCsrfHeader($request);
        $revoked = $this->authService->logout($request->cookie(AuthCookie::NAME));

        return Response::json(
            ['ok' => true, 'revoked' => $revoked],
            200,
            ['Set-Cookie' => AuthCookie::clear()]
        );
    }

    public function me(Request $request, AuthMiddleware $middleware): Response
    {
        return Response::json(['user' => $middleware->requireAuthenticatedUser($request)]);
    }

    /** Remove the one-time credential from JSON and send it only as an HttpOnly cookie. */
    private function sessionResponse(array $session, int $statusCode = 200): Response
    {
        $refreshToken = $session['refreshToken'] ?? null;
        $refreshExpiresAt = $session['refreshTokenExpiresAt'] ?? null;
        if (!is_string($refreshToken) || !is_string($refreshExpiresAt)) {
            throw new \RuntimeException('Authentication session could not be completed.');
        }

        unset($session['refreshToken'], $session['refreshTokenExpiresAt']);
        return Response::json($session, $statusCode, [
            'Set-Cookie' => AuthCookie::issue($refreshToken, $refreshExpiresAt),
        ]);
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
