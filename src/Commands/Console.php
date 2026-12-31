<?php

declare(strict_types=1);

namespace Meteo\Commands;

use Meteo\Support\ConfigException;
use Meteo\Support\Container;

/**
 * Minimal console dispatcher: bin/console <command> [--option[=value]]...
 */
final class Console
{
    /** @var list<class-string<Command>> */
    private const array COMMANDS = [
        MigrateCommand::class,
        SyncCommand::class,
        ImportCommand::class,
        BackfillCommand::class,
        StatusCommand::class,
        TestApiCommand::class,
        AggregateCommand::class,
        ForecastCommand::class,
        DemoSeedCommand::class,
    ];

    public function __construct(private readonly string $basePath)
    {
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        $name = $argv[1] ?? 'list';
        if (in_array($name, ['list', 'help', '--help', '-h'], true)) {
            $this->usage();

            return Command::SUCCESS;
        }

        $class = null;
        foreach (self::COMMANDS as $candidate) {
            if ($candidate::name() === $name) {
                $class = $candidate;
                break;
            }
        }
        if ($class === null) {
            fwrite(STDERR, "Unknown command \"{$name}\".\n\n");
            $this->usage();

            return Command::FAILURE;
        }

        try {
            $options = self::parseOptions(array_slice($argv, 2));
        } catch (\InvalidArgumentException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");

            return Command::FAILURE;
        }

        if (isset($options['help'])) {
            $this->commandHelp($class);

            return Command::SUCCESS;
        }

        try {
            $app = Container::boot($this->basePath);
        } catch (ConfigException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");

            return Command::FAILURE;
        }

        try {
            return (new $class($app))->run($options);
        } catch (\InvalidArgumentException $e) {
            fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");

            return Command::FAILURE;
        } catch (\Throwable $e) {
            $app->logger()->error('Command failed', ['command' => $name, 'exception' => $e]);
            $message = $app->config()->isDebug()
                ? $e::class . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString()
                : $e->getMessage();
            fwrite(STDERR, 'Error: ' . self::redact($message, $app->config()->secrets()) . "\n");

            return Command::FAILURE;
        }
    }

    /**
     * @param list<string> $args
     * @return array<string, string|true>
     */
    public static function parseOptions(array $args): array
    {
        $options = [];
        foreach ($args as $arg) {
            if (!str_starts_with($arg, '--') || strlen($arg) < 3) {
                throw new \InvalidArgumentException("Unexpected argument \"{$arg}\". Options use --name or --name=value.");
            }
            $parts = explode('=', substr($arg, 2), 2);
            if (!preg_match('/^[a-z][a-z0-9-]*$/', $parts[0])) {
                throw new \InvalidArgumentException("Invalid option \"{$arg}\".");
            }
            $options[$parts[0]] = $parts[1] ?? true;
        }

        return $options;
    }

    private function usage(): void
    {
        $lines = ["Estació Meteo console\n", "Usage: php bin/console <command> [options]\n", 'Commands:'];
        foreach (self::COMMANDS as $class) {
            $lines[] = sprintf('  %-20s %s', $class::name(), $class::description());
        }
        $lines[] = "\nRun \"php bin/console <command> --help\" for command options.";
        fwrite(STDOUT, implode("\n", $lines) . "\n");
    }

    /** @param class-string<Command> $class */
    private function commandHelp(string $class): void
    {
        fwrite(STDOUT, $class::name() . ' — ' . $class::description() . "\n");
        foreach ($class::options() as $option => $help) {
            fwrite(STDOUT, sprintf("  --%-18s %s\n", $option, $help));
        }
    }

    /** @param list<string> $secrets */
    private static function redact(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            $text = str_replace($secret, '[REDACTED]', $text);
        }

        return $text;
    }
}
