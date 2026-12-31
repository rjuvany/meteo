# Database

PostgreSQL 17 or later. TimescaleDB is optional and never required. Migrations are plain SQL files in
`database/migrations/`, applied in order by `php bin/console migrate`. That command holds an
advisory lock and records checksums in `schema_migrations`.

## Roles

| Role | Rights | Used by |
|---|---|---|
| `weather_owner` | Owns the schema (DDL). | `bin/console migrate` (`DB_MIGRATION_*`). |
| `weather_app` | `SELECT, INSERT, UPDATE, DELETE` on the tables, granted by `migrate`; read-only on `schema_migrations`. | Web app and sync commands (`DB_*`). |

Native setup: `database/setup/01-roles.sql`. Docker: `docker/postgres/10-meteo-roles.sh`.

## Entity-relationship diagram

```mermaid
erDiagram
    weather_stations ||--o{ weather_measurements : has
    weather_stations ||--o{ weather_sensors : has
    weather_sensors  ||--o{ weather_sensor_readings : records
    weather_stations ||--o{ weather_daily_summary : summarises
    weather_stations ||--o{ weather_forecast_daily : "is forecast"
    weather_stations |o--o{ weather_sync_logs : logs

    weather_stations {
        integer id PK
        text code UK "main | demo"
        text name
        numeric latitude
        numeric longitude
        numeric altitude_m
        text timezone
        text device_mac
        boolean is_demo
        jsonb metadata
    }
    weather_measurements {
        bigint id PK
        integer station_id FK
        timestamptz measured_at "UNIQUE with station_id"
        real outdoor_temperature
        smallint outdoor_humidity
        real pressure_relative
        real wind_speed
        real wind_gust
        smallint wind_direction
        real rainfall_daily "cumulative counter"
        real rainfall_yearly "cumulative counter"
        real rainfall_increment "derived, never summed counters"
        real solar_radiation
        text data_source "realtime | history | demo"
        integer resolution_seconds
        text_array derived_fields
        jsonb quality_flags
        jsonb raw_payload
        timestamptz created_at "ingestion time"
    }
    weather_sensors {
        integer id PK
        integer station_id FK
        text sensor_key "UNIQUE with station_id"
        text sensor_type
        smallint channel
        timestamptz last_seen_at
    }
    weather_sensor_readings {
        bigint id PK
        integer sensor_id FK
        timestamptz measured_at
        text metric
        real value
        text unit
    }
    weather_daily_summary {
        integer station_id PK
        date local_date PK
        real temperature_min
        real temperature_max
        real rainfall_total
        real wind_gust_max
        smallint wind_direction_avg "circular mean"
        real availability_pct
    }
    weather_forecast_daily {
        integer station_id PK
        date forecast_date PK
        smallint weather_code "WMO"
        real temperature_min
        real temperature_max
        real precipitation_sum
        smallint precipitation_probability
        real wind_gust_max
        timestamptz fetched_at
    }
    weather_sync_logs {
        bigint id PK
        integer station_id FK
        text command
        text status
        timestamptz started_at
        integer records_inserted
        text error_message
    }
```

`weather_measurements` also stores `indoor_*`, `feels_like`, `dew_point`, `heat_index`,
`wind_chill`, `pressure_absolute`, `rainfall_rate/event/hourly/weekly/monthly`, `uv_index`,
`pm1`, `pm25`, `pm10`, `co2`, `lightning_distance` and `lightning_count`. See
`database/migrations/0002_create_weather_measurements.sql` for comments and units.

## Rules

- **Time.** `measured_at` is the station's measurement time, and `created_at` is the ingestion time. Both are UTC.
- **Idempotency.** Inserts use `ON CONFLICT (station_id, measured_at)`. A row within ±150 s of an
  existing one is skipped as a near-duplicate, because real-time and history timestamps differ by a few seconds.
- **Missing values** are `NULL`, never `0`.
- **Quality flags.** Implausible values are kept, and the column name is recorded with a reason in
  `quality_flags`. Statistics and records exclude flagged values.
- **Forecast.** `weather_forecast_daily` holds only the latest Open-Meteo forecast. Each run replaces it in one transaction.
- **Retention.** `raw_payload` is cleared after `RAW_PAYLOAD_RETENTION_DAYS` by `weather:aggregate`.
  Measurements are never deleted automatically.

## Indexes

- `UNIQUE (station_id, measured_at)`: the main access path for every time-range query.
- BRIN on `measured_at`: cheap index for large append-only tables.
- Partial indexes on rows that still hold `raw_payload` (retention) and on flagged rows.
- `weather_sensor_readings (sensor_id, metric, measured_at)` unique.

## Scale

At a 5-minute cadence, ~105 000 rows per year are created, which plain PostgreSQL handles comfortably. With
TimescaleDB installed, `weather_measurements` can be converted to a hypertable by hand. The
application does not depend on it.
