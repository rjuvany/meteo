#!/bin/sh
# Container entrypoint: optionally applies migrations before starting the
# main process. The migrator holds a PostgreSQL advisory lock, so several
# containers starting at once cannot apply migrations concurrently.
set -eu

cd /var/www/meteo

if [ "${AUTO_MIGRATE:-0}" = "1" ]; then
    attempts=0
    until php bin/console migrate --wait=120; do
        attempts=$((attempts + 1))
        if [ "$attempts" -ge 10 ]; then
            echo "meteo: migrations failed after $attempts attempts" >&2
            exit 1
        fi
        echo "meteo: database not ready, retrying migrations in 5 s…" >&2
        sleep 5
    done
fi

exec "$@"
