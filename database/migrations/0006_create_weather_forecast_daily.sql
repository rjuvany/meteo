-- Latest third-party daily forecast (Open-Meteo) per station. Forecast values
-- live apart from measurements and are never mixed with them. Only the most
-- recent forecast is kept; "bin/console weather:forecast" replaces it.

CREATE TABLE weather_forecast_daily (
    station_id                  integer     NOT NULL REFERENCES weather_stations (id) ON DELETE CASCADE,
    forecast_date               date        NOT NULL,     -- station-local calendar day

    weather_code                smallint,                 -- WMO code, most severe of the day
    temperature_min             real,                     -- °C
    temperature_max             real,                     -- °C
    precipitation_sum           real,                     -- mm
    precipitation_probability   smallint,                 -- %, daily maximum
    wind_speed_max              real,                     -- km/h
    wind_gust_max               real,                     -- km/h
    wind_direction              smallint,                 -- degrees, dominant

    fetched_at                  timestamptz NOT NULL,
    PRIMARY KEY (station_id, forecast_date)
);

COMMENT ON TABLE weather_forecast_daily IS 'Latest Open-Meteo daily forecast (CC BY 4.0); not measurements.';
