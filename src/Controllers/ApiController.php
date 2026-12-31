<?php

declare(strict_types=1);

namespace Meteo\Controllers;

use Meteo\Http\ApiException;
use Meteo\Http\Request;
use Meteo\Http\Response;
use Meteo\Services\DateRange;
use Meteo\Services\HistoryService;
use Meteo\Support\Container;
use Meteo\Weather\Metrics;

/**
 * Read-only public REST API (v1). Documented in docs/openapi.yaml.
 */
final class ApiController
{
    private const array DEFAULT_SUMMARY_METRICS = [
        'outdoor_temperature', 'outdoor_humidity', 'pressure_relative', 'wind_speed', 'wind_gust',
        'wind_direction', 'rainfall', 'solar_radiation', 'uv_index',
    ];

    public function __construct(private readonly Container $app)
    {
    }

    public function current(Request $request): Response
    {
        $context = $this->app->stationContext();
        $data = $this->app->cache()->remember(
            $this->cacheKey('current', []),
            min(30, $this->app->config()->int('cache.ttl')),
            fn (): array => $this->app->currentWeather()->current($context->station()),
        );

        return Response::json($data, 200, $this->meta(), 'public, max-age=15, stale-while-revalidate=30');
    }

    public function forecast(Request $request): Response
    {
        $context = $this->app->stationContext();
        $data = $this->app->cache()->remember(
            $this->cacheKey('forecast', []),
            $this->app->config()->int('cache.ttl'),
            fn (): array => $this->app->forecast()->forecast($context->id()),
        );

        return Response::json($data, 200, $this->meta(), 'public, max-age=60');
    }

    public function history(Request $request): Response
    {
        $stationId = $this->stationId();
        $metrics = HistoryService::parseMetrics($request->query('metrics'));
        $service = $this->app->historyService();
        $range = $service->range($stationId, $request->query('range', '24h') ?? '24h', $request->query('from'), $request->query('to'));
        $interval = $request->query('interval', 'auto');
        $points = $request->queryInt('points', HistoryService::DEFAULT_POINTS, 10, HistoryService::MAX_POINTS);

        $data = $this->app->cache()->remember(
            $this->cacheKey('history', [$metrics, $range->from->getTimestamp(), $range->to->getTimestamp(), $interval, $points]),
            $this->app->config()->int('cache.ttl'),
            static fn (): array => $service->series($stationId, $metrics, $range, $interval, $points),
        );

        return Response::json($data, 200, $this->meta(), $this->rangeCacheControl($range));
    }

    public function summary(Request $request): Response
    {
        $stationId = $this->stationId();
        $metricsParam = $request->query('metrics');
        $metrics = $metricsParam ? HistoryService::parseMetrics($metricsParam, 12) : self::DEFAULT_SUMMARY_METRICS;
        $service = $this->app->historyService();
        $range = $service->range($stationId, $request->query('range', '24h') ?? '24h', $request->query('from'), $request->query('to'));

        $data = $this->app->cache()->remember(
            $this->cacheKey('summary', [$metrics, $range->from->getTimestamp(), $range->to->getTimestamp()]),
            $this->app->config()->int('cache.ttl'),
            static fn (): array => $service->summary($stationId, $metrics, $range),
        );

        return Response::json($data, 200, $this->meta(), $this->rangeCacheControl($range));
    }

    public function records(Request $request): Response
    {
        $stationId = $this->stationId();
        $data = $this->app->cache()->remember(
            $this->cacheKey('records', []),
            300,
            fn (): array => $this->app->historyService()->records($stationId),
        );

        return Response::json($data, 200, $this->meta(), 'public, max-age=300');
    }

    public function compare(Request $request): Response
    {
        $stationId = $this->stationId();
        $metric = $request->query('metric', 'outdoor_temperature') ?? 'outdoor_temperature';
        if (!Metrics::exists($metric)) {
            throw ApiException::validation(sprintf('Unknown metric "%s".', $metric), ['allowed' => Metrics::names()]);
        }
        $service = $this->app->historyService();
        $preset = $request->query('preset', 'today_yesterday') ?? 'today_yesterday';

        [$a, $b] = match ($preset) {
            'today_yesterday' => [$service->range($stationId, 'today', null, null), $service->range($stationId, 'yesterday', null, null)],
            'month' => [$service->range($stationId, 'this_month', null, null), $service->range($stationId, 'last_month', null, null)],
            'year' => [$service->range($stationId, 'this_year', null, null), $service->range($stationId, 'last_year', null, null)],
            'custom' => [
                $service->range($stationId, 'custom', $request->query('a_from'), $request->query('a_to')),
                $service->range($stationId, 'custom', $request->query('b_from'), $request->query('b_to')),
            ],
            default => throw ApiException::validation('Invalid preset.', ['allowed' => ['today_yesterday', 'month', 'year', 'custom']]),
        };
        $points = $request->queryInt('points', 400, 10, 2000);

        $data = $this->app->cache()->remember(
            $this->cacheKey('compare', [$metric, $a->from->getTimestamp(), $a->to->getTimestamp(), $b->from->getTimestamp(), $b->to->getTimestamp(), $points]),
            $this->app->config()->int('cache.ttl'),
            static fn (): array => $service->compare($stationId, $metric, $a, $b, $points),
        );

        return Response::json($data + ['preset' => $preset], 200, $this->meta(), 'public, max-age=60');
    }

