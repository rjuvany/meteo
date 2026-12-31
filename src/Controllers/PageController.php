<?php

declare(strict_types=1);

namespace Meteo\Controllers;

use Meteo\Http\Request;
use Meteo\Http\Response;
use Meteo\Http\View;
use Meteo\Services\DateRange;
use Meteo\Support\Container;
use Meteo\Weather\Metrics;

/**
 * Server-rendered pages. The dashboard is rendered with live data so the
 * first paint needs no JavaScript; the historical page renders its shell
 * and loads charts lazily.
 */
final class PageController
{
    private const array SPARKLINE_METRICS = ['outdoor_temperature', 'outdoor_humidity', 'pressure_relative', 'wind_speed', 'solar_radiation'];

    public function __construct(
        private readonly Container $app,
        private readonly View $view,
    ) {
    }

    public function dashboard(Request $request): Response
    {
        $current = null;
        $sparklines = [];
        $sensors = [];
        $error = null;

        try {
            $station = $this->app->stationContext()->station();
            $current = $this->app->cache()->remember(
                'api:current:' . ($this->app->config()->isDemo() ? 'demo' : 'main') . ':' . md5('[]'),
                min(30, $this->app->config()->int('cache.ttl')),
                fn (): array => $this->app->currentWeather()->current($station),
            );
            if ($station !== null) {
                $stationId = (int) $station['id'];
                $now = new \DateTimeImmutable('now');
                $range = DateRange::resolve('24h', null, null, $this->app->config()->timezone(), $now);
                $series = $this->app->cache()->remember(
                    'page:sparklines:' . $stationId . ':' . intdiv($now->getTimestamp(), 300),
                    300,
                    fn (): array => $this->app->historyService()->series($stationId, self::SPARKLINE_METRICS, $range, '30m', 100),
                );
                foreach (self::SPARKLINE_METRICS as $metric) {
                    $sparklines[$metric] = array_map(static fn (array $p): ?float => $p[$metric], $series['points']);
                }
                $sensors = $this->app->sensors()->listWithLatest($stationId);
            }
        } catch (\Throwable $e) {
            $this->app->logger()->error('Dashboard rendering failed', ['exception' => $e]);
            $error = 'database';
            $current = $this->app->currentWeather()->current(null);
        }

        $html = $this->view->render('dashboard', [
            'page' => 'dashboard',
            'current' => $current,
            'sparklines' => $sparklines,
            'sensors' => $sensors,
            'forecast' => $error === null ? $this->forecast() : null,
            'error' => $error,
        ]);

        return Response::html($html);
    }

    /**
     * The forecast is optional: a failure (e.g. a pending migration) hides it
     * without affecting the measurements.
     *
     * @return array<string, mixed>|null
     */
    private function forecast(): ?array
    {
        if (!$this->app->config()->forecastEnabled()) {
            return null;
        }
        try {
            return $this->app->forecast()->forecast($this->app->stationContext()->id());
        } catch (\Throwable $e) {
            $this->app->logger()->error('Forecast rendering failed', ['exception' => $e]);

            return null;
        }
    }

    public function historical(Request $request): Response
    {
        $html = $this->view->render('historical', [
            'page' => 'historical',
            'metrics' => Metrics::all(),
            'presets' => array_values(array_diff(DateRange::PRESETS, ['1h', '6h', '12h', '48h'])),
        ]);

        return Response::html($html);
    }

    public function notFound(Request $request): Response
    {
        return Response::html($this->view->render('error', ['page' => 'error', 'status' => 404]), 404);
    }

    public function serverError(): Response
    {
        try {
            return Response::html($this->view->render('error', ['page' => 'error', 'status' => 500]), 500);
        } catch (\Throwable) {
            return Response::html('<!doctype html><html lang="ca"><meta charset="utf-8"><title>Error</title><p>S\'ha produït un error.</p></html>', 500);
        }
    }
}
