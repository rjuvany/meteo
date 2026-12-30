#!/bin/sh
# Estació Meteo — PostgreSQL backup (custom format, compressed).
#
# Usage: scripts/backup.sh [target-dir]
#   Env: BACKUP_DIR (default /var/backups/meteo), BACKUP_KEEP_DAYS (default 30),
#        PGHOST/PGPORT/PGUSER/PGDATABASE or ~/.pgpass for credentials.
#        With Docker: METEO_DOCKER=1 runs pg_dump inside the "db" service.
#
# Credentials are read by pg_dump from the environment or ~/.pgpass: never
# put passwords on the command line.
set -eu

dir="${1:-${BACKUP_DIR:-/var/backups/meteo}}"
keep="${BACKUP_KEEP_DAYS:-30}"
db="${PGDATABASE:-weather}"
stamp="$(date -u +%Y%m%dT%H%M%SZ)"
file="$dir/meteo-$db-$stamp.dump"

umask 077
mkdir -p "$dir"

if [ "${METEO_DOCKER:-0}" = "1" ]; then
    cd "$(dirname "$0")/.."
    docker compose exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --format=custom --compress=9 --no-owner' > "$file.tmp"
else
    pg_dump --dbname="$db" --format=custom --compress=9 --no-owner --file="$file.tmp"
fi

# Verify the archive is readable before keeping it.
if [ "${METEO_DOCKER:-0}" = "1" ]; then
    docker compose exec -T db pg_restore --list < "$file.tmp" >/dev/null
else
    pg_restore --list "$file.tmp" >/dev/null
fi
mv "$file.tmp" "$file"
echo "backup written: $file"

# Expire old backups.
find "$dir" -maxdepth 1 -name 'meteo-*.dump' -type f -mtime +"$keep" -delete
