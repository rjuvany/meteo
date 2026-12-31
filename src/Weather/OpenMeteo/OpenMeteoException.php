<?php

declare(strict_types=1);

namespace Meteo\Weather\OpenMeteo;

/** Open-Meteo request or response failure. */
final class OpenMeteoException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly bool $retryable = false,
        public readonly float $retryAfter = 0.0,
    ) {
        parent::__construct($message);
    }
}
