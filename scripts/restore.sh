#!/bin/sh
# Estació Meteo — restore a backup produced by scripts/backup.sh.
#
# Usage: scripts/restore.sh <file.dump> <target-database>
#
# Restores into an EMPTY database that you created beforehand, e.g.
#   createdb -O weather_owner weather_restore
# It never drops or overwrites an existing database: point the application
# at the restored database (DB_DATABASE) once you have checked it.
set -eu

if [ $# -ne 2 ]; then
    echo "usage: $0 <file.dump> <target-database>" >&2
    exit 64
fi
file="$1"
target="$2"

[ -f "$file" ] || { echo "no such file: $file" >&2; exit 66; }
pg_restore --list "$file" >/dev/null

tables="$(psql --dbname="$target" -Atc "SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public'")"
if [ "$tables" != "0" ]; then
    echo "database '$target' is not empty ($tables tables): refusing to restore" >&2
    exit 1
fi

pg_restore --dbname="$target" --no-owner --role="${RESTORE_ROLE:-weather_owner}" --exit-on-error "$file"
echo "restored $file into $target"
echo "next: run 'php bin/console migrate' against it to grant runtime privileges"
