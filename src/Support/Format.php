<?php

declare(strict_types=1);

namespace Meteo\Support;

/**
 * Catalan date/number formatting for server-rendered templates.
 * Implemented without ext-intl so it behaves identically everywhere.
 */
final class Format
{
    public function __construct(
        private readonly Translator $t,
        private readonly \DateTimeZone $timezone,
    ) {
    }

    public function time(?string $iso): string
    {
        $date = $this->parse($iso);

        return $date ? $date->format('H:i') : '—';
    }

    /** "dimarts, 30 de desembre de 2026" */
    public function longDate(\DateTimeImmutable|string|null $value): string
    {
        $date = $value instanceof \DateTimeImmutable ? $value->setTimezone($this->timezone) : $this->parse($value);
        if ($date === null) {
            return '—';
        }
        $weekday = $this->t->group('weekdays')[(int) $date->format('w')] ?? '';
        $month = $this->t->group('months')[(int) $date->format('n') - 1] ?? '';

        return sprintf('%s, %d %s%s de %s', $weekday, (int) $date->format('j'), self::de($month), $month, $date->format('Y'));
    }

    /** "30 des. 2026, 14:05" */
    public function dateTime(?string $iso): string
    {
        $date = $this->parse($iso);
        if ($date === null) {
            return '—';
        }
        $month = $this->t->group('months_short')[(int) $date->format('n') - 1] ?? '';

        return sprintf('%d %s %s, %s', (int) $date->format('j'), $month, $date->format('Y'), $date->format('H:i'));
    }

    /** "Avui", "Demà", "Demà passat" (otherwise empty) for a local YYYY-MM-DD date. */
    public function relativeDay(string $date, ?\DateTimeImmutable $now = null): string
    {
        $today = ($now ?? new \DateTimeImmutable('now'))->setTimezone($this->timezone)->format('Y-m-d');
        $offset = (int) (new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($date))->format('%r%a');

        return match ($offset) {
            0 => $this->t->get('forecast.today'),
            1 => $this->t->get('forecast.tomorrow'),
            2 => $this->t->get('forecast.day_after'),
            default => '',
        };
    }

    /** "dj. 31 des." for a local YYYY-MM-DD date. */
    public function shortDay(string $date): string
    {
        $day = new \DateTimeImmutable($date);
        $weekday = $this->t->group('weekdays_short')[(int) $day->format('w')] ?? '';
        $month = $this->t->group('months_short')[(int) $day->format('n') - 1] ?? '';

        return sprintf('%s %d %s', $weekday, (int) $day->format('j'), $month);
    }

    /** Relative age: "fa 3 min". */
    public function age(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }
        $seconds = max(0, $seconds);
        $value = match (true) {
            $seconds < 90 => $this->t->get('status.seconds', ['n' => $seconds]),
            $seconds < 5400 => $this->t->get('status.minutes', ['n' => (int) round($seconds / 60)]),
            $seconds < 172800 => $this->t->get('status.hours', ['n' => (int) round($seconds / 3600)]),
            default => $this->t->get('status.days', ['n' => (int) round($seconds / 86400)]),
        };

        return $this->t->get('status.ago', ['value' => $value]);
    }

    public function duration(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }

        return sprintf('%d h %02d min', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }

    public function signed(?float $value, int $decimals = 1): string
    {
        if ($value === null) {
            return '—';
        }
        $formatted = num(abs($value), $decimals);

        return ($value > 0 ? '+' : ($value < 0 ? '−' : '±')) . $formatted;
    }

    private function parse(?string $iso): ?\DateTimeImmutable
    {
        if ($iso === null || $iso === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($iso))->setTimezone($this->timezone);
        } catch (\Exception) {
            return null;
        }
    }

    /** Catalan elision: "d'abril", "de maig". */
    private static function de(string $word): string
    {
        return preg_match('/^[aeiouàèéíòóú]/iu', $word) ? "d'" : 'de ';
    }
}
