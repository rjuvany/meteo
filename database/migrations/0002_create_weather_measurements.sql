-- Primary time-series table: one row per station observation, normalised
-- to metric units (see docs/calculations.md). NULL means "not measured";
-- it is never interpreted as zero.
--
-- Sizing: 288 rows/day * 365 * 10 years ~ 1.05 M rows per station. A plain
-- B-tree on (station_id, measured_at) serves all range queries; see
-- docs/database.md for partitioning guidance at larger volumes.

CREATE TABLE weather_measurements (
    id                  bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    station_id          integer     NOT NULL REFERENCES weather_stations (id) ON DELETE RESTRICT,
    measured_at         timestamptz NOT NULL,

    outdoor_temperature real,          -- °C
    indoor_temperature  real,          -- °C
    outdoor_humidity    smallint,      -- %
    indoor_humidity     smallint,      -- %
    feels_like          real,          -- °C
    dew_point           real,          -- °C
    heat_index          real,          -- °C (NULL outside applicability range)
    wind_chill          real,          -- °C (NULL outside applicability range)

    pressure_relative   real,          -- hPa (sea-level adjusted by the station)
    pressure_absolute   real,          -- hPa (station level)

    wind_speed          real,          -- km/h
    wind_gust           real,          -- km/h
    wind_direction      smallint,      -- degrees 0-359

    rainfall_rate       real,          -- mm/h
    rainfall_event      real,          -- mm, station counter
    rainfall_hourly     real,          -- mm, station counter
    rainfall_daily      real,          -- mm, station counter
    rainfall_weekly     real,          -- mm, station counter
    rainfall_monthly    real,          -- mm, station counter
    rainfall_yearly     real,          -- mm, station counter
    rainfall_increment  real,          -- mm since previous observation (derived)

    solar_radiation     real,          -- W/m²
    uv_index            real,          -- dimensionless

    pm1                 real,          -- µg/m³
    pm25                real,          -- µg/m³
    pm10                real,          -- µg/m³
    co2                 integer,       -- ppm

    lightning_distance  real,          -- km
    lightning_count     integer,       -- strikes (station counter)

    data_source         text        NOT NULL DEFAULT 'realtime',
    resolution_seconds  integer,
    derived_fields      text[]      NOT NULL DEFAULT '{}',
    quality_flags       jsonb       NOT NULL DEFAULT '{}'::jsonb,
    raw_payload         jsonb,
    created_at          timestamptz NOT NULL DEFAULT now(),

    CONSTRAINT weather_measurements_station_time_key UNIQUE (station_id, measured_at),
    CONSTRAINT weather_measurements_source_check CHECK (data_source IN ('realtime', 'history', 'demo')),
    CONSTRAINT weather_measurements_humidity_check CHECK (
        (outdoor_humidity IS NULL OR outdoor_humidity BETWEEN 0 AND 100)
        AND (indoor_humidity IS NULL OR indoor_humidity BETWEEN 0 AND 100)
    ),
    CONSTRAINT weather_measurements_direction_check CHECK (wind_direction IS NULL OR wind_direction BETWEEN 0 AND 360)
);

-- The unique constraint index (station_id, measured_at) serves range scans.
-- A BRIN index keeps cross-station time scans (retention jobs) cheap.
CREATE INDEX weather_measurements_measured_at_brin
    ON weather_measurements USING brin (measured_at) WITH (pages_per_range = 32);

-- Retention job: find rows that still carry a raw payload.
CREATE INDEX weather_measurements_raw_payload_idx
    ON weather_measurements (station_id, measured_at)
    WHERE raw_payload IS NOT NULL;

-- Flagged (suspicious) values for review.
CREATE INDEX weather_measurements_flagged_idx
    ON weather_measurements (station_id, measured_at)
    WHERE quality_flags <> '{}'::jsonb;

COMMENT ON COLUMN weather_measurements.measured_at IS 'Observation time reported by the station (UTC).';
COMMENT ON COLUMN weather_measurements.created_at IS 'Ingestion time.';
COMMENT ON COLUMN weather_measurements.derived_fields IS 'Columns calculated by the application rather than measured.';
COMMENT ON COLUMN weather_measurements.quality_flags IS 'Suspicious values: {"column": "reason"}. Values are kept, never deleted.';
COMMENT ON COLUMN weather_measurements.rainfall_increment IS 'Rain since the previous observation, from counter differences with reset handling.';
