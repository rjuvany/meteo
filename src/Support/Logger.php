<?php

declare(strict_types=1);

namespace Meteo\Support;

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * Structured JSON-lines logger with secret redaction.
 *
 * One JSON object per line in storage/logs/app-YYYY-MM-DD.log (UTC dates)
 * so logs can be rotated by date and parsed by standard tools.
 */
final class Logger extends AbstractLogger
{
    private const array LEVELS = [
        LogLevel::DEBUG => 100,
        LogLevel::INFO => 200,
        LogLevel::NOTICE => 250,
        LogLevel::WARNING => 300,
        LogLevel::ERROR => 400,
        LogLevel::CRITICAL => 500,
        LogLevel::ALERT => 550,
        LogLevel::EMERGENCY => 600,
    ];

    /** Query-string and JSON keys whose values are always redacted. */
    private const string SENSITIVE_KEYS = '(?:api_key|application_key|password|passwd|secret|token|authorization)';

    /** @var list<string> */
    private array $secrets;

    /**
     * @param list<string> $secrets Literal values to redact wherever they appear.
     * @param null|resource $stream Optional extra stream (e.g. STDERR in containers).
     */
    public function __construct(
        private readonly string $directory,
        private readonly string $minLevel = LogLevel::WARNING,
        array $secrets = [],
        private readonly mixed $stream = null,
    ) {
        $this->secrets = $secrets;
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $level = (string) $level;
        if ((self::LEVELS[$level] ?? 0) < (self::LEVELS[$this->minLevel] ?? 300)) {
            return;
        }

        $record = [
            'ts' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => $level,
            'message' => $this->redact($this->interpolate((string) $message, $context)),
        ];
        if ($context !== []) {
            $record['context'] = $this->sanitizeContext($context);
        }

        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";

        if (is_dir($this->directory) || @mkdir($this->directory, 0775, true)) {
            @file_put_contents(
                $this->directory . '/app-' . gmdate('Y-m-d') . '.log',
                $line,
                FILE_APPEND | LOCK_EX,
            );
        }
        if (is_resource($this->stream)) {
            @fwrite($this->stream, $line);
        }
    }

    public function redact(string $text): string
    {
        foreach ($this->secrets as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '[REDACTED]', $text);
            }
        }

        // key=value pairs in URLs and query strings
        $text = (string) preg_replace('/(' . self::SENSITIVE_KEYS . ')=([^&\s"\']+)/i', '$1=[REDACTED]', $text);

        // "key":"value" pairs in JSON
        return (string) preg_replace('/("' . self::SENSITIVE_KEYS . '"\s*:\s*)"[^"]*"/i', '$1"[REDACTED]"', $text);
    }

    /** @param array<string, mixed> $context */
    private function interpolate(string $message, array $context): string
    {
        $replace = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value instanceof \Stringable) {
                $replace['{' . $key . '}'] = (string) $value;
            }
        }

        return strtr($message, $replace);
    }

    /**
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    private function sanitizeContext(array $context, int $depth = 0): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match('/^' . self::SENSITIVE_KEYS . '$/i', $key)) {
                $out[$key] = '[REDACTED]';
                continue;
            }
            if ($value instanceof \Throwable) {
                $out[$key] = [
                    'class' => $value::class,
                    'message' => $this->redact($value->getMessage()),
                    'file' => basename($value->getFile()) . ':' . $value->getLine(),
                ];
            } elseif (is_array($value)) {
                $out[$key] = $depth < 4 ? $this->sanitizeContext($value, $depth + 1) : '[…]';
            } elseif (is_string($value)) {
                $out[$key] = $this->redact($value);
            } elseif (is_scalar($value) || $value === null) {
                $out[$key] = $value;
            } else {
                $out[$key] = get_debug_type($value);
            }
        }

        return $out;
    }
}
