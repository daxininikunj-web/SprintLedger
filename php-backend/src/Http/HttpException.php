<?php

declare(strict_types=1);

namespace SprintLedger\Http;

use RuntimeException;

/** An expected request error that can safely be returned to the API client. */
final class HttpException extends RuntimeException
{
    public function __construct(
        public readonly int $statusCode,
        string $message
    ) {
        parent::__construct($message);
    }
}
