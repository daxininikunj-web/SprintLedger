<?php

declare(strict_types=1);

namespace SprintLedger\Http;

/** Holds a JSON response until the front controller sends it to the client. */
final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        private readonly int $statusCode,
        private readonly array $body,
        private readonly array $headers = []
    ) {
    }

    /** Create a JSON response without writing output yet. */
    public static function json(array $body, int $statusCode = 200, array $headers = []): self
    {
        return new self($statusCode, $body, $headers);
    }

    /** Set the status and headers before emitting the JSON body. */
    public function send(): void
    {
        http_response_code($this->statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        echo json_encode($this->body, JSON_THROW_ON_ERROR);
    }
}
