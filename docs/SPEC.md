# Estació Meteo — Product Specification

Full requirements for the project. Moved out of CLAUDE.md; CLAUDE.md keeps the always-on rules and points here.

# 1. PROJECT OVERVIEW

Project name: Estació Meteo
Location: Vic, Barcelona, Spain
Timezone: Europe/Madrid
Default language: Catalan (ca-ES)
Measurement system: Metric

The application must have two main public pages:

1. Live Weather Dashboard
2. Historical Weather Data

The application must automatically retrieve weather measurements
from the Ecowitt Cloud API and store them in a PostgreSQL database
for historical analysis.

All user-facing labels, messages, dates and navigation elements
must be displayed in Catalan.

Source code, database identifiers, comments and technical
documentation must be written in English.

# 2. TECHNOLOGY STACK

Use the following technology stack:

Backend:
- PHP 8.6 or later
- Modern object-oriented PHP
- PHP strict types
- Composer
- PSR-4 autoloading
- PDO with PostgreSQL
- Guzzle HTTP client
- PHP dotenv for environment configuration

Database:
- PostgreSQL 18 or later
- Native PostgreSQL time-series storage
- Optional TimescaleDB support without making it mandatory

Frontend:
- HTML5 semantic markup
- CSS3
- CSS Grid and Flexbox
- CSS custom properties
- Vanilla JavaScript using ES modules
- Apache ECharts for interactive charts
- Lucide Icons
- SVG-based weather indicators

Infrastructure:
- Ubuntu Linux
- Apache
- PHP-FPM
- Cron or systemd timers

Avoid unnecessary dependencies, heavy JavaScript frameworks
and complex frontend build processes.

The application must work without Node.js in production.

# 3. UI/UX DESIGN REQUIREMENTS

Create a premium, modern and professional weather dashboard.

Take visual inspiration from:
- Apple Weather
- Windy
- WeatherFlow Tempest
- Professional meteorological monitoring dashboards

Create an original visual identity.

Design principles:

- Mobile-first responsive design
- Clean and minimalist interface
- High information density without visual clutter
- Large and readable typography
- Rounded cards
- Subtle shadows
- Consistent spacing
- Modern weather icons
- Smooth and lightweight transitions
- Clear visual hierarchy
- Touch-friendly controls
- Light and dark modes
- Automatic system theme detection
- Manual theme selection with local storage persistence
- Accessible color contrast
- WCAG 2.2 AA accessibility
- Support for portrait and landscape orientations

The interface should adapt to:

- Standard smartphones
- Large smartphones
- Tablets
- Desktop monitors
- Large desktop displays

Use a maximum content width for desktop layouts.

Avoid horizontal scrolling on mobile devices, except inside
explicitly scrollable data tables.

The dashboard should feel like a native mobile application.

Use dynamic weather backgrounds and subtle gradients based on
measured weather conditions and time of day where sufficient
data is available.

Avoid excessive animations and decorative elements.

# 4. PAGE 1 – LIVE WEATHER DASHBOARD

Create a public landing page displaying the latest weather
measurements.

Route: /

## Header

Display:

- Weather station name
- Location
- Current local date and time
- Last successful measurement timestamp
- Data freshness indicator
- Weather station connection status
- Light/dark mode toggle
- Navigation to historical data

## Main weather card

Create a visually prominent hero card containing:

- Current outdoor temperature
- Feels-like temperature
- Weather condition icon
- Current weather description when supported by available data
- Today's minimum temperature
- Today's maximum temperature
- Temperature trend
- Relative humidity

The current temperature must be the most prominent value
on the page.

## Weather measurement cards

Create responsive cards for the following measurements,
depending on the sensors available in the Ecowitt station.

### Temperature

- Outdoor temperature
- Indoor temperature
- Feels-like temperature
- Dew point
- Wind chill
- Heat index
- Daily minimum and maximum
- Temperature trend
- Last 24 hours sparkline

