# PROGRESS: Estació Meteo

This is the development log used to continue work across sessions. The phases are defined in
[docs/SPEC.md §19](docs/SPEC.md).

## Current status

| Phase | Status |
|---|---|
| 1. Inspect, API review, architecture, plan | ✅ done |
| 2. Structure, Composer, config, migrations | ✅ done |
| 3. Ecowitt integration, ingestion, import, CLI | ✅ done (live Ecowitt calls not yet tested; no credentials) |
| 4. Repositories, REST API, calculations, caching | ✅ done |
| 5. Live dashboard, themes | ✅ done |
| 6. Historical analysis, charts, stats, export | ✅ done |
| 7. PWA, demo mode, security and performance | ✅ done |
| 8. Tests, responsive check, deployment, docs | ✅ done (2026-12-30) |
| 9. Three-day forecast (Open-Meteo), added after the original spec | ✅ done (2026-12-31) |

All phases are implemented. Next steps: connect the real station (Ecowitt keys) and verify
the items under "Unverified" below.

## Verification done (2026-12-30)

- PHPUnit: 77 tests and 292 assertions pass. That is 73 unit tests, plus 4 integration tests run against PostgreSQL 17.12
  in Docker with `TEST_DB_DSN`.
- `php -l` passes for every PHP file, including templates, and `node --check` passes for every JS file.
- Demo end to end against PostgreSQL 17: `migrate`, `weather:demo-seed`, `sync`, `aggregate`,
  `backfill` and `status` all work. Every `/api/v1` endpoint returns 200, and invalid input returns 422.
- Headless Chrome (CDP), desktop 1280 px and mobile 390 px, light and dark: no console errors and
  no CSP violations, all 5 dashboard charts and 7 historical charts render, and there is no horizontal scroll.
- `docker compose config` is valid. The images themselves were **not built** in this session.

## Verification of the forecast (2026-12-31)

- PHPUnit: 93 tests (88 unit, 5 integration against PostgreSQL 17.12 in Docker) pass.
- Live `weather:forecast` call: stored values equal the raw Open-Meteo response. HTTP errors keep the previous forecast.
- Headless Chrome at 390, 800 and 1280 px, light and dark: no console or CSP errors and no horizontal scroll.
  Outdated (7 h), expired (25 h), missing table and demo mode all behave as designed.
- Not run: the systemd timer, the cron line and the Docker scheduler loop (syntax-checked or reviewed only).

## Environment (developer machine)

- PHP 8.4.3 CLI. The opcache extension fails to load because of a broken Homebrew capstone link; this is harmless.
- Composer 2.8.5, Docker Desktop, Node (only used for checks, never required).
- Not a git repository.
- `.env` currently points at a local test container (`meteo-test-pg`, port 55432) in demo mode.

## Technical decisions

