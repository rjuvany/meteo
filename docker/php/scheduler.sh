#!/bin/sh
# Lightweight scheduler for the Docker "scheduler" service (replaces cron):
#   - weather:sync       every WEATHER_SYNC_INTERVAL seconds (default 300)
#   - weather:aggregate  every hour (rebuilds the last 2 local days)
#   - weather:forecast   every hour (Open-Meteo daily forecast)
#   - weather:backfill   once a day (recovers gaps of the last 7 days)
# Each command takes its own lock, so overlapping runs exit with code 75.
set -u

cd /var/www/meteo
interval="${WEATHER_SYNC_INTERVAL:-300}"
case "$interval" in ''|*[!0-9]*) interval=300 ;; esac
[ "$interval" -lt 60 ] && interval=60

last_aggregate=0
last_forecast=0
last_backfill=0

run() {
    php bin/console "$@" 2>&1 || echo "meteo-scheduler: '$*' exited with $?" >&2
}

trap 'exit 0' TERM INT

while :; do
    started=$(date +%s)
    run weather:sync --quiet

    if [ $((started - last_aggregate)) -ge 3600 ]; then
        run weather:aggregate
        last_aggregate=$started
    fi
    if [ $((started - last_forecast)) -ge 3600 ]; then
        run weather:forecast --quiet
        last_forecast=$started
    fi
    if [ $((started - last_backfill)) -ge 86400 ]; then
        run weather:backfill
        last_backfill=$started
    fi

    elapsed=$(( $(date +%s) - started ))
    wait_for=$(( interval - elapsed ))
    [ "$wait_for" -lt 5 ] && wait_for=5
    sleep "$wait_for" &
    wait $!
done