### Humidity

- Outdoor relative humidity
- Indoor relative humidity
- Daily minimum and maximum
- Last 24 hours sparkline

### Atmospheric pressure

- Relative atmospheric pressure
- Absolute atmospheric pressure
- Pressure trend over the last three hours
- Last 24 hours chart
- Rising, stable or falling indicator

### Wind

- Current wind speed
- Wind gust
- Maximum daily wind gust
- Wind direction in degrees
- Cardinal direction
- Animated SVG wind compass
- Beaufort scale
- Last 24 hours wind speed chart

### Rainfall

- Current rainfall rate
- Last hour rainfall
- Today's accumulated rainfall
- Last 24 hours rainfall
- Weekly rainfall
- Monthly rainfall
- Yearly rainfall
- Last rainfall timestamp
- Rainfall intensity indicator

### Solar radiation

- Current solar radiation in W/m²
- Maximum daily solar radiation
- Daily solar radiation chart

### UV index

- Current UV index
- Maximum daily UV index
- Color-coded risk level
- Visual UV scale

### Air quality, if available

- PM1
- PM2.5
- PM10
- CO2
- Air quality indicators

### Additional sensors, if available

- Soil moisture
- Soil temperature
- Water temperature
- Lightning detection
- Extra temperature sensors
- Extra humidity sensors
- Sensor battery levels

### Astronomy

Calculate locally using the configured station coordinates:

- Sunrise
- Sunset
- Day length
- Solar noon
- Moon phase

Use a reliable astronomical library or validated algorithms.

## Dashboard charts

Include a section with interactive charts showing:

- Temperature and humidity
- Atmospheric pressure
- Wind speed and gusts
- Rainfall
- Solar radiation and UV index

Provide quick time-range selectors:

- 1 hour
- 6 hours
- 12 hours
- 24 hours
- 48 hours
- 7 days

Charts must support touch interaction, tooltips and responsive
resizing.

## Automatic refresh

- Refresh dashboard data every 60 seconds by default.
- Make the refresh interval configurable.
- Retrieve data from the application's internal API.
- Never call the Ecowitt API directly from the browser.
- Update only the necessary DOM elements.
- Avoid full page reloads.
- Pause automatic refresh when the browser tab is hidden.
- Display the last known measurements during connectivity issues.
- Clearly indicate stale data.
- Display a manual refresh button.

# 5. PAGE 2 – HISTORICAL WEATHER DATA

Route: /historical

Create a complete historical weather analysis page using
measurements stored in PostgreSQL.

## Date and time filters

Provide the following predefined ranges:

- Today
- Yesterday
- Last 24 hours
- Last 7 days
- Last 30 days
- Current week
- Previous week
- Current month
- Previous month
- Current year
- Previous year
- All available history
- Custom date and time range

## Measurement selection

Allow users to select one or multiple weather variables.

Allow compatible variables to be displayed together using
multiple Y axes where appropriate.

## Data aggregation

Support the following resolutions:

- Raw measurements
- 5 minutes
- 15 minutes
- 30 minutes
- Hourly
- Daily
- Weekly
- Monthly
- Yearly

Automatically select an appropriate aggregation interval
depending on the selected time range and screen size.

## Interactive charts

Implement:

- Line charts
- Area charts
- Bar charts
- Combined charts
- Wind rose charts
- Temperature heatmaps
- Monthly rainfall charts
- Annual temperature comparison charts
- Daily minimum and maximum temperature range charts

Charts must support:

- Zoom
- Pan
- Touch gestures
- Interactive legends
- Data tooltips
- Fullscreen mode
- Reset zoom
- PNG export
- Responsive resizing
- Missing data visualization

## Statistical summary

For the selected period, display:

- Minimum value and timestamp
- Maximum value and timestamp
- Average value
- Median value where applicable
- Total accumulated rainfall
- Maximum wind gust
- Prevailing wind direction
- Number of measurements
- Data availability percentage

