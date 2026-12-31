# Calculations and meteorological rules

Every value shown is either measured by the station or computed by one of the formulas below.
The only third-party data is the [forecast](#forecast-open-meteo), which is kept apart. Values computed by the server are listed in
`derived_fields`, and the UI marks them "calculat". Estimates are marked "estimat".

## Units

The Ecowitt request asks for °C, hPa, km/h and mm (`temp_unitid=1`, `pressure_unitid=3`,
`wind_speed_unitid=7`, `rainfall_unitid=12`). Each value is still converted from the unit string the API
returns (`UnitConverter`): °F→°C, inHg/mmHg→hPa, m/s, mph and knots→km/h, in→mm. Solar radiation reported in
lux is converted at 126.7 lux per W/m² and marked as estimated.

## Derived values (`src/Weather/Calculations.php`)

| Value | Formula | Validity |
|---|---|---|
| Dew point | Magnus, *b* = 17.625, *c* = 243.04 °C: γ = ln(RH/100) + bT/(c+T); Td = cγ/(b−γ) | 0 < RH ≤ 100 |
| Heat index | US NWS: Steadman simple formula; Rothfusz regression when the mean of the simple HI and T is ≥ 80 °F, with the NWS low/high humidity adjustments | T ≥ 26.7 °C and RH ≥ 40 %, otherwise `null` |
| Wind chill | JAG/TI (2001): 13.12 + 0.6215T − 11.37V^0.16 + 0.3965TV^0.16 (V in km/h) | T ≤ 10 °C and V > 4.8 km/h, otherwise `null` |
| Feels like | Wind chill if valid, else heat index if valid, else air temperature | — |

The station's own dew point and feels-like values are used when it reports them. The formulas fill gaps only.

## Scales

- **Beaufort** (WMO), km/h upper limits: 1, 6, 12, 20, 29, 39, 50, 62, 75, 89, 103, 118.
- **Compass**: 16 sectors of 22.5°, sector 0 = N centred on 0°.
- **Pressure tendency** (3 h change, UK Met Office): steady < 0.1, slowly < 1.6, normal < 3.6,
  quickly ≤ 6.0, very rapidly > 6.0 hPa.
- **Temperature trend** (1 h change): rising ≥ +0.3 °C, falling ≤ −0.3 °C.
- **Rain intensity** (AEMET-style, mm/h): light ≤ 2, moderate ≤ 15, heavy ≤ 30, very heavy ≤ 60,
  torrential > 60.
- **UV** (WHO): low ≤ 2, moderate ≤ 5, high ≤ 7, very high ≤ 10, extreme > 10.
- **Air quality** (EEA bands, µg/m³). PM2.5: 10/20/25/50/75; PM10: 20/40/50/100/150.
- **CO₂** (ppm): good < 800, moderate < 1000, poor < 1500, bad ≥ 1500.

## Rainfall

Ecowitt reports **cumulative counters** (event, hourly, daily, weekly, monthly, yearly). Counters are
never summed. `RainfallCalculator` derives the rain that fell between two consecutive
observations:

1. Use the first counter that both observations have, in the order yearly → monthly → daily. The weekly
   counter is not used because the console's first weekday is not reported.
2. If the counter's local period changed (new day or month), the counter was reset, and the increment is
   the current value.
3. If the current value is at least the previous value, the increment is the difference.
4. A drop smaller than 0.05 mm is sensor jitter, and the increment is 0.
5. A larger drop is an unexpected reset (e.g. a console restart), and the increment is the current value.
6. With no comparable previous counter, the increment is `NULL` (unknown), never 0.

An increment that spans a gap longer than 30 minutes is still counted. Rain totals for any period are the sum of
`rainfall_increment`, and daily totals use local days.

## Wind

- **Direction averages** use the circular (vector) mean: atan2(Σ sin θ, Σ cos θ). Samples with
  speed below `WIND_CALM_THRESHOLD` are excluded. If the resultant vanishes (opposite directions), there is no
  mean (`null`).
- **Gusts** aggregate with `MAX`, and wind speed with `AVG`.
- **Wind rose**: 16 sectors × speed classes (< 5, 5–12, 12–20, 20–29, 29–39, ≥ 39 km/h), as a percentage
  of all samples with a direction. Calm samples are counted only in `calm_percent`.

## Aggregation

| Metric type | Bucket aggregate |
|---|---|
| Temperatures, humidity, pressure, wind speed, solar, UV, PM, CO₂ | AVG (plus min and max per bucket) |
| Wind gust, rain rate | MAX |
| Rainfall | SUM of increments |
| Wind direction | circular mean |

Buckets of a day or longer follow local calendar days. Daily summaries (`weather_daily_summary`) store min,
max, average and times of extremes, rain total and availability (measurements ÷ expected
measurements at the station's cadence).

## Quality control (`QualityControl`)

The following are flagged but never deleted:

- values outside the plausible limits defined in `Metrics` (e.g. outdoor temperature −40…55 °C);
- dew point more than 0.5 °C above air temperature;
- gust lower than mean wind speed;
- absolute pressure more than 5 hPa above relative pressure;
- step changes within 30 min larger than 8 °C, 40 % RH or 6 hPa.

Statistics, records and charts with the cleaned source exclude flagged values. The data table shows
them highlighted.

## Conditions (`WeatherCondition`)

These come only from measurements:

- **Rain**: measured rain rate > 0.
- **Mist (estimated)**: RH ≥ 97 %, dew-point spread ≤ 1 °C and wind < 10 km/h.
- **Sky cover (estimated)**: measured solar radiation divided by the Haurwitz clear-sky radiation
  (1098 · cos z · e^(−0.059/cos z) W/m²). This is used only with the sun ≥ 10° high: ≥ 0.75 clear, ≥ 0.40 partly
  cloudy, otherwise cloudy. At night or with a low sun, sky cover is not estimated.
- **Windy**: mean wind ≥ 39 km/h (Beaufort 6).

## Astronomy

Sunrise, sunset and solar noon come from PHP `date_sun_info()`. Solar elevation uses the NOAA solar position
equations. Moon phase and illuminated fraction use Meeus,
*Astronomical Algorithms* (2nd ed.), chapter 47 mean elements and equation 48.4 for the phase angle.

## Forecast (Open-Meteo)

`weather:forecast` requests daily values from https://api.open-meteo.com/v1/forecast (default model
selection) and stores them unmodified in `weather_forecast_daily`. The application computes no forecast
of its own, and forecast values never enter measurements, statistics, records or exports.

- **Location**: coordinates rounded to two decimals (about 1 km), plus `STATION_ALTITUDE` for downscaling.
- **Sky condition**: the WMO code of the *most severe* weather expected during the day, not the prevailing one.
- **Precipitation probability**: `precipitation_probability_max`, the daily maximum. **Wind**: daily maximum at
  10 m and dominant direction.
- **Validation**: a response with an unexpected structure or unit is rejected and the previous forecast is kept.
  Missing values are `NULL`.
- **Age**: marked as outdated after 6 h, and hidden after 24 h.
- **Limitation**: Open-Meteo applies one fixed UTC offset to the whole response, so daily values around a DST
  change may be shifted by one hour.
- **Terms**: free for non-commercial use, without ads or subscriptions. Data is CC BY 4.0, so the link next to
  the forecast is mandatory.
