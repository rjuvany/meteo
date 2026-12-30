<?php

declare(strict_types=1);

namespace Meteo\Services;

use Meteo\Http\ApiException;
use Meteo\Repositories\HistoryRepository;
use Meteo\Repositories\MeasurementRepository;
use Meteo\Repositories\SummaryRepository;
use Meteo\Support\Config;
use Meteo\Weather\Calculations;
use Meteo\Weather\Intervals;
use Meteo\Weather\Metrics;

/**
 * Historical analysis: validated series, statistics, comparisons, wind
 * rose, records, climate charts and the paginated data table.
 */
final class HistoryService
{
    /** Hard cap on returned points per request. */
    public const int MAX_POINTS = 5000;
    public const int DEFAULT_POINTS = 600;
    public const int MAX_METRICS = 6;

    public function __construct(
        private readonly Config $config,
        private readonly HistoryRepository $history,
        private readonly SummaryRepository $summaries,
        private readonly MeasurementRepository $measurements,
    ) {
    }

    /**
     * @return list<string>
     */
    public static function parseMetrics(?string $value, int $max = self::MAX_METRICS): array
    {
        if ($value === null || trim($value) === '') {
            throw ApiException::validation('"metrics" is required.', ['allowed' => Metrics::names()]);
        }
        $metrics = array_values(array_unique(array_filter(array_map('trim', explode(',', $value)))));
        if (count($metrics) > $max) {
            throw ApiException::validation(sprintf('At most %d metrics per request.', $max));
        }
        foreach ($metrics as $metric) {
            if (!Metrics::exists($metric)) {
                throw ApiException::validation(sprintf('Unknown metric "%s".', $metric), ['allowed' => Metrics::names()]);
            }
        }

        return $metrics;
    }

    public function range(int $stationId, string $preset, ?string $from, ?string $to, ?\DateTimeImmutable $now = null): DateRange
    {
        $earliest = $preset === 'all' ? $this->measurements->earliestTime($stationId) : null;

        return DateRange::resolve($preset, $from, $to, $this->config->timezone(), $now ?? new \DateTimeImmutable('now'), $earliest);
    }