## Period comparison

Allow users to compare:

- Today versus yesterday
- Current month versus previous month
- Current year versus previous year
- Two custom periods

## Historical records

Create a dedicated section showing:

- Highest recorded temperature
- Lowest recorded temperature
- Maximum wind gust
- Highest daily rainfall
- Highest monthly rainfall
- Highest atmospheric pressure
- Lowest atmospheric pressure

Include the date and time of each record.

## Data table

Provide a detailed historical data table with:

- Server-side pagination
- Sorting
- Date filtering
- Measurement selection
- Configurable page size
- Mobile-friendly presentation

## Data export

Allow users to export the selected historical data as:

- CSV
- JSON

Use server-side streaming for large exports and apply
appropriate resource limits.

# 6. ECOWITT API INTEGRATION

Implement a dedicated Ecowitt API client.

Official documentation:

https://doc.ecowitt.net/

Before implementing the integration, consult the official
Ecowitt API documentation and verify the current endpoints,
authentication requirements, response formats, measurement
units and rate limits.

Do not invent API parameters or response fields.

Support configurable credentials through environment variables:

ECOWITT_API_KEY=
ECOWITT_APPLICATION_KEY=
ECOWITT_MAC=
ECOWITT_DEVICE_ID=
ECOWITT_BASE_URL=

Implement:

- Real-time weather data retrieval
- Available sensor discovery
- Historical data retrieval when supported
- Initial historical data import
- Incremental synchronization
- Automatic recovery of missing measurements when possible
- HTTP connection and request timeouts
- Retry with exponential backoff and jitter
- Rate limit handling
- API error handling
- JSON response validation
- Measurement normalization
- Unit conversion
- Structured logging
- Duplicate prevention

Create a CLI command that retrieves the latest measurements
and stores them in PostgreSQL.

Example:

php bin/console weather:sync

Create additional commands:

php bin/console weather:import
php bin/console weather:backfill
php bin/console weather:status
php bin/console weather:test-api
php bin/console weather:aggregate

Schedule data collection every five minutes by default,
subject to the official API rate limits and station capabilities.

Make the collection interval configurable.

Prevent overlapping synchronization processes using an
appropriate locking mechanism.

The backend must collect data independently of website visits.

Never expose API credentials in HTML, JavaScript, URLs returned
to clients, public error messages or application logs.

# 7. DATABASE DESIGN

Design an efficient PostgreSQL database for long-term storage
of meteorological time-series data.

Create versioned SQL migrations.

Include at least the following tables:

- weather_stations
- weather_measurements
- weather_sensors
- weather_sensor_readings
- weather_sync_logs
- weather_daily_summary

The primary weather_measurements table should include
the following fields where applicable:

- id
- station_id
- measured_at
- outdoor_temperature
- indoor_temperature
- outdoor_humidity
- indoor_humidity
- feels_like
- dew_point
- heat_index
- wind_chill
- pressure_relative
- pressure_absolute
- wind_speed
- wind_gust
- wind_direction
- rainfall_rate
- rainfall_hourly
- rainfall_daily
- rainfall_weekly
- rainfall_monthly
- rainfall_yearly
- rainfall_increment
- solar_radiation
- uv_index
- pm1
- pm25
- pm10
- co2
- raw_payload
- created_at

Use appropriate PostgreSQL data types.

Database requirements:

- TIMESTAMPTZ for timestamps
- UTC storage for all timestamps
- Europe/Madrid for local presentation
- Foreign key constraints
- Unique constraint on station_id and measured_at
- Appropriate composite indexes
- Efficient time-range queries
- Parameterized queries
- Idempotent inserts using ON CONFLICT
- JSONB for optional raw API responses
- Nullable fields for unavailable sensors
- Configurable raw payload retention
- Support for multiple weather stations in the future

Provide recommendations for table partitioning and materialized
views when data volume justifies them.