    public function windRose(Request $request): Response
    {
        $stationId = $this->stationId();
        $service = $this->app->historyService();
        $range = $service->range($stationId, $request->query('range', '7d') ?? '7d', $request->query('from'), $request->query('to'));
        $data = $this->app->cache()->remember(
            $this->cacheKey('windrose', [$range->from->getTimestamp(), $range->to->getTimestamp()]),
            $this->app->config()->int('cache.ttl'),
            static fn (): array => $service->windRose($stationId, $range),
        );

        return Response::json($data, 200, $this->meta(), $this->rangeCacheControl($range));
    }

    public function daily(Request $request): Response
    {
        $stationId = $this->stationId();
        $service = $this->app->historyService();
        $range = $service->range($stationId, $request->query('range', 'this_year') ?? 'this_year', $request->query('from'), $request->query('to'));
        $data = $this->app->cache()->remember(
            $this->cacheKey('daily', [$range->from->getTimestamp(), $range->to->getTimestamp()]),
            max(60, $this->app->config()->int('cache.ttl')),
            static fn (): array => $service->climate($stationId, $range),
        );

        return Response::json($data, 200, $this->meta(), $this->rangeCacheControl($range));
    }

    public function observations(Request $request): Response
    {
        $stationId = $this->stationId();
        $metrics = HistoryService::parseMetrics($request->query('metrics'), 12);
        $service = $this->app->historyService();
        $range = $service->range($stationId, $request->query('range', '24h') ?? '24h', $request->query('from'), $request->query('to'));
        $page = $request->queryInt('page', 1, 1, 100000);
        $pageSize = $request->queryInt('page_size', 50, 10, 500);
        $sort = $request->query('sort', 'measured_at') ?? 'measured_at';
        $dir = $request->query('dir', 'desc') ?? 'desc';
        if (!in_array($dir, ['asc', 'desc'], true)) {
            throw ApiException::validation('"dir" must be asc or desc.');
        }

        $data = $service->table($stationId, $metrics, $range, $sort, $dir, $page, $pageSize);

        return Response::json($data, 200, $this->meta(), 'public, max-age=30');
    }

    public function sensors(Request $request): Response
    {
        $stationId = $this->stationId();
        $tz = $this->app->config()->timezone();
        $data = $this->app->cache()->remember($this->cacheKey('sensors', []), 60, function () use ($stationId, $tz): array {
            $sensors = [];
            foreach ($this->app->sensors()->listWithLatest($stationId) as $row) {
                $key = (string) $row['sensor_key'];
                $sensors[$key] ??= [
                    'key' => $key,
                    'type' => $row['sensor_type'],
                    'channel' => $row['channel'] === null ? null : (int) $row['channel'],
                    'name' => $row['name'],
                    'last_seen_at' => (new \DateTimeImmutable((string) $row['last_seen_at']))->setTimezone($tz)->format(DATE_ATOM),
                    'readings' => [],
                ];
                $sensors[$key]['readings'][(string) $row['metric']] = [
                    'value' => $row['value'] === null ? null : round((float) $row['value'], 2),
                    'unit' => $row['unit'],
                    'measured_at' => (new \DateTimeImmutable((string) $row['measured_at']))->setTimezone($tz)->format(DATE_ATOM),
                ];
            }

            return ['sensors' => array_values($sensors)];
        });

        return Response::json($data, 200, $this->meta(), 'public, max-age=60');
    }

