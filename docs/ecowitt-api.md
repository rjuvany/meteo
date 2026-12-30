# Ecowitt Cloud API v3 — integration reference

This document records what the application relies on, where each fact
comes from, and what remains unverified. Re-check it against the official
documentation before going to production.

## Sources

| Source | Status |
|---|---|
| Official docs home, https://doc.ecowitt.net/ | Read 2026-12-30. Sub-pages are rendered client-side and could not be fetched by automated tools. |
| CumulusMX `EcowittApi.cs` (open-source, actively maintained weather station software; references doc page ids 17 and 19 of the official v3 docs) | Read 2026-12-30. Used as the secondary source for endpoints, parameters, response shapes and error codes. |
| Community reports (Home Assistant forum, Weather-Watch forum) | Used only to corroborate. |

## Verified from the official home page

- An **Application Key** and an **API Key** are both required.
- Rate limits: **3 calls/s per Application Key, 1 call/s per API Key**.
  The API must not be used for data mining.
- Ports 80 and 443 only. Responses are JSON.

## Corroborated by CumulusMX (not read on the official reference pages)

### Endpoints (base URL `https://api.ecowitt.net/api/v3`)

| Purpose | Path |
|---|---|
| Real-time data | `GET /device/real_time` |
| History data | `GET /device/history` |
| Device list | `GET /device/list` |

The official sidebar also lists "Getting device detail" (`/device/info`)
and "Get available device history data groups". Their parameters were not
verified, so the application does not call them.

### Common parameters

- `application_key`, `api_key` — credentials.
- `mac` — device MAC address in uppercase, `AA:BB:CC:DD:EE:FF`; or
  `imei` for cellular devices (numeric identifier). The application sends
  `imei` when `ECOWITT_DEVICE_ID` is set and `ECOWITT_MAC` is empty.
- Unit selection: `temp_unitid` (1 = °C, 2 = °F), `pressure_unitid`
  (3 = hPa, 4 = inHg, 5 = mmHg), `wind_speed_unitid` (6 = m/s, 7 = km/h,
  8 = knots, 9 = mph), `rainfall_unitid` (12 = mm, 13 = in, per CumulusMX
  code; one CumulusMX comment says 13/14, which conflicts).
- `call_back` — comma-separated list of data groups, or `all` (real-time
  only; reported to be rejected by the history endpoint).

**Defensive design:** because unit ids are only partially verified, every
returned value carries its own `unit` string (real-time) or group `unit`
(history), and the normaliser converts **from that unit string**. The
unit-id parameters are only a preference.

### History-specific parameters

- `start_date`, `end_date` — `YYYY-MM-DD HH:MM:SS`. The time zone is not
  documented in the sources read. The application sends station-local time
  (Europe/Madrid) and overlaps windows; duplicates are removed on insert.
- `cycle_type` — `auto`, `5min`, `30min`, `4hour`, `1day`. One community
  report says `240min` is rejected; `1day` is not confirmed for every
  account.
