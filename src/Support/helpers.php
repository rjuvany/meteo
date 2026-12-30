<?php

declare(strict_types=1);

namespace Meteo\Support;

/** HTML-escape any scalar for safe output in templates. */
function e(mixed $value): string
{
    if ($value === null) {
        return '';
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }

    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/**
 * Formats a number with Catalan conventions (comma decimal separator,
 * dot thousands separator) or returns the placeholder for missing values.
 */
function num(float|int|string|null $value, int $decimals = 1, string $missing = '—'): string
{
    if ($value === null || $value === '' || !is_numeric($value)) {
        return $missing;
    }
    $rounded = round((float) $value, $decimals);
    if ($rounded == 0.0) {
        $rounded = 0.0; // avoid "-0,0"
    }

    return number_format($rounded, $decimals, ',', '.');
}
