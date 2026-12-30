<?php

declare(strict_types=1);

namespace Meteo\Services;

use Meteo\Http\ApiException;

/**
 * Resolves named ranges and custom periods in the station's local time.
 * The resolved range is half-open: [from, to).
 */
final readonly class DateRange
{
    public const array PRESETS = [
        '1h', '6h', '12h', '24h', '48h', '7d', '30d',
        'today', 'yesterday', 'this_week', 'last_week', 'this_month', 'last_month',
        'this_year', 'last_year', 'all', 'custom',
    ];

    /** Longest custom range accepted (seconds): 25 years. */
    public const int MAX_SPAN = 25 * 366 * 86400;

    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public string $preset,
    ) {
    }

    public function seconds(): int
    {
        return $this->to->getTimestamp() - $this->from->getTimestamp();
    }

    public static function resolve(
        string $preset,
        ?string $from,
        ?string $to,
        \DateTimeZone $tz,
        \DateTimeImmutable $now,
        ?\DateTimeImmutable $earliest = null,
    ): self {
        if (!in_array($preset, self::PRESETS, true)) {
            throw ApiException::validation('Invalid range.', ['range' => $preset, 'allowed' => self::PRESETS]);
        }

        $local = $now->setTimezone($tz);
        $today = $local->setTime(0, 0);

        [$start, $end] = match ($preset) {
            '1h' => [$now->modify('-1 hour'), $now],
            '6h' => [$now->modify('-6 hours'), $now],
            '12h' => [$now->modify('-12 hours'), $now],
            '24h' => [$now->modify('-24 hours'), $now],
            '48h' => [$now->modify('-48 hours'), $now],
            '7d' => [$now->modify('-7 days'), $now],
            '30d' => [$now->modify('-30 days'), $now],
            'today' => [$today, $today->modify('+1 day')],
            'yesterday' => [$today->modify('-1 day'), $today],
            'this_week' => [$today->modify('monday this week'), $today->modify('monday this week')->modify('+1 week')],
            'last_week' => [$today->modify('monday this week')->modify('-1 week'), $today->modify('monday this week')],
            'this_month' => [$today->modify('first day of this month'), $today->modify('first day of next month')],
            'last_month' => [$today->modify('first day of last month'), $today->modify('first day of this month')],
            'this_year' => [$today->setDate((int) $local->format('Y'), 1, 1), $today->setDate((int) $local->format('Y') + 1, 1, 1)],
            'last_year' => [$today->setDate((int) $local->format('Y') - 1, 1, 1), $today->setDate((int) $local->format('Y'), 1, 1)],
            'all' => [$earliest ?? $now->modify('-1 year'), $now->modify('+1 second')],
            'custom' => [self::parse($from, $tz, 'from'), self::parse($to, $tz, 'to', true)],
        };

        if ($end <= $start) {
            throw ApiException::validation('"from" must be earlier than "to".');
        }
        if ($end->getTimestamp() - $start->getTimestamp() > self::MAX_SPAN) {
            throw ApiException::validation('The requested range is too long.');
        }

        return new self($start, $end, $preset);
    }

    /**
     * Accepts YYYY-MM-DD, YYYY-MM-DDTHH:MM (local time) or ISO 8601 with offset.
     * A date-only "to" is inclusive (end of that local day).
     */
    public static function parse(?string $value, \DateTimeZone $tz, string $field, bool $endOfDay = false): \DateTimeImmutable
    {
        if ($value === null || $value === '') {
            throw ApiException::validation(sprintf('"%s" is required for a custom range.', $field));
        }
        if (strlen($value) > 40) {
            throw ApiException::validation(sprintf('Invalid "%s".', $field));
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);
            if ($date !== false && $date->format('Y-m-d') === $value) {
                return $endOfDay ? $date->modify('+1 day') : $date;
            }
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $value)) {
            $date = \DateTimeImmutable::createFromFormat(strlen($value) === 16 ? '!Y-m-d\TH:i' : '!Y-m-d\TH:i:s', $value, $tz);
            if ($date !== false) {
                return $date;
            }
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value)) {
            try {
                return new \DateTimeImmutable($value);
            } catch (\Exception) {
                // fall through
            }
        }

        throw ApiException::validation(sprintf('Invalid "%s": use YYYY-MM-DD, YYYY-MM-DDTHH:MM or ISO 8601.', $field));
    }
}
