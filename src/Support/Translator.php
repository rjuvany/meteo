<?php

declare(strict_types=1);

namespace Meteo\Support;

/**
 * Catalan UI strings from resources/lang/ca.php (nested arrays, dot keys).
 */
final class Translator
{
    /** @param array<string, mixed> $messages */
    public function __construct(private readonly array $messages)
    {
    }

    public static function fromFile(string $path): self
    {
        $messages = is_file($path) ? require $path : [];

        return new self(is_array($messages) ? $messages : []);
    }

    /** @param array<string, string|int|float> $params */
    public function get(string $key, array $params = []): string
    {
        $value = $this->lookup($key);
        if (!is_string($value)) {
            return $key;
        }
        if ($params === []) {
            return $value;
        }

        // Whole placeholder names only, so ":page" never matches inside ":pages".
        return (string) preg_replace_callback(
            '/:([a-z_][a-z0-9_]*)/i',
            static fn (array $m): string => array_key_exists($m[1], $params) ? (string) $params[$m[1]] : $m[0],
            $value,
        );
    }

    public function has(string $key): bool
    {
        return is_string($this->lookup($key));
    }

    /** @return array<string, mixed> */
    public function group(string $key): array
    {
        $value = $this->lookup($key);

        return is_array($value) ? $value : [];
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->messages;
    }

    private function lookup(string $key): mixed
    {
        $node = $this->messages;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }
}
