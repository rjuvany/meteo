<?php

declare(strict_types=1);

namespace Meteo\Commands;

use Meteo\Support\Container;

abstract class Command
{
    public const int SUCCESS = 0;
    public const int FAILURE = 1;
    /** Another process holds the lock; not an error for schedulers. */
    public const int LOCKED = 75;

    /** @var array<string, string|true> */
    protected array $options = [];

    public function __construct(protected readonly Container $app)
    {
    }

    abstract public static function name(): string;

    abstract public static function description(): string;

    /** @return array<string, string> option => help */
    public static function options(): array
    {
        return [];
    }

    /** @param array<string, string|true> $options */
    public function run(array $options): int
    {
        $this->options = $options;

        return $this->handle();
    }

    abstract protected function handle(): int;

    protected function option(string $name, ?string $default = null): ?string
    {
        $value = $this->options[$name] ?? null;
        if ($value === null) {
            return $default;
        }

        return $value === true ? '1' : $value;
    }

    protected function flag(string $name): bool
    {
        return isset($this->options[$name]);
    }

    protected function intOption(string $name, int $default, int $min, int $max): int
    {
        $raw = $this->option($name);
        if ($raw === null) {
            return $default;
        }
        if (!preg_match('/^\d+$/', $raw) || (int) $raw < $min || (int) $raw > $max) {
            throw new \InvalidArgumentException(sprintf('--%s must be an integer between %d and %d.', $name, $min, $max));
        }

        return (int) $raw;
    }

    protected function dateOption(string $name): ?\DateTimeImmutable
    {
        $raw = $this->option($name);
        if ($raw === null) {
            return null;
        }
        $tz = $this->app->config()->timezone();
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz)
            ?: \DateTimeImmutable::createFromFormat('Y-m-d H:i', $raw, $tz)
            ?: \DateTimeImmutable::createFromFormat(DATE_ATOM, $raw);
        if ($date === false) {
            throw new \InvalidArgumentException(sprintf('--%s must be YYYY-MM-DD, "YYYY-MM-DD HH:MM" or ISO 8601.', $name));
        }

        return $date;
    }

    protected function line(string $text = ''): void
    {
        fwrite(STDOUT, $text . PHP_EOL);
    }

    protected function info(string $text): void
    {
        $this->line($this->color("\033[32m", $text));
    }

    protected function warn(string $text): void
    {
        fwrite(STDERR, $this->color("\033[33m", $text) . PHP_EOL);
    }

    protected function error(string $text): void
    {
        fwrite(STDERR, $this->color("\033[31m", $text) . PHP_EOL);
    }

    /** @param list<array<int|string, scalar|null>> $rows */
    protected function table(array $headers, array $rows): void
    {
        $widths = array_map('mb_strlen', $headers);
        foreach ($rows as $row) {
            foreach (array_values($row) as $i => $cell) {
                $widths[$i] = max($widths[$i] ?? 0, mb_strlen((string) $cell));
            }
        }
        $format = static function (array $cells) use ($widths): string {
            $out = [];
            foreach (array_values($cells) as $i => $cell) {
                $cell = (string) $cell;
                $out[] = $cell . str_repeat(' ', max(0, $widths[$i] - mb_strlen($cell)));
            }

            return '  ' . implode('  ', $out);
        };
        $this->line($format($headers));
        $this->line('  ' . implode('  ', array_map(static fn (int $w): string => str_repeat('─', $w), $widths)));
        foreach ($rows as $row) {
            $this->line($format($row));
        }
    }

    protected function localTime(?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return (new \DateTimeImmutable($value))->setTimezone($this->app->config()->timezone())->format('Y-m-d H:i:s');
    }

    private function color(string $code, string $text): string
    {
        return (function_exists('posix_isatty') && @posix_isatty(STDOUT)) ? $code . $text . "\033[0m" : $text;
    }
}
