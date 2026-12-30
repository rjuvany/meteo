-- Weather stations. Demo stations are isolated with is_demo = true and are
-- never read by the application unless DEMO_MODE is enabled.

CREATE TABLE weather_stations (
    id              integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    code            text        NOT NULL,
    name            text        NOT NULL,
    location        text        NOT NULL DEFAULT '',
    latitude        numeric(9, 6),
    longitude       numeric(9, 6),
    altitude_m      numeric(7, 2),
    timezone        text        NOT NULL DEFAULT 'Europe/Madrid',
    provider        text        NOT NULL DEFAULT 'ecowitt',
    device_mac      text,
    device_imei     text,
    model           text,
    is_demo         boolean     NOT NULL DEFAULT false,
    is_active       boolean     NOT NULL DEFAULT true,
    metadata        jsonb       NOT NULL DEFAULT '{}'::jsonb,
    created_at      timestamptz NOT NULL DEFAULT now(),
    updated_at      timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT weather_stations_code_key UNIQUE (code),
    CONSTRAINT weather_stations_provider_check CHECK (provider IN ('ecowitt', 'demo')),
    CONSTRAINT weather_stations_demo_provider_check CHECK (is_demo = (provider = 'demo')),
    CONSTRAINT weather_stations_latitude_check CHECK (latitude IS NULL OR latitude BETWEEN -90 AND 90),
    CONSTRAINT weather_stations_longitude_check CHECK (longitude IS NULL OR longitude BETWEEN -180 AND 180)
);

COMMENT ON TABLE weather_stations IS 'Weather stations; multiple stations supported. Demo stations are isolated by is_demo.';
