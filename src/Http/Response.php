<?php

declare(strict_types=1);

namespace Meteo\Http;

final class Response
{
    /** @var null|\Closure(callable(string): void): void */
    private ?\Closure $stream = null;

    /** @param array<string, string> $headers */
    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = [],
    ) {
    }

    /**
     * Consistent success envelope: {"data": ..., "meta": {...}}.
     *
     * @param array<string, mixed> $meta
     */
    public static function json(mixed $data, int $status = 200, array $meta = [], string $cacheControl = 'no-store'): self
    {
        $payload = ['data' => $data];
        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        return new self(
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => $cacheControl],
        );
    }

    /** @param array<string, mixed> $details */
    public static function error(int $status, string $code, string $message, array $details = []): self
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }

        return new self(
            (string) json_encode(['error' => $error], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
        );
    }

    public static function html(string $html, int $status = 200, string $cacheControl = 'no-cache'): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => $cacheControl]);
    }

    /**
     * @param \Closure(callable(string): void): void $producer
     * @param array<string, string> $headers
     */
    public static function stream(\Closure $producer, array $headers): self
    {
        $response = new self('', 200, $headers);
        $response->stream = $producer;

        return $response;
    }

    public function isStream(): bool
    {
        return $this->stream !== null;
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    public function send(bool $headOnly = false): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value, true);
            }
        }
        if ($headOnly) {
            return;
        }

        if ($this->stream !== null) {
            // Unbuffered streaming for large exports.
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            ($this->stream)(static function (string $chunk): void {
                if ($chunk === '') {
                    return;
                }
                echo $chunk;
                flush();
            });

            return;
        }

        echo $this->body;
    }
}
