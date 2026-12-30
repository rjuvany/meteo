-- Estació Meteo — one-time database and role setup (native installs).
--
-- Run as a PostgreSQL superuser, with passwords passed as psql variables
-- so they never end up in this file or in shell history:
--
--   sudo -u postgres psql \
--     -v owner_password="$(read -rsp 'owner: ' p; echo "$p")" \
--     -v app_password="$(read -rsp 'app: ' p; echo "$p")" \
--     -f database/setup/01-roles.sql
--
-- Roles:
--   weather_owner  owns the schema; used only by "bin/console migrate"
--   weather_app    runtime user: SELECT/INSERT/UPDATE/DELETE (granted by migrate)
--
-- The script is idempotent: existing roles and the database are kept.

\set ON_ERROR_STOP on

SELECT format('CREATE ROLE weather_owner LOGIN PASSWORD %L', :'owner_password')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'weather_owner') \gexec

SELECT format('CREATE ROLE weather_app LOGIN PASSWORD %L', :'app_password')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'weather_app') \gexec

SELECT 'CREATE DATABASE weather OWNER weather_owner ENCODING ''UTF8'' TEMPLATE template0'
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = 'weather') \gexec

\connect weather

REVOKE ALL ON DATABASE weather FROM PUBLIC;
GRANT CONNECT ON DATABASE weather TO weather_owner, weather_app;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
ALTER SCHEMA public OWNER TO weather_owner;
GRANT USAGE ON SCHEMA public TO weather_app;

-- Optional: TimescaleDB is never required. Uncomment if the extension is
-- installed and you want it available (the application does not depend on it).
-- CREATE EXTENSION IF NOT EXISTS timescaledb;
