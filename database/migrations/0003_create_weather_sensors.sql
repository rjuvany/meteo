-- Discovered sensors (extra channels, soil, leaf, PM, batteries...) and
-- their readings. Core station values live in weather_measurements; this
-- pair of tables stores everything else without schema changes.

CREATE TABLE weather_sensors (
    id              integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    station_id      integer     NOT NULL REFERENCES weather_stations (id) ON DELETE RESTRICT,
    sensor_key      text        NOT NULL,          -- e.g. temp_and_humidity_ch1
    sensor_type     text        NOT NULL,          -- e.g. temperature_humidity, soil, battery
    channel         smallint,
    name            text,
    first_seen_at   timestamptz NOT NULL DEFAULT now(),
    last_seen_at    timestamptz NOT NULL DEFAULT now(),
    is_active       boolean     NOT NULL DEFAULT true,
    metadata        jsonb       NOT NULL DEFAULT '{}'::jsonb,
    CONSTRAINT weather_sensors_station_key UNIQUE (station_id, sensor_key)
);

CREATE TABLE weather_sensor_readings (
    id              bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    sensor_id       integer     NOT NULL REFERENCES weather_sensors (id) ON DELETE CASCADE,
    measured_at     timestamptz NOT NULL,
    metric          text        NOT NULL,          -- e.g. temperature, humidity, soil_moisture, battery
    value           real,
    unit            text        NOT NULL DEFAULT '',
    created_at      timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT weather_sensor_readings_key UNIQUE (sensor_id, metric, measured_at)
);

CREATE INDEX weather_sensor_readings_time_idx
    ON weather_sensor_readings USING brin (measured_at) WITH (pages_per_range = 32);
