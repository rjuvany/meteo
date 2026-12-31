<?php

declare(strict_types=1);

namespace Meteo\Http;

use Meteo\Controllers\ApiController;
use Meteo\Controllers\PageController;
use Meteo\Support\Container;

/**
 * Front controller: routing, rate limiting, conditional requests, error
 * handling and security headers.
 */
final class Kernel
{
    /** @var array<string, array{0: string, 1: string}> "METHOD path" => [controller, action] */
    private const array ROUTES = [
        'GET /' => ['page', 'dashboard'],
        'GET /historical' => ['page', 'historical'],
        'GET /api/v1/weather/current' => ['api', 'current'],
        'GET /api/v1/weather/forecast' => ['api', 'forecast'],
        'GET /api/v1/weather/history' => ['api', 'history'],
        'GET /api/v1/weather/summary' => ['api', 'summary'],
        'GET /api/v1/weather/records' => ['api', 'records'],
        'GET /api/v1/weather/compare' => ['api', 'compare'],
        'GET /api/v1/weather/wind-rose' => ['api', 'windRose'],
        'GET /api/v1/weather/daily' => ['api', 'daily'],
        'GET /api/v1/weather/observations' => ['api', 'observations'],
        'GET /api/v1/weather/sensors' => ['api', 'sensors'],
        'GET /api/v1/weather/status' => ['api', 'status'],
        'GET /api/v1/weather/export' => ['api', 'export'],
        'GET /api/v1/health' => ['api', 'health'],
        'GET /api/v1/openapi.yaml' => ['api', 'openapi'],
    ];

    private ?PageController $pages = null;
    private ?ApiController $api = null;

    public function __construct(private readonly Container $app)
    {
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->dispatch($request);
        } catch (ApiException $e) {
            $response = $request->isApi()
                ? Response::error($e->status, $e->errorCode, $e->getMessage(), $e->details)
                : $this->pages()->notFound($request);
        } catch (\Throwable $e) {
            $this->app->logger()->error('Unhandled exception', ['path' => $request->path, 'exception' => $e]);
            $response = $request->isApi()
                ? Response::error(500, 'server_error', $this->app->config()->isDebug() ? $e->getMessage() : 'Internal server error.')
                : $this->pages()->serverError();
        }

        if (!$response->isStream()) {
            $response = $this->conditional($request, $response);
        }

        return SecurityHeaders::apply($response, $request->secure);
    }

    private function dispatch(Request $request): Response
    {
        $method = $request->method === 'HEAD' ? 'GET' : $request->method;
        $route = self::ROUTES[$method . ' ' . $request->path] ?? null;

        if ($route === null) {
            $knownPath = array_filter(array_keys(self::ROUTES), static fn (string $r): bool => str_ends_with($r, ' ' . $request->path));
            if ($knownPath !== []) {
                // All public endpoints are read-only.
                return ($request->isApi()
                    ? Response::error(405, 'method_not_allowed', 'Only GET is supported.')
                    : Response::html('', 405))->withHeader('Allow', 'GET, HEAD');
            }
            if ($request->isApi()) {
                return Response::error(404, 'not_found', 'Unknown endpoint.');
            }

            return $this->pages()->notFound($request);
        }

        if ($request->isApi()) {
            $limited = $this->rateLimit($request, $route[1] === 'export');
            if ($limited !== null) {
                return $limited;
            }
        }

        [$controller, $action] = $route;

        return $controller === 'page'
            ? $this->pages()->{$action}($request)
            : $this->api()->{$action}($request);
    }

    private function rateLimit(Request $request, bool $export): ?Response
    {
        $config = $this->app->config();
        $limiter = new RateLimiter($config->string('cache.path') . '/ratelimit', $config->string('app.name') . $config->string('db.database'));

        $result = $limiter->hit('api', $request->remoteAddr, $config->int('api.rate_limit'));
        if ($result['allowed'] && $export) {
            $result = $limiter->hit('export', $request->remoteAddr, $config->int('api.export_rate_limit'));
        }
        if (random_int(1, 500) === 1) {
            $limiter->prune();
        }

        if ($result['allowed']) {
            return null;
        }

        return Response::error(429, 'rate_limited', 'Too many requests. Please slow down.')
            ->withHeader('Retry-After', (string) max(1, $result['reset'] - time()))
            ->withHeader('X-RateLimit-Limit', (string) $result['limit'])
            ->withHeader('X-RateLimit-Remaining', '0');
    }

    /** Weak ETag + If-None-Match support for cacheable GET responses. */
    private function conditional(Request $request, Response $response): Response
    {
        if ($response->status !== 200 || !in_array($request->method, ['GET', 'HEAD'], true)) {
            return $response;
        }
        if (str_contains($response->headers['Cache-Control'] ?? '', 'no-store')) {
            return $response;
        }

        $etag = 'W/"' . substr(hash('sha256', $response->body), 0, 32) . '"';
        $response->headers['ETag'] = $etag;
        $response->headers['Vary'] = 'Accept-Encoding';

        $ifNoneMatch = $request->header('if-none-match');
        if ($ifNoneMatch !== null && in_array($etag, array_map('trim', explode(',', $ifNoneMatch)), true)) {
            $response->status = 304;
            $response->body = '';
        }

        return $response;
    }

    private function pages(): PageController
    {
        if ($this->pages === null) {
            $view = new View($this->app->config()->string('base_path') . '/templates', $this->app->translator());
            $config = $this->app->config();
            $view->share('config', $config);
            $view->share('assetVersion', AssetVersion::get($config->string('base_path') . '/public'));
            $view->share('fmt', new \Meteo\Support\Format($this->app->translator(), $config->timezone()));
            $view->share('i18n', $this->app->translator()->all());
            $this->pages = new PageController($this->app, $view);
        }

        return $this->pages;
    }

    private function api(): ApiController
    {
        return $this->api ??= new ApiController($this->app);
    }
}