- **At most 24 hours per request** (CumulusMX comment: "The API call is
  limited to fetching 24 hours of data").
- Retention per resolution is **unverified** (community reports conflict).
  The importer tries `5min` first and falls back to `30min`, `4hour` and
  `1day` when a window returns no data. Each record stores the resolution
  it was imported at.

### Response envelope

```json
{ "code": 0, "msg": "success", "time": "1735550000", "data": { ... } }
```

- `code` `0` = success. Values are sent as **strings**, and a missing value
  is the string `"-"`, which the application treats as `NULL`.
- An empty history result has `"data": []` (an empty array, not an object).
- `time` fields are Unix timestamps in seconds (sent as strings).

### Real-time `data` shape

`data.<group>.<field> = { "time": "<unix>", "unit": "<unit>", "value": "<string>" }`

| Group | Fields used |
|---|---|
| `outdoor` | `temperature`, `feels_like`, `app_temp`, `dew_point`, `humidity` |
| `indoor` | `temperature`, `humidity` |
| `solar_and_uvi` | `solar`, `uvi` |
| `rainfall` / `rainfall_piezo` | `rain_rate`, `daily`, `event`, `hourly`, `weekly`*, `monthly`*, `yearly` |
| `wind` | `wind_speed`, `wind_gust`, `wind_direction` |
| `pressure` | `relative`, `absolute` |
| `lightning` | `distance`, `count` |
| `indoor_co2`, `co2_aqi_combo` | `co2`, `24_hours_average` |
| `pm25_ch1..4`, `pm25_aqi_combo` | `pm25`, `real_time_aqi`, `24_hours_aqi` |
| `pm10_aqi_combo` | `pm10`, `real_time_aqi`, `24_hours_aqi` |
| `pm1_aqi_combo`* | `pm1` |
| `temp_and_humidity_ch1..8` | `temperature`, `humidity` |
| `temp_ch1..8` | `temperature` |
| `soil_ch1..8` | `soilmoisture` |
| `leaf_ch1..8` | `leaf_wetness` |
| `water_leak` | `leak_ch1..4` |
| `battery` | many sensor keys, e.g. `sensor_array`, `wind_sensor`, `rainfall_sensor`, `temp_humidity_sensor_ch1..8`, `pm25_sensor_ch1..4`, `lightning_sensor`, `aqi_combo_sensor`, `soilmoisture_sensor_ch1..8` |

\* Not present in the CumulusMX model. Parsed when present, ignored
otherwise.

Groups and fields not listed are kept in `raw_payload` and discovered as
sensors, but not mapped to `weather_measurements` columns.

### History `data` shape

`data.<group>.<field> = { "unit": "<unit>", "list": { "<unix>": "<string>", ... } }`

Fields corroborated for history: `outdoor.{temperature,humidity,dew_point,feels_like,app_temp}`,
`indoor.{temperature,humidity}`, `pressure.{relative,absolute}`,
`wind.{wind_speed,wind_gust,wind_direction}`, `solar_and_uvi.{solar,uvi}`,
`rainfall.{rain_rate,yearly}` (plus `daily`/`event`/`hourly`/`weekly`/`monthly`
where returned), `lightning.{distance,count}`, CO2/PM groups as above.

### Error codes

| Code | Meaning | Handling |
|---|---|---|
| `-1` | System busy | retry with backoff |
| `0` | Success | |
| `40000` | Illegal parameter | fail, no retry |
| `40010` / `40011` | Illegal Application_Key / Api_Key | fail, no retry |
| `40012` | Illegal MAC/IMEI | fail, no retry |
| `40013` / `40014` | Illegal start_date / end_date | fail, no retry |
| `40015` | Illegal cycle_type | fall back to the next resolution |
| `40016` | Illegal call_back | fail, no retry |
| `40017`–`40021` | Missing parameter | fail, no retry |
| `40022` | Illegal voucher type | fail, no retry |
| `43001` | Needs other service support | fail |
| `44001` | Media file or data packet is null | treat as no data |
| `45001` | Over the limit or other error | retry with backoff (rate limit) |
| `46001` | No existing request | fail |
| `47001` | Parse JSON/XML contents error | fail |
| `48001` | Privilege problem | fail, no retry |

## Polling policy

- `weather:sync` makes 1 real-time call per run (default every 300 s), far
  below the limits.
- History import pauses ≥ 1.1 s between calls (the API Key limit is
  1 call/s).
- Retries: up to 4 attempts, exponential backoff (1 s, 2 s, 4 s…) with full
  jitter, for HTTP 429/5xx, network errors and API codes `-1`/`45001`.

## Unverified items to confirm with real credentials

1. The time zone of `start_date`/`end_date`.
2. The full `rainfall_unitid` and `solar_irradiance_unitid` id tables
   (solar is requested as W/m² by unit string check only).
3. History retention per `cycle_type`.
4. Whether `weekly`/`monthly` rainfall counters appear in real-time data
   for every station model.
5. `/device/info` parameters (not used).

Run `php bin/console weather:test-api` with real credentials to check the
live response; it prints the groups and units found, without printing
credentials.
