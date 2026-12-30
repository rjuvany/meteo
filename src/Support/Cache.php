<?php

declare(strict_types=1);

namespace Meteo\Support;

/**
 * Short-lived file cache with atomic writes. Values are JSON-serialisable
 * arrays/scalars only (no unserialize() of untrusted data).
 */
final class Cache
{
    public function __construct(
        private readonly string $directory,
        private readonly bool $enabled = true,
    ) {
    }

    public function get(string $key): mixed
    {
        if (!$this->enabled) {
            return null;
        }
        $path = $this->path($key);
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        $entry = json_decode($raw, true);
        if (!is_array($entry) || !isset($entry['expires']) || $entry['expires'] < time()) {
            @unlink($path);

            return null;
        }

        return $entry['value'] ?? null;
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        if (!$this->enabled || $ttl <= 0) {
            return;
        }
        $dir = $this->directory . '/data';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $path = $this->path($key);
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode(['expires' => time() + $ttl, 'value' => $value], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if ($json !== false && @file_put_contents($tmp, $json) !== false) {
            @rename($tmp, $path);
        } else {
            @unlink($tmp);
        }
    }

    /**
     * @template T
     * @param callable(): T $producer
     * @return T
     */
    public function remember(string $key, int $ttl, callable $producer): mixed
    {
        $cached = $this->get($key);
        if ($cached !== null) {
            return $cached;
        }
        $value = $producer();
        if ($value !== null) {
            $this->set($key, $value, $ttl);
        }

        return $value;
    }

    public function delete(string $key): void
    {
        @unlink($this->path($key));
    }

    /** Removes all cached entries. */
    public function clear(): int
    {
        $count = 0;
        foreach (glob($this->directory . '/data/*.json') ?: [] as $file) {
            if (@unlink($file)) {
                $count++;
            }
        }

        return $count;
    }

    /** Removes expired entries (housekeeping). */
    public function prune(): int
    {
        $count = 0;
        foreach (glob($this->directory . '/data/*.json') ?: [] as $file) {
            $entry = json_decode((string) @file_get_contents($file), true);
            if (!is_array($entry) || ($entry['expires'] ?? 0) < time()) {
                @unlink($file) && $count++;
            }
        }

        return $count;
    }

    private function path(string $key): string
    {
        return $this->directory . '/data/' . hash('sha256', $key) . '.json';
    }
}