1. **No framework.** A small front controller, router, DI container (`Support/Container`) and
   console dispatcher. PSR-4 namespace `Meteo\` → `src/`. Runtime dependencies are Guzzle, phpdotenv and psr/log.
2. **PHP version.** The code runs on PHP 8.4 or later. Docker targets `php:8.5-fpm-alpine`.
3. **Ecowitt.** Only `device/real_time`, `device/history` and `device/list` are used (see
   [docs/ecowitt-api.md](docs/ecowitt-api.md)). Values are converted from each value's own `unit`
   string. `"-"` becomes NULL, and `data: []` means no data. Requests are spaced 1.1 s apart. Retries use exponential
   backoff with jitter, and only for -1/45001, HTTP 429/5xx and network errors.
4. **Timestamps.** `measured_at` is the sensor time (falling back to the envelope `time`), stored in UTC.
   `created_at` is the ingestion time. Rows within ±150 s of an existing row are skipped as near-duplicates.
5. **Duplicates.** `UNIQUE (station_id, measured_at)` and `ON CONFLICT`.
6. **Rainfall.** `rainfall_increment` comes from the counter difference, using yearly → monthly → daily (weekly is
   not used because the week start is unknown). A local period change or a drop larger than 0.05 mm counts as a reset,
   and the increment is then the current value. A smaller drop is jitter and gives 0. With no comparable counter the increment is NULL.
   Increments across gaps longer than 30 min are flagged `spans_gap` and **still counted** in totals, both in history
   queries and in daily summaries. Implausible rates are flagged `out_of_range` and excluded.
7. **Aggregation.** Series are bucketed on the fly (`date_bin` for sub-day buckets, local calendar
   buckets for day and longer). Only daily summaries are materialised (`weather_daily_summary`), rebuilt by
   `weather:aggregate` (hourly) and after imports. There is no hourly summary table, because the table is small enough.
8. **Wind direction.** Circular mean, with calm samples (< `WIND_CALM_THRESHOLD`) excluded. Gusts use MAX.
9. **Locking.** Commands that write take a PostgreSQL advisory lock plus a `flock`. When a run is locked out it exits with code 75.
10. **Demo isolation.** Demo mode uses a separate station row (`code='demo'`, `is_demo=true`). Every page and API
    response shows the demo label (`meta.demo`).
11. **Frontend.** Server-rendered PHP plus ES modules. ECharts 6.1.0 and Lucide 1.97.0 are hosted locally. Strict CSP
    with no inline scripts or styles. ECharts tooltips use richText.
12. **Cache and rate limiting.** File-based. Rate-limit keys are salted hashes, so IP addresses are not stored.
13. **Astronomy.** `date_sun_info()`, NOAA solar elevation, and Meeus moon phase.
14. **Conditions.** Derived from measurements only. Sky cover is *estimated* from measured versus Haurwitz clear-sky radiation.
15. **PWA.** Navigation is network-only, with an offline page that never shows cached HTML containing measurements.
    Versioned assets are cache-first. API responses are network-first, and the cached fallback is marked `X-From-Cache: 1`.
16. **Docker.** Services are `web` (nginx), `app` (php-fpm, auto-migrate), `scheduler` (shell loop) and `db` (in the
    `bundled-db` profile). Leaving that profile out lets the stack use an external database.
17. **Forecast.** Open-Meteo daily values, fetched hourly by `weather:forecast` into `weather_forecast_daily` (latest
    only, replaced in one transaction). Four days are requested and three shown, so none is missing after midnight.
    Coordinates are rounded to two decimals. The command does not take the shared sync lock. Outdated after 6 h, hidden
    after 24 h, and disabled in demo mode or with `FORECAST_ENABLED=false`. Attribution (CC BY 4.0) is mandatory.

## Fixes found during verification

- `Migrator::status()` tried to create `schema_migrations` with the runtime user. It is now read-only.
- Layout templates did not receive `$page`, which caused PHP warnings. Fixed.
- The icon sprite had unclosed nested `<svg>` tags, so only the first icon rendered. It was regenerated.
- Translator placeholders: `:page` was being replaced inside `:pages`, in both PHP and JS. Both now match whole names only.
- Daily summaries dropped `spans_gap` rain increments, which disagreed with the history queries. Fixed.
- Key-value lists overflowed their cards on narrow screens (CSS fix). The deprecated `interest-cohort` policy was removed.

## Unverified / known limitations

- **Live Ecowitt API:** not called yet (no credentials). The client follows the official docs
  plus CumulusMX for details that the client-side-rendered doc pages would not reveal. See the open
  items in docs/ecowitt-api.md: field names for some sensor groups, history retention, and the exact rate limits.
- **Docker images** were not built here: `php:8.5-fpm-alpine` extension builds and the scheduler are untested.
- **Native deployment files** (systemd, Apache, Nginx, logrotate, backup and restore scripts) are only syntax-checked.
- **Service worker:** its offline behaviour was not exercised in a browser, because it needs HTTPS or localhost
  and an offline simulation.
- **Weather conditions:** the cloudiness estimate depends on the solar sensor's calibration and on site obstructions.
- Ecowitt console resets other than at local midnight or month start are treated as unexpected resets, using the
  0.05 mm jitter rule.
