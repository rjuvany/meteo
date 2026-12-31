# Architecture

Estació Meteo is a small PHP application that has no framework. It has three entry points:

| Entry point | Purpose |
|---|---|
| `public/index.php` | Front controller for the pages (`/`, `/historical`) and the read-only API (`/api/v1/*`). |
| `bin/console` | CLI commands: migrations, Ecowitt synchronisation, import, backfill, aggregation, forecast, demo data. |
| `public/service-worker.js` | PWA offline behaviour (static assets; API responses are marked as cached and are never shown as live). |

Only `public/` is web-accessible. Secrets live in `.env` (or container environment) outside it.

## Data flow

```
Ecowitt Cloud API v3 ──(HTTPS, CLI only)──► EcowittClient ──► EcowittParser ──► Observation
                                                                                  │
                     DerivedValues (dew point, feels like…) ◄────────────────────┤
                     QualityControl (flags, never deletes)  ◄────────────────────┤
                                                                                  ▼
                                    IngestionService ──► MeasurementRepository (ON CONFLICT upsert,
                                                          ±150 s near-duplicate skip)
                                                          SensorRepository (extra channels)
                                                                                  │
                     RainfallService: counter differences → rainfall_increment ◄─┤
                     AggregationService: local-day weather_daily_summary ◄───────┘

Browser ──► /api/v1/* ──► ApiController ──► CurrentWeatherService / HistoryService / ExportService
                                             └─► HistoryRepository / SummaryRepository (SQL aggregation)
```

The forecast follows its own path: `weather:forecast` (hourly) → `OpenMeteoClient` → `OpenMeteoParser` →
`ForecastRepository` → `ForecastService` → dashboard and `/api/v1/weather/forecast`. It never mixes with
measurements, and a failure only hides that section.

The browser never contacts Ecowitt or Open-Meteo, and credentials never leave the backend. Every CLI run is
recorded in `weather_sync_logs`.

## Source layout

| Path | Contents |
|---|---|
| `src/Support` | `Config` (validated env), `Container` (composition root), `Logger` (JSON lines with secret redaction), `Cache`, `Translator`, `Format`, helpers. |
| `src/Database` | `Database` (thin PDO wrapper, advisory locks, cursors), `ConnectionFactory`, `Migrator`. |
| `src/Weather` | Domain logic: `Metrics` allowlist, `UnitConverter`, `Calculations`, `QualityControl`, `RainfallCalculator`, `Astronomy`, `WeatherCondition`, `Intervals`, `Ecowitt/*`, `OpenMeteo/*`, `Demo/DemoGenerator`. |
| `src/Repositories` | SQL access, one class per aggregate. All queries use prepared statements. |
| `src/Services` | Use cases: sync, ingestion, rainfall, aggregation, history, forecast, export, date ranges. |
| `src/Http` | `Kernel` (routing, rate limiting, ETag/304, security headers), `Request`, `Response`, `View`, `SecurityHeaders`, `RateLimiter`. |
| `src/Controllers` | `PageController` (server-rendered HTML), `ApiController` (JSON/CSV). |
| `src/Commands` | Console commands. |
| `templates/` | Plain PHP templates; all output is escaped with `e()`. |
| `resources/lang/ca.php` | All user-facing text (Catalan). |
| `public/assets` | CSS, ES modules, locally hosted ECharts and Lucide icon sprite. |

## Key decisions

- **No frontend build.** JS is served as native ES modules. ECharts (UMD) is loaded lazily,
  only when a chart scrolls into view.
- **Strict CSP.** No inline scripts or styles. Server data reaches JS through
  `<script type="application/json">` blocks. Dynamic geometry uses SVG attributes or the CSSOM.
  ECharts tooltips use `renderMode: 'richText'`.
- **Server-rendered first paint.** The dashboard is fully rendered in PHP and JS then refreshes it
  from `/api/v1/weather/current`. The page stays usable without JS.
- **Time.** PostgreSQL stores `timestamptz` in UTC and connections use `SET TIME ZONE 'UTC'`.
  Local days, weeks and months are computed with `AT TIME ZONE 'Europe/Madrid'`, so DST days have 23 or 25 hours.
- **Locking.** CLI commands that write take a PostgreSQL advisory lock plus a local `flock`. A
  concurrent run exits with code 75, which timers treat as success.
- **Demo isolation.** Demo mode writes to a separate station row (`code = 'demo'`, `is_demo = true`).
  Production rows are never touched, and every page shows a demo banner.
- **Caching.** API responses are cached in files for `CACHE_TTL` seconds and carry a weak ETag.
  The service worker returns a cached API response only when offline, marked with
  `X-From-Cache: 1`, and the UI then shows it as not live.
