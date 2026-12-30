#!/bin/sh
# Runs once, when the bundled PostgreSQL volume is first initialised.
# POSTGRES_USER (the owner, used for migrations) is created by the image;
# this adds the least-privileged runtime role used by the web app and the
# scheduler. Table privileges are granted by "bin/console migrate".
set -eu

if [ -z "${METEO_RUNTIME_PASSWORD:-}" ]; then
    echo "METEO_RUNTIME_PASSWORD is empty: refusing to create a passwordless role" >&2
    exit 1
fi

psql -v ON_ERROR_STOP=1 \
     --username "$POSTGRES_USER" \
     --dbname "$POSTGRES_DB" \
     -v runtime_user="${METEO_RUNTIME_USER:-weather_app}" \
     -v runtime_password="$METEO_RUNTIME_PASSWORD" <<'SQL'
SELECT format('CREATE ROLE %I LOGIN PASSWORD %L', :'runtime_user', :'runtime_password')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'runtime_user') \gexec
SELECT format('GRANT CONNECT ON DATABASE %I TO %I', current_database(), :'runtime_user') \gexec
SELECT format('GRANT USAGE ON SCHEMA public TO %I', :'runtime_user') \gexec
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
SQL