    /**
     * @param list<string> $metrics
     * @return array<string, mixed>
     */
    public function series(int $stationId, array $metrics, DateRange $range, ?string $interval, int $maxPoints = self::DEFAULT_POINTS): array
    {
        $maxPoints = max(10, min(self::MAX_POINTS, $maxPoints));
        $step = $this->config->int('weather.sync_interval');

        if ($interval === null || $interval === '' || $interval === 'auto') {
            $interval = Intervals::auto($range->seconds(), $maxPoints, $step);
        } elseif (!Intervals::exists($interval)) {
            throw ApiException::validation('Invalid interval.', ['allowed' => array_merge(['auto'], Intervals::names())]);
        }

        $estimated = Intervals::estimatePoints($interval, $range->seconds(), $step);
        if ($estimated > self::MAX_POINTS) {
            throw new ApiException(422, 'too_many_points', sprintf(
                'The interval "%s" would return about %d points (maximum %d). Choose a longer interval.',
                $interval,
                $estimated,
                self::MAX_POINTS,
            ), ['suggested_interval' => Intervals::auto($range->seconds(), self::MAX_POINTS, $step)]);
        }

        $rows = $this->history->series($stationId, $metrics, $range->from, $range->to, $interval, self::MAX_POINTS + 1);
        $truncated = count($rows) > self::MAX_POINTS;
        $rows = array_slice($rows, 0, self::MAX_POINTS);

        $tz = $this->config->timezone();
        $points = [];
        $previousTs = null;
        foreach ($rows as $row) {
            $ts = (new \DateTimeImmutable((string) $row['t']))->getTimestamp();
            // In raw mode, insert an explicit gap marker so charts break the line.
            if ($interval === 'raw' && $previousTs !== null && $ts - $previousTs > 2.5 * $step) {
                $gap = ['t' => (new \DateTimeImmutable('@' . ($previousTs + $step)))->setTimezone($tz)->format(DATE_ATOM), 'n' => 0];
                foreach ($metrics as $metric) {
                    $gap[$metric] = null;
                }
                $points[] = $gap;
            }
            $point = ['t' => (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->format(DATE_ATOM), 'n' => (int) $row['n']];
            foreach ($metrics as $metric) {
                $decimals = Metrics::get($metric)['decimals'];
                $point[$metric] = self::round($row[$metric] ?? null, $decimals);
                if (array_key_exists($metric . '__min', $row)) {
                    $point[$metric . '_min'] = self::round($row[$metric . '__min'], $decimals);
                    $point[$metric . '_max'] = self::round($row[$metric . '__max'], $decimals);
                }
            }
            $points[] = $point;
            $previousTs = $ts;
        }

        return [
            'range' => $this->rangeInfo($range),
            'interval' => $interval,
            'metrics' => array_map(static fn (string $m): array => ['name' => $m] + array_intersect_key(Metrics::get($m), array_flip(['unit', 'aggregation', 'decimals', 'group'])), $metrics),
            'points' => $points,
            'truncated' => $truncated,
        ];
    }

    /**
     * @param list<string> $metrics
     * @return array<string, mixed>
     */
    public function summary(int $stationId, array $metrics, DateRange $range): array
    {
        $tz = $this->config->timezone();
        $count = $this->history->countRows($stationId, $range->from, $range->to);
        $elapsedEnd = min($range->to->getTimestamp(), time());
        $expected = max(1, (int) floor(max(0, $elapsedEnd - $range->from->getTimestamp()) / $this->config->int('weather.sync_interval')));

        $stats = [];
        foreach ($metrics as $metric) {
            $definition = Metrics::get($metric);
            $s = $this->history->stats($stationId, $metric, $range->from, $range->to);
            $d = $definition['decimals'];

            if ($definition['aggregation'] === 'circular') {
                $index = $s['prevailing_sector'];
                $stats[$metric] = [
                    'count' => $s['count'],
                    'mean' => self::round($s['mean'], 0),
                    'prevailing_sector' => $index,
                    'prevailing_degrees' => $index === null ? null : $index * 22.5,
                    'calm_count' => $s['calm'],
                ];
                continue;
            }

            $entry = [
                'count' => $s['count'],
                'min' => self::round($s['min'], $d),
                'min_at' => self::isoOrNull($s['min_at'], $tz),
                'max' => self::round($s['max'], $d),
                'max_at' => self::isoOrNull($s['max_at'], $tz),
            ];
            if ($definition['aggregation'] === 'sum') {
                $entry['total'] = self::round($s['sum'], $d);
            } else {
                $entry['avg'] = self::round($s['avg'], $d + 1);
                $entry['median'] = self::round($s['median'], $d);
            }
            $stats[$metric] = $entry;
        }

        return [
            'range' => $this->rangeInfo($range),
            'measurement_count' => $count,
            'expected_count' => $expected,
            'availability_pct' => round(min(100.0, $count * 100.0 / $expected), 1),
            'stats' => $stats,
        ];
    }

    /**
     * Compares one metric over two periods aligned by elapsed time.
     *
     * @return array<string, mixed>
     */
    public function compare(int $stationId, string $metric, DateRange $a, DateRange $b, int $maxPoints = 400): array
    {
        $longest = max($a->seconds(), $b->seconds());
        $interval = Intervals::auto($longest, max(10, min(2000, $maxPoints)), $this->config->int('weather.sync_interval'));
        if ($interval === 'raw') {
            $interval = '5m';
        }

        $build = function (DateRange $range) use ($stationId, $metric, $interval): array {
            $series = $this->series($stationId, [$metric], $range, $interval, self::MAX_POINTS);
            $start = $range->from->getTimestamp();
            $points = array_map(static fn (array $p): array => [
                'offset' => (new \DateTimeImmutable($p['t']))->getTimestamp() - $start,
                't' => $p['t'],
                'v' => $p[$metric],
            ], $series['points']);

            return [
                'range' => $series['range'],
                'points' => $points,
                'summary' => $this->summary($stationId, [$metric], $range)['stats'][$metric],
            ];
        };

        return [
            'metric' => ['name' => $metric] + array_intersect_key(Metrics::get($metric), array_flip(['unit', 'aggregation', 'decimals'])),
            'interval' => $interval,
            'a' => $build($a),
            'b' => $build($b),
        ];
    }

    /** @return array<string, mixed> */
    public function windRose(int $stationId, DateRange $range): array
    {
        $rose = $this->history->windRose($stationId, $range->from, $range->to);
        $total = max(1, $rose['total']);
        $percent = array_map(
            static fn (array $bins): array => array_map(static fn (int $n): float => round($n * 100.0 / $total, 2), $bins),
            $rose['counts'],
        );

        return [
            'range' => $this->rangeInfo($range),
            'sectors' => 16,
            'speed_bins' => HistoryRepository::WIND_ROSE_BINS,
            'counts' => $rose['counts'],
            'percent' => $percent,
            'calm_percent' => round($rose['calm'] * 100.0 / $total, 2),
            'total' => $rose['total'],
            'calm_threshold' => $this->config->float('weather.calm_threshold'),
        ];
    }

    /** @return array<string, mixed> */
    public function records(int $stationId): array
    {
        $tz = $this->config->timezone();
        $records = $this->summaries->records($stationId);
        foreach ($records as $key => $record) {
            if ($record !== null && str_contains($record['at'], ':')) {
                $records[$key]['at'] = self::isoOrNull($record['at'], $tz);
            }
        }

        return ['records' => $records, 'period' => $this->summaries->bounds($stationId)];
    }

    /**
     * Daily summaries for range/heatmap charts plus monthly rainfall and
     * the annual temperature comparison.
     *
     * @return array<string, mixed>
     */
    public function climate(int $stationId, DateRange $range): array
    {
        $tz = $this->config->timezone();
        $fromDate = $range->from->setTimezone($tz)->format('Y-m-d');
        $toDate = $range->to->modify('-1 second')->setTimezone($tz)->format('Y-m-d');

        $days = array_map(static fn (array $r): array => [
            'date' => (string) $r['local_date'],
            'temperature_min' => self::round($r['temperature_min'], 1),
            'temperature_max' => self::round($r['temperature_max'], 1),
            'temperature_avg' => self::round($r['temperature_avg'], 1),
            'rainfall' => self::round($r['rainfall_total'], 1),
            'wind_gust_max' => self::round($r['wind_gust_max'], 1),
            'availability_pct' => self::round($r['availability_pct'], 0),
        ], $this->summaries->days($stationId, $fromDate, $toDate));

        return [
            'range' => $this->rangeInfo($range),
            'days' => $days,
            'monthly_rainfall' => $this->summaries->monthlyRainfall($stationId, $fromDate, $toDate),
            'annual_temperature' => $this->summaries->monthlyTemperatureByYear($stationId, 5),
        ];
    }

    /**
     * @param list<string> $metrics
     * @return array<string, mixed>
     */
    public function table(int $stationId, array $metrics, DateRange $range, string $sort, string $direction, int $page, int $pageSize): array
    {
        if ($sort !== 'measured_at' && !in_array($sort, $metrics, true)) {
            throw ApiException::validation('"sort" must be measured_at or one of the selected metrics.');
        }
        $result = $this->history->page($stationId, $metrics, $range->from, $range->to, $sort, $direction, $page, $pageSize);
        $tz = $this->config->timezone();

        $rows = array_map(function (array $r) use ($metrics, $tz): array {
            $row = ['t' => (new \DateTimeImmutable((string) $r['measured_at']))->setTimezone($tz)->format(DATE_ATOM)];
            $flags = (array) json_decode((string) $r['flags'], true);
            foreach ($metrics as $metric) {
                $row[$metric] = self::round($r[$metric], Metrics::get($metric)['decimals']);
                $column = Metrics::column($metric);
                if (isset($flags[$column])) {
                    $row['flags'][$metric] = $flags[$column];
                }
            }

            return $row;
        }, $result['rows']);

        return [
            'range' => $this->rangeInfo($range),
            'rows' => $rows,
            'pagination' => [
                'page' => $page,
                'page_size' => $pageSize,
                'total' => $result['total'],
                'pages' => (int) max(1, ceil($result['total'] / $pageSize)),
            ],
            'sort' => ['by' => $sort, 'direction' => strtolower($direction) === 'asc' ? 'asc' : 'desc'],
        ];
    }

    /** @return array{from: string, to: string, preset: string, seconds: int} */
    private function rangeInfo(DateRange $range): array
    {
        $tz = $this->config->timezone();

        return [
            'from' => $range->from->setTimezone($tz)->format(DATE_ATOM),
            'to' => $range->to->setTimezone($tz)->format(DATE_ATOM),
            'preset' => $range->preset,
            'seconds' => $range->seconds(),
        ];
    }

    private static function round(mixed $value, int $decimals): ?float
    {
        return $value === null ? null : round((float) $value, $decimals);
    }

    private static function isoOrNull(mixed $value, \DateTimeZone $tz): ?string
    {
        return ($value === null || $value === '') ? null : (new \DateTimeImmutable((string) $value))->setTimezone($tz)->format(DATE_ATOM);
    }

    /** Cardinal helper exposed for templates. */
    public static function compassIndex(?float $degrees): ?int
    {
        return Calculations::compassIndex($degrees);
    }
}
