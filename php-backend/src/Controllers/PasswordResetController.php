<?php

declare(strict_types=1);

namespace SprintLedger\Controllers;

use SprintLedger\Http\HttpException;
use SprintLedger\Http\AuthCookie;
use SprintLedger\Http\Request;
use SprintLedger\Http\Response;
use SprintLedger\Services\PasswordResetService;

/** Handles the public password recovery API without exposing account details. */
final class PasswordResetController
{
    public function __construct(private readonly PasswordResetService $service)
    {
    }

    public function request(Request $request): Response
    {
        $body = $request->json();
        $email = $this->stringField($body, 'email');
        return Response::json($this->service->request($email, $this->clientIp()), 202);
    }

    public function validate(Request $request): Response
    {
        $token = $this->stringField($request->json(), 'token', false);
        if ($token === '') {
            throw new HttpException(410, 'Reset link is invalid or expired.');
        }
        return Response::json($this->service->validate($token, $this->clientIp()));
    }

    public function confirm(Request $request): Response
    {
        $body = $request->json();
        $token = $this->stringField($body, 'token', false);
        $password = $this->stringField($body, 'password', false);
        if ($token === '') {
            throw new HttpException(410, 'Reset link is invalid or expired.');
        }
        return Response::json(
            $this->service->confirm($token, $password, $this->clientIp()),
            200,
            ['Set-Cookie' => AuthCookie::clear()]
        );
    }

    private function clientIp(): string
    {
        // Do not trust X-Forwarded-For unless a trusted proxy is configured.
        $address = $_SERVER['REMOTE_ADDR'] ?? '';
        return is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false
            ? $address
            : 'unknown';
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