Preserve historical measurements by default.

Optimize the database for at least ten years of measurements
collected at five-minute intervals.

# 8. METEOROLOGICAL DATA INTEGRITY

Implement meteorologically correct calculations.

Use the following normalized units:

- Temperature: °C
- Humidity: %
- Atmospheric pressure: hPa
- Wind speed: km/h
- Wind direction: degrees
- Rainfall: mm
- Rainfall rate: mm/h
- Solar radiation: W/m²
- UV index: dimensionless
- Particulate matter: µg/m³
- CO2: ppm

Important calculation rules:

- Never sum cumulative rainfall counters directly.
- Calculate rainfall increments while handling counter resets,
  station restarts and missing observations.
- Do not interpret missing measurements as zero.
- Use circular statistics for wind direction.
- Exclude calm or invalid wind observations where appropriate.
- Use maximum values for wind gust aggregation.
- Handle daylight saving time transitions correctly.
- Calculate daily statistics using the station's local timezone.
- Preserve the original measurement timestamp.
- Distinguish measurement time from ingestion time.
- Validate physically implausible measurements.
- Flag suspicious values without silently deleting them.
- Use validated formulas for derived measurements.
- Respect the applicability limits of heat index and wind chill.
- Distinguish measured, calculated and estimated values.
- Never fabricate weather conditions or forecasts.
- Document all calculation formulas and assumptions.

# 9. INTERNAL REST API

Create a versioned internal REST API.

Suggested endpoints:

GET /api/v1/weather/current
GET /api/v1/weather/history
GET /api/v1/weather/summary
GET /api/v1/weather/records
GET /api/v1/weather/compare
GET /api/v1/weather/wind-rose
GET /api/v1/weather/sensors
GET /api/v1/weather/status
GET /api/v1/weather/export
GET /api/v1/health

Example historical request:

GET /api/v1/weather/history?metrics=outdoor_temperature,outdoor_humidity&range=7d&interval=1h

Requirements:

- Consistent JSON response structure
- Appropriate HTTP status codes
- Input validation
- Allowlisted metric names
- Allowlisted aggregation intervals
- Pagination
- Maximum data point limits
- Server-side aggregation
- Cache-Control headers
- ETag support where useful
- Rate limiting
- Consistent error responses
- ISO 8601 timestamps
- OpenAPI documentation

Prevent expensive unrestricted database queries.

All public API endpoints must be read-only.

Administrative and synchronization operations must only
be available through protected CLI commands.

# 10. APPLICATION ARCHITECTURE

Use a clean and modular architecture with separation of concerns.

Suggested project structure:

meteo/   (workspace root)
├── bin/
│   └── console
├── config/
├── database/
│   ├── migrations/
│   ├── queries/
│   └── seeds/
├── public/
│   ├── index.php
│   ├── assets/
│   │   ├── css/
│   │   ├── js/
│   │   ├── icons/
│   │   └── images/
│   ├── manifest.webmanifest
│   └── service-worker.js
├── src/
│   ├── Controllers/
│   ├── Services/
│   ├── Repositories/
│   ├── Models/
│   ├── Database/
│   ├── Http/
│   ├── Commands/
│   ├── Weather/
│   └── Support/
├── templates/
│   ├── layouts/
│   ├── components/
│   ├── dashboard.php
│   └── historical.php
├── resources/
│   └── lang/
│       └── ca.php
├── storage/
│   ├── cache/
│   └── logs/
├── tests/
├── docker/
├── docs/
├── .env.example
├── .gitignore
├── composer.json
├── compose.yaml
└── README.md

Only the public directory must be accessible from the web server.

Keep business logic out of templates and controllers.

Use dependency injection and interfaces where they provide
clear benefits.

Avoid unnecessary architectural complexity.

# 11. SECURITY

Implement production-grade security practices.