    public function status(Request $request): Response
    {
        $context = $this->app->stationContext();
        $station = $context->station();
        $config = $this->app->config();
        $tz = $config->timezone();
        $latest = $station ? $this->app->measurements()->latestTime((int) $station['id']) : null;
        $lastSync = $station ? $this->app->syncLogs()->last((int) $station['id']) : null;
        $lastSuccess = $station ? $this->app->syncLogs()->lastSuccessful((int) $station['id']) : null;
        $age = $latest ? time() - $latest->getTimestamp() : null;

        return Response::json([
            'demo' => $config->isDemo(),
            'station_configured' => $station !== null,
            'latest_measurement_at' => $latest?->setTimezone($tz)->format(DATE_ATOM),
            'age_seconds' => $age,
            'stale' => $age === null || $age > $config->int('weather.stale_threshold'),
            'stale_threshold' => $config->int('weather.stale_threshold'),
            'sync_interval' => $config->int('weather.sync_interval'),
            'last_sync' => $lastSync === null ? null : [
                'started_at' => (new \DateTimeImmutable((string) $lastSync['started_at']))->setTimezone($tz)->format(DATE_ATOM),
                'status' => $lastSync['status'],
            ],
            'last_success_at' => isset($lastSuccess['finished_at'])
                ? (new \DateTimeImmutable((string) $lastSuccess['finished_at']))->setTimezone($tz)->format(DATE_ATOM)
                : null,
        ], 200, $this->meta(), 'public, max-age=15');
    }

    public function export(Request $request): Response
    {
        $stationId = $this->stationId();
        $format = $request->query('format', 'csv') ?? 'csv';
        if (!in_array($format, ['csv', 'json'], true)) {
            throw ApiException::validation('"format" must be csv or json.');
        }
        $metrics = $request->query('metrics')
            ? HistoryService::parseMetrics($request->query('metrics'), count(Metrics::names()))
            : Metrics::names();
        $service = $this->app->historyService();
        $range = $service->range($stationId, $request->query('range', '24h') ?? '24h', $request->query('from'), $request->query('to'));
        $export = $this->app->export();

        // Validate the size before any byte is sent.
        $rows = $export->count($stationId, $range);
        $max = $this->app->config()->int('api.export_max_rows');
        if ($rows > $max) {
            throw new ApiException(413, 'export_too_large', sprintf('The export has %d rows; the maximum is %d. Narrow the range.', $rows, $max));
        }

        $tz = $this->app->config()->timezone();
        $filename = sprintf(
            'meteo%s_%s_%s.%s',
            $this->app->config()->isDemo() ? '-demo' : '',
            $range->from->setTimezone($tz)->format('Ymd-Hi'),
            $range->to->setTimezone($tz)->format('Ymd-Hi'),
            $format,
        );

        @set_time_limit(300);

        return Response::stream(
            static function (callable $write) use ($export, $stationId, $metrics, $range, $format): void {
                $export->stream($stationId, $metrics, $range, $format, $write);
            },
            [
                'Content-Type' => $format === 'csv' ? 'text/csv; charset=utf-8' : 'application/json; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                'Cache-Control' => 'no-store',
                'X-Accel-Buffering' => 'no',
            ],
        );
    }

    public function health(Request $request): Response
    {
        try {
            $this->app->db()->fetchValue('SELECT 1');
            $db = 'ok';
        } catch (\Throwable) {
            $db = 'unavailable';
        }

        return Response::json(
            ['status' => $db === 'ok' ? 'ok' : 'degraded', 'database' => $db, 'time' => gmdate(DATE_ATOM)],
            $db === 'ok' ? 200 : 503,
            [],
            'no-store',
        );
    }

    public function openapi(Request $request): Response
    {
        $path = $this->app->config()->string('base_path') . '/docs/openapi.yaml';
        $content = is_file($path) ? (string) file_get_contents($path) : '';

        return new Response($content, $content === '' ? 404 : 200, [
            'Content-Type' => 'application/yaml; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    private function stationId(): int
    {
        $id = $this->app->stationContext()->id();
        if ($id === null) {
            throw new ApiException(404, 'no_station', 'No weather data has been collected yet.');
        }

        return $id;
    }

    /** @param array<int, mixed> $parts */
    private function cacheKey(string $name, array $parts): string
    {
        return 'api:' . $name . ':' . ($this->app->config()->isDemo() ? 'demo' : 'main') . ':' . md5((string) json_encode($parts));
    }

    /** @return array<string, mixed> */
    private function meta(): array
    {
        return ['demo' => $this->app->config()->isDemo(), 'timezone' => $this->app->config()->string('app.timezone')];
    }

    private function rangeCacheControl(DateRange $range): string
    {
        // Closed periods in the past change rarely; live periods refresh often.
        return $range->to->getTimestamp() < time() - 86400
            ? 'public, max-age=3600'
            : 'public, max-age=60';
    }
}
