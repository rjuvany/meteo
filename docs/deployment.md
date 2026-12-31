# Deployment, backups and troubleshooting

## Requirements

- PHP 8.4 or later with `pdo_pgsql`, `intl`, `mbstring`, `curl`; opcache recommended.
- PostgreSQL 17 or later.
- Nginx or Apache 2.4 with PHP-FPM.
- systemd timers or cron.
- Composer 2 at install time. Node.js is **not** needed.

## Option A: Docker Compose (Portainer-friendly)

```sh
cp .env.example .env
# Edit .env:
#   DB_HOST=db
#   DB_PASSWORD=<runtime password>        DB_MIGRATION_PASSWORD=<owner password>
#   ECOWITT_APPLICATION_KEY / ECOWITT_API_KEY / ECOWITT_MAC
#   APP_URL=https://meteo.example.com
docker compose up -d --build
docker compose logs -f app scheduler
```

| Service | Role |
|---|---|
| `db` | PostgreSQL 17 with a persistent `db-data` volume. On first start it creates the runtime role (`docker/postgres/10-meteo-roles.sh`). |
| `app` | PHP-FPM. With `AUTO_MIGRATE=1` it applies pending migrations at start; the advisory lock makes concurrent starts safe. |
| `scheduler` | Runs `weather:sync` every `WEATHER_SYNC_INTERVAL`, `weather:aggregate` hourly and `weather:backfill` daily. |
| `web` | Nginx on port `HTTP_PORT` (default 8080), serving `public/` and proxying PHP. |

**External database:** set `DB_HOST` and the other `DB_*` values to your server, create the roles with
`database/setup/01-roles.sql`, set `COMPOSE_PROFILES=` (empty) in `.env`, and start the stack.

**TLS:** put the stack behind your reverse proxy (Traefik, Nginx Proxy Manager, Caddy…). The proxy
must send `X-Forwarded-For` and `X-Forwarded-Proto`. `TRUSTED_PROXIES` defaults to the private
ranges used by Docker networks.

**First import:**

```sh
docker compose exec app php bin/console weather:test-api
docker compose exec app php bin/console weather:import --days=30
docker compose exec app php bin/console weather:aggregate --all
```

**Update:** `docker compose up -d --build`. Migrations run automatically.

## Option B: native install with Apache (Ubuntu 26.04)

Target: Ubuntu 26.04 LTS with Apache 2.4, PHP 8.6 (PHP-FPM) and PostgreSQL 18. The same procedure
was tested end to end on Debian 13 with PHP 8.4 and PostgreSQL 17; the app needs PHP ≥ 8.4 and
PostgreSQL ≥ 17, so the newer versions are expected to work but have not been tested. On other
releases, replace `8.6` with the installed PHP version everywhere below.

All commands run on the server unless stated otherwise. `meteo.example.com` stands for your domain.

**1. Packages**

```sh
sudo apt update
sudo apt install apache2 php8.6-fpm php8.6-cli php8.6-pgsql php8.6-intl php8.6-mbstring php8.6-curl \
                 composer unzip postgresql certbot python3-certbot-apache
php -v                  # must report 8.6
psql --version          # must report 18
ls /run/php/            # note the FPM socket name, e.g. php8.6-fpm.sock
```

