# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Role and goal

Act as a senior full-stack architect, PHP developer, PostgreSQL specialist and UI/UX designer. Build **Estació Meteo**, a production-ready, mobile-first weather dashboard for a personal Ecowitt station in Calella (Barcelona), with a live dashboard (`/`) and a historical analysis page (`/historical`).

The full requirements live in [docs/SPEC.md](docs/SPEC.md). Read the relevant sections before implementing a feature.

## Session workflow

- At the start of each session, read `PROGRESS.md` and continue from the current phase (phases are defined in SPEC.md §19). If it does not exist yet, inspect the workspace, write the implementation plan and start Phase 1.
- Keep `PROGRESS.md` updated: completed tasks, pending work, technical decisions, known limitations.
- Continue through routine steps without asking for approval. Ask only when a missing decision blocks the work.
- The project lives directly in the workspace root (`meteo/`), not in a `weather-station/` subfolder.
- Do not overwrite existing files without inspecting them, and do not run destructive database operations without explicit authorization.
- Write complete, working code: no placeholders, fake integrations or unresolved TODOs. Run the tests after changes.

## Stack (summary)

PHP 8.5+ (strict types, PSR-4, Composer, PDO, Guzzle, phpdotenv) · PostgreSQL 17+ (TimescaleDB optional, never required) · Vanilla JS ES modules, Apache ECharts, Lucide, all hosted locally · no Node.js or frontend build in production · Nginx/Apache + PHP-FPM, cron/systemd timers, optional Docker Compose for Portainer. Only `public/` is web-accessible.

## Rules that apply to every change

**Language**
- All text shown to users is in Catalan (`ca-ES`, via `resources/lang/ca.php`).
- Code, database identifiers, comments and documentation are in English.

**Time**
- Store timestamps as `TIMESTAMPTZ` in UTC and display them in `Europe/Madrid`.
- Compute daily statistics on local days, handling DST transitions.
- Keep measurement time (`measured_at`) separate from ingestion time (`created_at`).

**Meteorological integrity**
- Never sum cumulative rainfall counters. Derive increments while handling counter resets and gaps.
- A missing value is `NULL`, never zero.
- Use circular statistics for wind direction and `MAX` for gust aggregation.
- Flag implausible values instead of deleting them. Respect the validity limits of heat index and wind chill.
- Never fabricate conditions or forecasts. Document every formula.
- Normalized units: °C, %, hPa, km/h, degrees, mm, mm/h, W/m², µg/m³, ppm.

**Ecowitt**
- Verify endpoints, fields, units and rate limits against https://doc.ecowitt.net/ before relying on them. Do not invent parameters or response fields.
- Only the backend calls Ecowitt, from CLI commands (`bin/console weather:*`). The browser only uses the internal `/api/v1/*` API.
- Credentials must never appear in HTML, JS, client responses, public errors or logs.

**Security and API**
- Use prepared statements and escape all HTML output.
- Strict CSP: no `unsafe-inline` or `unsafe-eval`.
- Public API endpoints are read-only and use allowlisted metrics and intervals, data-point caps and rate limiting.
- Prevent CSV formula injection in exports.

**Data**
- Inserts are idempotent (`ON CONFLICT` on `station_id, measured_at`).
- Demo mode data is isolated from production data and clearly labelled as demo in the UI.
- The PWA must never present cached measurements as live.

## Commands and architecture

```sh
composer install
php bin/console migrate                      # uses DB_MIGRATION_* (owner); advisory-locked
php bin/console weather:demo-seed --months=13   # DEMO_MODE=true only
php bin/console weather:sync | weather:import --days=30 | weather:backfill | weather:aggregate --all | weather:forecast | weather:status | weather:test-api
php -S 127.0.0.1:8000 -t public public/index.php

vendor/bin/phpunit                           # all tests (integration skipped without TEST_DB_DSN)
vendor/bin/phpunit --filter RainfallCalculatorTest
TEST_DB_DSN='pgsql:host=127.0.0.1;port=5432;dbname=x;user=u;password=p' vendor/bin/phpunit --testsuite integration

docker compose up -d --build                 # web, app (auto-migrate), scheduler, db (profile bundled-db)
```

Locally the opcache extension prints load warnings on stderr. They are harmless.

**Architecture** (details: [docs/architecture.md](docs/architecture.md)):
- `bin/console` → `src/Commands/*` → `Services/SyncService` → `Weather/Ecowitt/EcowittClient` + `EcowittParser` → `IngestionService` (DerivedValues, QualityControl) → repositories. `RainfallService` derives `rainfall_increment` from counters, and `AggregationService` builds `weather_daily_summary` over local days.
- `weather:forecast` → `ForecastService` → `Weather/OpenMeteo/*` → `ForecastRepository` (`weather_forecast_daily`). It is a third-party forecast: always attributed, never mixed with measurements, off in demo mode.
- `public/index.php` → `Http/Kernel` (routes, rate limit, ETag, CSP headers) → `Controllers/PageController` (PHP templates in `templates/`) or `ApiController` (`HistoryService`, `CurrentWeatherService`, `ExportService`).
- `Support/Container` is the composition root, and `Support/Config` validates every env variable. The metric allowlist with units, aggregation and plausibility limits lives in `Weather/Metrics`.
- Frontend: `public/assets/js/{dashboard,historical}.js` with `lib/core.js` (i18n, fmt, api) and `lib/charts.js` (lazy ECharts). Server data reaches JS via `<script type="application/json">` blocks, never inline JS or styles.
- Adding a user-facing string means adding it to `resources/lang/ca.php`; it is shared with JS through the `i18n` JSON block.
- Changing the schema means adding a new numbered migration. Never edit an applied one (the checksum is enforced).
