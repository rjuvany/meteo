-- Daily statistics per station, computed over the station's LOCAL calendar
-- day (Europe/Madrid), which may be 23 or 25 hours long on DST changes.
-- Rebuilt idempotently by "bin/console weather:aggregate".

CREATE TABLE weather_daily_summary (
    station_id              integer     NOT NULL REFERENCES weather_stations (id) ON DELETE CASCADE,
    local_date              date        NOT NULL,

    temperature_min         real,
    temperature_min_at      timestamptz,
    temperature_max         real,
    temperature_max_at      timestamptz,
    temperature_avg         real,

    humidity_min            smallint,
    humidity_max            smallint,
    humidity_avg            real,

    dew_point_avg           real,

    pressure_min            real,
    pressure_min_at         timestamptz,
    pressure_max            real,
    pressure_max_at         timestamptz,
    pressure_avg            real,

    wind_speed_avg          real,
    wind_speed_max          real,
    wind_gust_max           real,
    wind_gust_max_at        timestamptz,
    wind_direction_avg      smallint,     -- circular mean, calm excluded

    rainfall_total          real,         -- sum of increments; NULL if no rain data
    rainfall_rate_max       real,

    solar_radiation_max     real,
    solar_radiation_avg     real,
    uv_index_max            real,

    measurement_count       integer     NOT NULL DEFAULT 0,
    expected_count          integer     NOT NULL DEFAULT 0,
    availability_pct        real,

    updated_at              timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (station_id, local_date)
);

COMMENT ON TABLE weather_daily_summary IS 'Per-local-day statistics; source for records, heatmaps and long-range charts.';