If PHP 8.6 is not in the Ubuntu archive, add `ppa:ondrej/php` first. If PostgreSQL 18 is not, use the
PGDG repository (https://www.postgresql.org/download/linux/ubuntu/). Skip `postgresql` if the server
already runs it. Do not install `libapache2-mod-php`: PHP runs through PHP-FPM.

**2. Code**

From your computer, in the project folder (copy without `vendor/`, `.env` and runtime files):

```sh
rsync -av --exclude vendor --exclude .env --exclude 'storage/cache/*' --exclude 'storage/logs/*' \
      ./ user@server:/tmp/meteo/
```

On the server:

```sh
sudo mkdir -p /var/www/meteo
sudo rsync -a /tmp/meteo/ /var/www/meteo/
sudo chown -R $USER: /var/www/meteo
cd /var/www/meteo
composer install --no-dev --classmap-authoritative
sudo chown -R www-data:www-data storage
```

**3. Configuration**

```sh
cp .env.example .env
nano .env
```

Set at least:

```
APP_URL=https://meteo.example.com
DEMO_MODE=false
DB_HOST=localhost
DB_PASSWORD=<weather_app password>
DB_MIGRATION_PASSWORD=<weather_owner password>
ECOWITT_APPLICATION_KEY=...
ECOWITT_API_KEY=...
ECOWITT_MAC=AA:BB:CC:DD:EE:FF
```

Then make it readable only by root and PHP:

```sh
sudo chown root:www-data .env && sudo chmod 640 .env
```

**4. Database**

`database/setup/01-roles.sql` creates the roles `weather_owner` (migrations) and `weather_app`
(runtime) and the database `weather`. It is idempotent. Enter the same passwords as in `.env`:

```sh
sudo -u postgres psql \
  -v owner_password="$(read -rsp 'owner password: ' p; echo "$p")" \
  -v app_password="$(read -rsp 'app password: ' p; echo "$p")" \
  -f database/setup/01-roles.sql

sudo -u www-data php bin/console migrate
sudo -u www-data php bin/console weather:status
```

**5. First import**

```sh
sudo -u www-data php bin/console weather:test-api --history   # checks the keys, lists the sensors
sudo -u www-data php bin/console weather:import --days=30
sudo -u www-data php bin/console weather:aggregate --all
```

**6. Apache**

```sh
sudo a2enmod rewrite headers proxy proxy_fcgi setenvif deflate
sudo a2dissite 000-default
sudo cp deploy/apache/meteo.conf /etc/apache2/sites-available/meteo.conf
sudo nano /etc/apache2/sites-available/meteo.conf
```

In the file, change:

```
Define METEO_FPM_SOCKET /run/php/php8.6-fpm.sock
ServerName meteo.example.com
```

`METEO_ROOT` already points to `/var/www/meteo`. Then:

```sh
sudo a2ensite meteo
sudo apachectl configtest          # must print "Syntax OK"
sudo systemctl reload apache2
```

The vhost serves only `public/`, executes only `public/index.php`, and denies dotfiles and any other
`.php` file. PHP sends its own security headers; Apache adds them only to static files.

**7. HTTPS**

The domain must already resolve to the server, with ports 80 and 443 open (`sudo ufw allow 'Apache Full'`
if ufw is active):

```sh
sudo certbot --apache -d meteo.example.com
```

Certbot creates the HTTPS copy of the vhost and redirects HTTP to HTTPS. HTTPS is required for the
PWA (service worker) everywhere except `localhost`.

**8. Asset version** (repeat after every deploy that changes `public/assets`):

```sh
cd /var/www/meteo
find public/assets -type f -exec sha256sum {} + | sort | sha256sum | cut -c1-10 > public/assets/version.txt
```

**9. Scheduling and logs**

```sh
sudo cp deploy/systemd/meteo-* /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now meteo-sync.timer meteo-aggregate.timer meteo-forecast.timer meteo-backfill.timer
systemctl list-timers 'meteo-*'
sudo cp deploy/logrotate/meteo /etc/logrotate.d/meteo
```

The timers run `weather:sync` every 5 minutes, `weather:aggregate` and `weather:forecast` hourly, and
`weather:backfill` daily, as `www-data`.

**10. Nightly backup**

`deploy/cron/meteo` also contains the sync jobs (the cron alternative to the timers). With systemd,
keep only the backup line:

```sh
sudo install -d -o postgres -g postgres -m 700 /var/backups/meteo
sudo cp deploy/cron/meteo /etc/cron.d/meteo
sudo sed -i '/weather:/d' /etc/cron.d/meteo
```

The backup runs as `postgres`, which reaches the database through peer authentication without a
password. See [Backups](#backups).

**11. Check**

```sh
sudo -u www-data php bin/console weather:status
curl -s https://meteo.example.com/api/v1/health
```

The dashboard must show data less than 5 minutes old and no "Mode demostració" banner.

**Update** an existing install: copy the new code as in step 2, then run `composer install --no-dev
--classmap-authoritative`, `sudo -u www-data php bin/console migrate`, step 8 and
`sudo systemctl reload php8.6-fpm` (clears opcache).

**Shared hosting / no access to the vhost:** point the document root at `public/` and make sure
`AllowOverride All` (or at least `FileInfo Options Indexes`) is allowed. `public/.htaccess` then
provides the same rewrite and header rules. The host must run `.php` through PHP 8.4 or later.

**Nginx** instead of Apache: `deploy/nginx/meteo.conf`.

**Cron instead of systemd timers:** `sudo cp deploy/cron/meteo /etc/cron.d/meteo` (all lines).

Logs are JSON lines in `storage/logs/app-YYYY-MM-DD.log`. Rotate them with `deploy/logrotate/meteo`.

## Backups

`scripts/backup.sh` writes a compressed `pg_dump` custom-format archive, checks it with
`pg_restore --list`, and deletes archives older than `BACKUP_KEEP_DAYS` (default 30).

```sh
# Native, as postgres (peer authentication; this is what deploy/cron/meteo runs)
sudo -u postgres /var/www/meteo/scripts/backup.sh /var/backups/meteo
# Docker
METEO_DOCKER=1 scripts/backup.sh ./backups
```

**Restore** (only into an empty database; the script never drops anything):

```sh
sudo -u postgres createdb -O weather_owner weather_restore
sudo -u postgres scripts/restore.sh /var/backups/meteo/meteo-weather-20260101T024500Z.dump weather_restore
DB_DATABASE=weather_restore php bin/console migrate   # re-grants runtime privileges
```

Check the restored data, then point `DB_DATABASE` at it. Keep copies off the server.
The measurements are the only irreplaceable data. How long Ecowitt keeps its own history per resolution
has not been verified (see `docs/ecowitt-api.md`), so do not rely on it as a backup.

## Troubleshooting

| Symptom | Check |
|---|---|
| Page says the app is not configured | Run `php bin/console weather:status`. Invalid `.env` values are listed together. |
| "Dades antigues" (stale) | Look at `weather:status` → recent runs. Is the timer active (`systemctl list-timers`) or is the scheduler container running? |
| `weather:sync` exits 75 | Another run still holds the lock. This is harmless; a stuck process releases the lock when it ends. |
| Ecowitt 40010/40011/40012 | Wrong application key, API key or MAC (format `AA:BB:CC:DD:EE:FF`). Run `weather:test-api`. |
| Ecowitt -1 / 45001 | Ecowitt is busy or the rate limit was hit; the request is retried with backoff. Avoid running several manual imports in parallel. |
| Gaps in history | Run `php bin/console weather:backfill --days=30`. Then `weather:aggregate --days=30` rebuilds the summaries. |
| Daily totals look wrong after an import | Run `php bin/console weather:aggregate --all` to recompute rain increments and summaries. |
| Charts do not render | The browser console shows CSP violations or a failed `/assets/vendor/echarts.min.js`. Check that the web server serves `public/assets/`. |
| `permission denied for schema public` | The runtime user ran a DDL statement. Run `migrate` with the `DB_MIGRATION_*` owner credentials. |
| 429 responses | Raise `API_RATE_LIMIT` or check `TRUSTED_PROXIES`. If the proxy is not trusted, all visitors share its IP. |
| 503 / "Service Unavailable" from Apache | PHP-FPM is down or `METEO_FPM_SOCKET` does not match `ls /run/php/`. Check `sudo journalctl -u php8.6-fpm` and `/var/log/apache2/meteo.error.log`. |
| Wrong times (1–2 h offset) | `APP_TIMEZONE` must be `Europe/Madrid`. Data is stored in UTC by design. |
