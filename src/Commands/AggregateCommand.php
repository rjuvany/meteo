<?php

declare(strict_types=1);

namespace Meteo\Commands;

final class AggregateCommand extends LockedCommand
{
    public static function name(): string
    {
        return 'weather:aggregate';
    }

    public static function description(): string
    {
        return 'Recompute rainfall increments and daily summaries; apply raw payload retention';
    }

    public static function options(): array
    {
        return [
            'days=N' => 'Rebuild the last N local days (default 2)',
            'all' => 'Rebuild every day with data',
            'from=DATE' => 'Rebuild from this date (YYYY-MM-DD)',
            'to=DATE' => 'Rebuild up to this date (default today)',
        ];
    }

    protected function handleLocked(): int
    {
        $sync = $this->app->sync();
        $station = $sync->station();
        $stationId = (int) $station['id'];
        $measurements = $this->app->measurements();
        $tz = $this->app->config()->timezone();

        if ($this->flag('all')) {
            $from = $measurements->earliestTime($stationId);
            $to = $measurements->latestTime($stationId);
            if ($from === null || $to === null) {
                $this->info('No measurements stored yet.');

                return self::SUCCESS;
            }
        } else {
            $to = $this->dateOption('to')?->modify('+1 day -1 second') ?? new \DateTimeImmutable('now');
            $from = $this->dateOption('from')
                ?? (new \DateTimeImmutable('today', $tz))->modify('-' . ($this->intOption('days', 2, 1, 3650) - 1) . ' days');
        }

        $this->line(sprintf('Recomputing %s → %s…', $from->setTimezone($tz)->format('Y-m-d'), $to->setTimezone($tz)->format('Y-m-d')));
        $updated = $this->app->rainfall()->recompute($stationId, $from, $to);
        $days = $this->flag('all')
            ? $this->app->aggregation()->rebuildAll($stationId, $measurements)
            : $this->app->aggregation()->rebuildDays($stationId, $from, $to);
        $purged = $measurements->purgeRawPayloads($this->app->config()->int('weather.raw_retention_days'));
        $this->app->cache()->clear();

        $this->info(sprintf('Rain increments updated: %d · daily summaries written: %d · raw payloads purged: %d', $updated, $days, $purged));

        return self::SUCCESS;
    }
}
