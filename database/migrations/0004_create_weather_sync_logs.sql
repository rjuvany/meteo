-- Audit trail of synchronisation, import, backfill and aggregation runs.

CREATE TABLE weather_sync_logs (
    id                  bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    station_id          integer REFERENCES weather_stations (id) ON DELETE SET NULL,
    command             text        NOT NULL,
    status              text        NOT NULL DEFAULT 'running',
    started_at          timestamptz NOT NULL DEFAULT now(),
    finished_at         timestamptz,
    http_requests       integer     NOT NULL DEFAULT 0,
    records_fetched     integer     NOT NULL DEFAULT 0,
    records_inserted    integer     NOT NULL DEFAULT 0,
    records_skipped     integer     NOT NULL DEFAULT 0,
    latest_measured_at  timestamptz,
    error_message       text,
    details             jsonb       NOT NULL DEFAULT '{}'::jsonb,
    CONSTRAINT weather_sync_logs_status_check
        CHECK (status IN ('running', 'success', 'partial', 'failed', 'skipped'))
);

CREATE INDEX weather_sync_logs_station_started_idx
    ON weather_sync_logs (station_id, started_at DESC);

CREATE INDEX weather_sync_logs_command_started_idx
    ON weather_sync_logs (command, started_at DESC);
