<?php

declare(strict_types=1);

namespace Meteo\Http;

/**
 * Fixed-window rate limiter backed by small files with flock().
 * Client identifiers are hashed, so raw IP addresses are not stored.
 */
final class RateLimiter
{
    public function __construct(
        private readonly string $directory,
        private readonly string $salt,
    ) {
    }

    /**
     * Registers a hit.
     *
     * @return array{allowed: bool, limit: int, remaining: int, reset: int}
     */
    public function hit(string $bucket, string $client, int $limit, int $windowSeconds = 60): array
    {
        $now = time();
        $window = intdiv($now, $windowSeconds);
        $reset = ($window + 1) * $windowSeconds;

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            // Fail open: never block the site because of local storage problems.
            return ['allowed' => true, 'limit' => $limit, 'remaining' => $limit, 'reset' => $reset];
        }

        $file = $this->directory . '/' . hash('sha256', $this->salt . '|' . $bucket . '|' . $client) . '.rl';
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            return ['allowed' => true, 'limit' => $limit, 'remaining' => $limit, 'reset' => $reset];
        }

        try {
            flock($handle, LOCK_EX);
            $data = json_decode((string) stream_get_contents($handle), true);
            $count = (is_array($data) && ($data['w'] ?? null) === $window) ? (int) $data['c'] : 0;
            $count++;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode(['w' => $window, 'c' => $count]));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return [
            'allowed' => $count <= $limit,
            'limit' => $limit,
            'remaining' => max(0, $limit - $count),
            'reset' => $reset,
        ];
    }

    /** Deletes counters from past windows (housekeeping, call occasionally). */
    public function prune(int $olderThanSeconds = 3600): void
    {
        foreach (glob($this->directory . '/*.rl') ?: [] as $file) {
            if (@filemtime($file) < time() - $olderThanSeconds) {
                @unlink($file);
            }
        }
    }
}
