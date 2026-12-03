<?php

declare(strict_types=1);

namespace SprintLedger\Http;

use JsonException;

/** A small value object containing the HTTP details needed by the router. */
final class Request
{
    private ?array $parsedJsonBody = null;
    private bool $hasParsedJsonBody = false;

    public function __construct(
        private readonly string $method,
        private readonly string $path,
        private readonly array $queryParameters = []
    ) {
    }

    /** Build a request from PHP's server variables populated by the web server. */
    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $requestUri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($requestUri, PHP_URL_PATH);

        return new self($method, is_string($path) ? $path : '/', $_GET);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    /** Read a scalar query parameter. Array-shaped values are invalid input. */
    public function query(string $name, string $default = ''): string
    {
        if (!array_key_exists($name, $this->queryParameters)) {
            return $default;
        }

        $value = $this->queryParameters[$name];
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new HttpException(400, 'Query parameters must have a single value.');
        }

        return (string) $value;
    }

    public function header(string $name): ?string
    {
        $serverName = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $_SERVER[$serverName] ?? null;
        if ($name === 'Content-Type') {
            $value = $_SERVER['CONTENT_TYPE'] ?? $value;
        }

        return is_string($value) ? $value : null;
    }

    /** Read one cookie value without accepting array-shaped cookie input. */
    public function cookie(string $name): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $name)) {
            return null;
        }

        $value = $_COOKIE[$name] ?? null;
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Parse a JSON object once and reject malformed or non-object request bodies. */
    public function json(): array
    {
        if ($this->hasParsedJsonBody) {
            return $this->parsedJsonBody ?? [];
        }

        $this->hasParsedJsonBody = true;
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || trim($rawBody) === '') {
            $this->parsedJsonBody = [];
            return [];
        }

        try {
            $decoded = json_decode($rawBody, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpException(400, 'Request body must contain valid JSON.');
        }

        if (!$decoded instanceof \stdClass) {
            throw new HttpException(400, 'Request body must be a JSON object.');
        }

        $this->parsedJsonBody = get_object_vars($decoded);
        return $this->parsedJsonBody;
    }
}