- Store secrets outside the public directory.
- Never commit real credentials.
- Use prepared SQL statements.
- Validate and sanitize external input.
- Escape HTML output.
- Protect against XSS and SQL injection.
- Implement a restrictive Content Security Policy.
- Avoid unsafe-inline and unsafe-eval.
- Configure appropriate HTTP security headers.
- Disable production error display.
- Redact sensitive information from logs.
- Use a least-privilege PostgreSQL database user.
- Separate database migration privileges from runtime privileges.
- Restrict CORS to the same origin by default.
- Implement API rate limiting.
- Validate third-party API responses.
- Prevent CSV formula injection.
- Use HTTPS in production.
- Keep dependencies versioned and maintained.

Prefer locally hosted frontend libraries and assets.

# 12. PERFORMANCE

Optimize the application for mobile networks and low-power
devices.

Performance targets:

- Lighthouse Performance score above 90
- Lighthouse Accessibility score above 95
- Largest Contentful Paint below 2.5 seconds
- Cumulative Layout Shift below 0.1
- Interaction to Next Paint below 200 ms

Implement:

- Server-side rendering for initial dashboard content
- Lazy loading of historical charts
- Deferred JavaScript execution
- Efficient SQL queries
- Short-lived server-side caching
- HTTP compression
- Static asset caching
- Responsive chart rendering
- Server-side downsampling
- Minimal DOM updates
- Efficient database connection management

Treat these values as targets and report actual measurements
when testing tools are available.

# 13. PROGRESSIVE WEB APP

Make the application installable as a Progressive Web App.

Include:

- Web app manifest
- Application icons
- Service worker
- Standalone display mode
- Offline fallback page
- Cached static resources
- Last available weather measurements when offline
- Visible offline and stale-data indicators
- Automatic cache version management
- Support for iOS and Android home screen installation

Never present cached weather measurements as live data.

# 14. ENVIRONMENT CONFIGURATION

Provide a complete .env.example file including:

APP_NAME="Estació Meteo"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://meteo.example.com
APP_TIMEZONE=Europe/Madrid
APP_LOCALE=ca_ES

STATION_NAME="Estació Meteorològica de Calella"
STATION_LOCATION="Calella, Barcelona"
STATION_LATITUDE=
STATION_LONGITUDE=
STATION_ALTITUDE=

DB_HOST=localhost
DB_PORT=5432
DB_DATABASE=weather
DB_USERNAME=weather_app
DB_PASSWORD=

ECOWITT_API_KEY=
ECOWITT_APPLICATION_KEY=
ECOWITT_MAC=
ECOWITT_DEVICE_ID=
ECOWITT_BASE_URL=

WEATHER_SYNC_INTERVAL=300
DASHBOARD_REFRESH_INTERVAL=60
WEATHER_STALE_THRESHOLD=900

CACHE_DRIVER=file
CACHE_TTL=60

LOG_LEVEL=warning
DEMO_MODE=false

Validate all required configuration values at startup.

# 15. DEMO MODE

Provide a fully functional demo mode that works without
real Ecowitt credentials.

Generate realistic synthetic meteorological data for testing,
including seasonal and daily variations appropriate for a
Mediterranean coastal climate.

Include at least 12 months of historical demo data.

Simulate:

- Temperature cycles
- Humidity variations
- Rainfall events
- Wind changes
- Atmospheric pressure changes
- Solar radiation cycles
- UV index variations
- Missing measurements
- Sensor outages

Clearly identify demo data in the interface.

Keep demo data isolated from production measurements.

# 16. TESTING

Implement automated tests using PHPUnit.

Include:

- Ecowitt API response parsing
- Unit conversion
- Weather calculations
- Rainfall counter resets
- Wind direction aggregation
- Daylight saving time transitions
- Database inserts and duplicate prevention
- Historical data aggregation
- API input validation
- Missing sensor handling
- API failure recovery
- Data export
- Cache behavior

Test responsive layouts at the following viewport sizes:

