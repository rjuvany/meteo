<?php

declare(strict_types=1);

namespace Meteo\Http;

/** Client-facing API error with an HTTP status and a stable error code. */
final class ApiException extends \RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    /** @param array<string, mixed> $details */
    public static function validation(string $message, array $details = []): self
    {
        return new self(422, 'validation_error', $message, $details);
    }
}
