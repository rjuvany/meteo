<?php

declare(strict_types=1);

namespace Meteo\Http;

use Meteo\Support\Translator;

/**
 * Plain PHP templates. Templates receive escaped-by-default helpers;
 * raw output must be explicit.
 */
final class View
{
    /** @param array<string, mixed> $shared */
    public function __construct(
        private readonly string $directory,
        private readonly Translator $translator,
        private array $shared = [],
    ) {
    }

    public function share(string $key, mixed $value): void
    {
        $this->shared[$key] = $value;
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = []): string
    {
        $path = $this->directory . '/' . $template . '.php';
        if (!is_file($path) || str_contains($template, '..')) {
            throw new \RuntimeException('Template not found: ' . $template);
        }

        $vars = array_merge($this->shared, $data);
        $t = fn (string $key, array $params = []): string => $this->translator->get($key, $params);
        $view = $this;

        $render = static function (string $__path, array $__vars) use ($t, $view): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            try {
                require $__path;

                return (string) ob_get_clean();
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }
        };

        return $render($path, $vars);
    }

    /** @param array<string, mixed> $data */
    public function partial(string $template, array $data = []): string
    {
        return $this->render($template, $data);
    }
}
