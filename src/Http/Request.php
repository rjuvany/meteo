<?php

declare(strict_types=1);

namespace Meteo\Http;

final readonly class Request
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers lower-case names
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query,
        public array $headers,
        public string $remoteAddr,
        public bool $secure,
    ) {
    }

    /** @param list<string> $trustedProxies */
    public static function fromGlobals(array $trustedProxies = []): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'HTTP_') && is_string($value)) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            }
        }

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
        $path = '/' . trim(rawurldecode($path), '/');

        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;

        // Honour X-Forwarded-* only from explicitly trusted proxies.
        if ($trustedProxies !== [] && self::ipInList($remote, $trustedProxies)) {
            $forwarded = array_map('trim', explode(',', $headers['x-forwarded-for'] ?? ''));
            $client = end($forwarded);
            if (is_string($client) && filter_var($client, FILTER_VALIDATE_IP)) {
                $remote = $client;
            }
            $secure = $secure || strtolower($headers['x-forwarded-proto'] ?? '') === 'https';
        }

        $query = [];
        foreach ($_GET as $key => $value) {
            // Only scalar query parameters are accepted.
            if (is_string($key) && is_string($value)) {
                $query[$key] = $value;
            }
        }

        return new self(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), $path, $query, $headers, $remote, $secure);
    }

    public function query(string $name, ?string $default = null): ?string
    {
        $value = $this->query[$name] ?? null;

        return is_string($value) ? trim($value) : $default;
    }

    public function queryInt(string $name, int $default, int $min, int $max): int
    {
        $value = $this->query($name);
        if ($value === null || $value === '') {
            return $default;
        }
        if (!preg_match('/^\d{1,9}$/', $value) || (int) $value < $min || (int) $value > $max) {
            throw ApiException::validation(sprintf('"%s" must be an integer between %d and %d.', $name, $min, $max));
        }

        return (int) $value;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function isApi(): bool
    {
        return str_starts_with($this->path, '/api/');
    }

    /** @param list<string> $list IPs or CIDR ranges */
    public static function ipInList(string $ip, array $list): bool
    {
        foreach ($list as $entry) {
            if (str_contains($entry, '/')) {
                [$subnet, $bits] = explode('/', $entry, 2);
                $ipBin = @inet_pton($ip);
                $subnetBin = @inet_pton($subnet);
                if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
                    continue;
                }
                $bits = (int) $bits;
                $bytes = intdiv($bits, 8);
                $remainder = $bits % 8;
                if (substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
                    continue;
                }
                if ($remainder === 0) {
                    return true;
                }
                $mask = (0xFF << (8 - $remainder)) & 0xFF;
                if ((ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask)) {
                    return true;
                }
            } elseif ($ip === $entry) {
                return true;
            }
        }

        return false;
    }
}
