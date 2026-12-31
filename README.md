# Estació Meteo

A self-hosted, mobile-first dashboard for a personal Ecowitt weather station in Calella (Barcelona).
It has a live dashboard (`/`), a historical analysis page (`/historical`) and a read-only JSON/CSV API
(`/api/v1`). The interface is in Catalan.

- PHP 8.4+ (8.5 recommended) and PostgreSQL 17+. No framework and no Node.js.
- Data comes from the official Ecowitt Cloud API v3, called only from CLI commands on the server.
- Three-day forecast from [Open-Meteo](https://open-meteo.com/) (no key; non-commercial use), shown apart from the measurements.
- Rainfall is derived from cumulative counters, wind direction uses circular statistics, and implausible values are flagged and never deleted.
- PWA with offline fallback. Cached data is never presented as live.
- Demo mode with clearly labelled synthetic data, isolated from real measurements.

## Quick start (local, demo data)

```sh
composer install
cp .env.example .env            # set DB_*; DEMO_MODE=true for synthetic data
php bin/console migrate
php bin/console weather:demo-seed --months=13
php -S 127.0.0.1:8000 -t public public/index.php
```

With real data, set `DEMO_MODE=false` and the `ECOWITT_*` keys, then run:

```sh
php bin/console weather:test-api          # checks credentials, lists sensors
php bin/console weather:import --days=30  # initial history
php bin/console weather:sync              # latest values (schedule every 5 min)
```

## Console

| Command | Purpose |
|---|---|
| `migrate [--status]` | Apply SQL migrations (owner credentials, advisory-locked). |
| `weather:sync [--quiet]` | Fetch and store the latest measurement. |
| `weather:import [--days=N \| --from=DATE --to=DATE]` | Import history from Ecowitt in 24 h windows. |
| `weather:backfill [--days=N]` | Find gaps and recover them from the history API. |
| `weather:aggregate [--days=N \| --all \| --from --to]` | Recompute rain increments, daily summaries and retention. |
| `weather:forecast [--quiet]` | Fetch the daily forecast from Open-Meteo (schedule hourly). |
| `weather:status` | Configuration, database, freshness and recent runs. |
| `weather:test-api [--history] [--raw]` | Diagnose the Ecowitt connection. |
| `weather:demo-seed [--months=N]` | Generate demo history (only with `DEMO_MODE=true`). |

## Tests

```sh
composer test                                   # whole suite
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --filter RainfallCalculatorTest
TEST_DB_DSN='pgsql:host=127.0.0.1;port=5432;dbname=weather_test;user=…;password=…' vendor/bin/phpunit --testsuite integration
```

The integration tests need a disposable database and are skipped without `TEST_DB_DSN`.

## Documentation

- [docs/deployment.md](docs/deployment.md): Docker Compose, native install, scheduling, backups, troubleshooting
- [docs/architecture.md](docs/architecture.md): structure and data flow
- [docs/database.md](docs/database.md): schema, ER diagram, roles
- [docs/calculations.md](docs/calculations.md): formulas, scales and meteorological rules
- [docs/ecowitt-api.md](docs/ecowitt-api.md): what was verified about the Ecowitt API, and what was not
- [docs/openapi.yaml](docs/openapi.yaml): public API (also served at `/api/v1/openapi.yaml`)
- [docs/SPEC.md](docs/SPEC.md): original requirements

## Licences

Third-party assets are hosted locally: Apache ECharts (Apache-2.0) and Lucide icons (ISC). Their licence
texts are in `public/assets/vendor/`. Forecast data by [Open-Meteo.com](https://open-meteo.com/) (CC BY 4.0).