- 375 x 812
- 390 x 844
- 430 x 932
- 768 x 1024
- 1024 x 768
- 1440 x 900

When browser testing is available, capture screenshots and
visually inspect the dashboard and historical data pages.

# 17. DEPLOYMENT

Provide two complete deployment options.

Option A — Native Linux deployment

- Ubuntu 26.04 LTS
- Apache with PHP-FPM
- PostgreSQL
- Composer
- Cron or systemd timers
- HTTPS
- File permissions
- Log rotation
- Database backup and restore
- Application update procedure

Option B — Docker Compose deployment

Provide a Portainer-compatible stack containing:

- Nginx
- PHP-FPM application
- PostgreSQL
- Background weather synchronization service

Include:

- Persistent volumes
- Internal Docker networking
- Environment variable configuration
- Health checks
- Restart policies
- Database initialization
- Automatic migrations with safe locking
- Backup and restore instructions

Do not expose PostgreSQL publicly by default.

Allow the application to connect to an existing external
PostgreSQL instance instead of deploying a new database.

# 18. DOCUMENTATION

Generate complete documentation including:

- README.md
- Architecture overview
- Installation instructions
- Database schema
- Entity relationship diagram using Mermaid
- Ecowitt API configuration
- Environment variables reference
- Internal REST API documentation
- Weather calculation formulas
- Scheduled task configuration
- Docker and Portainer deployment
- Backup and recovery
- Troubleshooting
- Maintenance procedures

# 19. IMPLEMENTATION WORKFLOW

Work incrementally using the following phases.

Phase 1:
- Inspect the existing workspace.
- Review the official Ecowitt API documentation.
- Define architecture and technical decisions.
- Create an implementation plan.

Phase 2:
- Create the project structure.
- Configure Composer.
- Implement environment configuration.
- Create database migrations.

Phase 3:
- Implement Ecowitt integration.
- Implement data ingestion and normalization.
- Implement historical import.
- Implement CLI synchronization.

Phase 4:
- Implement repositories and internal REST API.
- Implement meteorological calculations.
- Implement caching.

Phase 5:
- Design and implement the live dashboard.
- Implement all responsive components.
- Implement dark and light themes.

Phase 6:
- Implement historical data analysis.
- Implement interactive charts.
- Implement statistics and data export.

Phase 7:
- Implement PWA functionality.
- Implement demo mode.
- Complete security and performance optimizations.

Phase 8:
- Run automated tests.
- Validate responsive layouts.
- Fix identified issues.
- Complete deployment configurations and documentation.

# 20. IMPORTANT DEVELOPMENT INSTRUCTIONS

Create the actual project files in the current workspace.

Do not limit your response to explanations, pseudocode,
architecture proposals or isolated code snippets.

Implement complete working code.

Do not leave unfinished methods, placeholder implementations,
fake API integrations or unresolved TODO comments.

Use maintained, compatible and stable library versions.

Verify external API documentation before relying on specific
endpoints or response structures.

If real credentials are unavailable, continue development using
the isolated demo mode and documented test fixtures.

Do not overwrite existing user files without inspecting them.

Do not perform destructive database operations without explicit
authorization.

Run tests and validation commands whenever possible.

Maintain a PROGRESS.md file documenting completed tasks,
pending work, technical decisions and known limitations so that
development can continue across multiple sessions.

Continue through all implementation phases without requesting
approval between routine development steps.

Only ask questions when a missing decision genuinely prevents
further implementation.

At the end, provide:

1. Summary of the implemented application.
2. Complete project directory structure.
3. Installation commands.
4. Database initialization commands.
5. Ecowitt configuration instructions.
6. Local execution instructions.
7. Production deployment instructions.
8. Test results.
9. Remaining limitations and unverified functionality.

At the start of each session, read PROGRESS.md and continue from
the current phase. If PROGRESS.md does not exist yet, inspect the
workspace, create the implementation plan, then proceed directly
with the implementation.
