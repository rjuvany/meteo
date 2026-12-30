<?php

declare(strict_types=1);

namespace Meteo\Weather\Demo;

use Meteo\Models\Measurement;
use Meteo\Models\Observation;
use Meteo\Models\SensorReading;
use Meteo\Weather\Astronomy;
use Meteo\Weather\Calculations;

/**
 * Deterministic synthetic weather for a Mediterranean coastal station
 * (climate inspired by the Maresme coast near Calella).
 *
 * Same seed and timestamp produce the same values, so demo data is
 * reproducible. Simulates daily and seasonal temperature cycles, humidity,
 * sea/land breezes and occasional northerly wind (tramuntana) episodes,
 * synoptic pressure waves, rain events (autumn maximum), solar radiation
 * under variable cloud, UV, air quality, missing observations and sensor
 * outages.
 *
 * Rainfall counters (event/hourly/daily/weekly/monthly/yearly) are
 * accumulated like a real console; increments are derived later from the
 * counters by RainfallService, exactly as for real data.
 */
final class DemoGenerator
{
    /** Monthly mean air temperature (°C), January…December. */
    private const array MONTHLY_MEAN_TEMP = [10.2, 10.8, 12.6, 14.6, 18.0, 21.9, 24.8, 25.3, 22.4, 18.6, 14.2, 11.2];

    /** Mean daily temperature range (°C). */
    private const array MONTHLY_RANGE = [7.5, 7.5, 7.8, 7.8, 7.6, 7.8, 7.4, 7.2, 7.0, 7.0, 7.2, 7.4];

    /** Probability that a day has a rain event, January…December. */
    private const array RAIN_DAY_PROBABILITY = [0.16, 0.15, 0.18, 0.21, 0.20, 0.14, 0.08, 0.12, 0.19, 0.23, 0.20, 0.17];

    /** Typical event total (mm), January…December. */
    private const array RAIN_EVENT_MM = [9.0, 8.0, 9.0, 8.0, 8.5, 7.0, 8.0, 12.0, 14.0, 15.0, 12.0, 10.0];

    private readonly Astronomy $astronomy;

    /** @var array<string, float|null> accumulated rain counters */
    private array $counters = [
        'event' => 0.0, 'daily' => 0.0, 'weekly' => 0.0, 'monthly' => 0.0, 'yearly' => 0.0,
    ];

    /** @var list<array{0: int, 1: float}> recent [timestamp, increment] for the rolling hourly counter */
    private array $lastHour = [];

    private ?int $lastTimestamp = null;
    private int $lastRainAt = 0;

    public function __construct(
        private readonly float $latitude,
        private readonly float $longitude,
        private readonly \DateTimeZone $timezone,
        private readonly int $seed = 20261230,
    ) {
        $this->astronomy = new Astronomy($latitude, $longitude, $timezone);
    }

    /**
     * Restores counters from the latest stored demo observation so live
     * demo syncs continue the series.
     *
     * @param array<string, mixed>|null $latestRow weather_measurements row
     */
    public function resume(?array $latestRow): void
    {
        if ($latestRow === null) {
            return;
        }
        $this->lastTimestamp = (new \DateTimeImmutable((string) $latestRow['measured_at']))->getTimestamp();
        foreach (['event', 'daily', 'weekly', 'monthly', 'yearly'] as $key) {
            $value = $latestRow['rainfall_' . $key] ?? null;
            $this->counters[$key] = $value === null ? 0.0 : (float) $value;
        }
    }

    /**
     * Observations from $from to $to, every $stepSeconds, aligned to the step.
     *
     * @return \Generator<int, Observation>
     */
    public function generate(\DateTimeImmutable $from, \DateTimeImmutable $to, int $stepSeconds = 300): \Generator
    {
        $start = intdiv($from->getTimestamp(), $stepSeconds) * $stepSeconds;
        $end = $to->getTimestamp();

        for ($ts = $start; $ts <= $end; $ts += $stepSeconds) {
            $observation = $this->observationAt($ts, $stepSeconds);
            if ($observation !== null) {
                yield $ts => $observation;
            }
        }
    }

    /** Observation for the most recent step boundary at or before $at. */
    public function current(\DateTimeImmutable $at, int $stepSeconds = 300): ?Observation
    {
        $ts = intdiv($at->getTimestamp(), $stepSeconds) * $stepSeconds;

        // Advance counters through any steps missed since the last stored row.
        if ($this->lastTimestamp !== null && $ts - $this->lastTimestamp > $stepSeconds && $ts - $this->lastTimestamp < 86400 * 3) {
            for ($t = $this->lastTimestamp + $stepSeconds; $t < $ts; $t += $stepSeconds) {
                $this->advanceRain($t, $stepSeconds);
            }
        }

        return $this->observationAt($ts, $stepSeconds, true);
    }

    private function observationAt(int $ts, int $step, bool $forceKeep = false): ?Observation
    {
        $rain = $this->advanceRain($ts, $step);

        // ~1.2 % of observations are missing (gateway upload failures).
        if (!$forceKeep && $this->noise1('missing', $ts / $step) > 0.988) {
            return null;
        }

        $at = new \DateTimeImmutable('@' . $ts);
        $local = $at->setTimezone($this->timezone);
        $dayOfYear = (int) $local->format('z') + ((int) $local->format('G') + (int) $local->format('i') / 60) / 24;
        $days = $ts / 86400.0;

        // --- Cloud and rain state ------------------------------------
        $rainRate = $rain['rate'];
        $cloud = $this->cloudCover($ts, $rainRate > 0 || $this->rainEventToday($ts) !== null);

        // --- Temperature ---------------------------------------------
        $meanTemp = $this->seasonal(self::MONTHLY_MEAN_TEMP, $dayOfYear);
        $range = $this->seasonal(self::MONTHLY_RANGE, $dayOfYear) * (1.0 - 0.55 * $cloud);
        $hour = (int) $local->format('G') + (int) $local->format('i') / 60.0;
        // Minimum near sunrise (~06:30), maximum mid-afternoon (~14:30).
        $diurnal = sin(2 * M_PI * ($hour - 8.5) / 24.0) * 0.5 + 0.15 * sin(4 * M_PI * ($hour - 8.5) / 24.0);
        $synoptic = 2.2 * $this->smoothNoise('temp', $days / 4.0) + 0.8 * $this->smoothNoise('temp2', $days / 1.3);
        $temperature = $meanTemp + $range * $diurnal + $synoptic - ($rainRate > 0 ? 1.5 : 0.0);

        // --- Humidity ------------------------------------------------
        $humidity = 72.0 - 14.0 * $diurnal - 3.0 * $synoptic + 18.0 * $cloud + ($rainRate > 0 ? 15.0 : 0.0)
            + 6.0 * $this->smoothNoise('hum', $days * 3.0);
        $humidity = max(25.0, min(99.0, $humidity));

        // --- Pressure ------------------------------------------------
        $pressure = 1016.5 + 6.5 * $this->smoothNoise('press', $days / 3.5) + 3.0 * $this->smoothNoise('press2', $days / 1.2)
            - 7.0 * $cloud * ($rainRate > 0 ? 1.0 : 0.4) + 0.6 * sin(4 * M_PI * $hour / 24.0);
        $altitude = 10.0;
        $absolute = $pressure * (1 - 0.0065 * $altitude / 288.15) ** 5.255;

        // --- Wind ----------------------------------------------------
        $tramuntana = $this->smoothNoise('tram', $days / 2.5) > 0.62;
        $elevation = $this->astronomy->solarElevation($at);
        if ($tramuntana) {
            $direction = 10.0 + 25.0 * $this->smoothNoise('dirT', $days * 6.0);
            $speed = 28.0 + 14.0 * $this->smoothNoise('spdT', $days * 8.0);
        } elseif ($elevation > 5) {
            // Sea breeze from the south-east during the day.
            $direction = 135.0 + 30.0 * $this->smoothNoise('dirD', $days * 6.0);
            $speed = 9.0 + 7.0 * sin(deg2rad(max(0.0, $elevation))) + 4.0 * $this->smoothNoise('spdD', $days * 10.0);
        } else {
            // Land breeze from the north-west at night.
            $direction = 315.0 + 35.0 * $this->smoothNoise('dirN', $days * 6.0);
            $speed = 4.0 + 3.0 * $this->smoothNoise('spdN', $days * 10.0);
        }
        $speed = max(0.0, $speed + ($rainRate > 0 ? 6.0 : 0.0));
        $gust = $speed * (1.35 + 0.25 * abs($this->smoothNoise('gust', $ts / 600.0))) + ($speed > 2 ? 2.0 : 0.5);
        $direction = fmod($direction + 360.0, 360.0);

        // --- Solar and UV --------------------------------------------
        $clearSky = Calculations::clearSkyRadiation($elevation);
        $solar = max(0.0, $clearSky * (1.0 - 0.78 * $cloud) * (0.97 + 0.03 * $this->noise1('sol', $ts / $step)));
        $uv = $solar * 0.0098 * (0.8 + 0.2 * sin(deg2rad(max(0.0, $elevation))));

        // --- Indoor and air quality ----------------------------------
        $indoorTemp = 21.5 + 0.25 * ($temperature - $meanTemp) + 0.8 * sin(2 * M_PI * ($hour - 10) / 24.0);
        $indoorHum = max(30.0, min(70.0, 50.0 + 0.15 * ($humidity - 70.0)));
        $pm25 = max(1.0, 8.0 + 5.0 * $this->smoothNoise('pm', $days * 2.0) + ($tramuntana ? -3.0 : 0.0) + ($rainRate > 0 ? -3.0 : 0.0));
        $pm10 = $pm25 * 1.7 + 2.0;
        $pm1 = $pm25 * 0.68;
        $co2 = 520.0 + 180.0 * max(0.0, sin(2 * M_PI * ($hour - 16) / 24.0)) + 40.0 * $this->smoothNoise('co2', $days * 4);

        // --- Assemble ------------------------------------------------
        $m = new Measurement($at, 'demo', $step, null);
        $m->set('outdoor_temperature', round($temperature, 1));
        $m->set('outdoor_humidity', (int) round($humidity));
        $m->set('indoor_temperature', round($indoorTemp, 1));
        $m->set('indoor_humidity', (int) round($indoorHum));
        $m->set('pressure_relative', round($pressure, 1));
        $m->set('pressure_absolute', round($absolute, 1));
        $m->set('wind_speed', round($speed, 1));
        $m->set('wind_gust', round($gust, 1));
        $m->set('wind_direction', (int) round($direction) % 360);
        $m->set('rainfall_rate', round($rainRate, 1));
        $m->set('rainfall_event', round($this->counters['event'], 1));
        $m->set('rainfall_hourly', round(array_sum(array_column($this->lastHour, 1)), 1));
        $m->set('rainfall_daily', round($this->counters['daily'], 1));
        $m->set('rainfall_weekly', round($this->counters['weekly'], 1));
        $m->set('rainfall_monthly', round($this->counters['monthly'], 1));
        $m->set('rainfall_yearly', round($this->counters['yearly'], 1));
        $m->set('solar_radiation', round($solar, 1));
        $m->set('uv_index', round($uv, 1));
        $m->set('pm1', round($pm1, 1));
        $m->set('pm25', round($pm25, 1));
        $m->set('pm10', round($pm10, 1));
        $m->set('co2', (int) round($co2));

        // --- Sensor outages ------------------------------------------
        // The outdoor hygrometer drops out for ~1 day roughly every 40 days.
        if ($this->noise1('outage-hum', floor($days)) > 0.975) {
            $m->set('outdoor_humidity', null);
        }
        // The air-quality sensor is offline for ~3 % of 6-hour blocks.
        if ($this->noise1('outage-pm', floor($days * 4)) > 0.97) {
            $m->set('pm1', null);
            $m->set('pm25', null);
            $m->set('pm10', null);
        }

        $observation = new Observation($m);
        $soil = max(5.0, min(60.0, 28.0 + 25.0 * ($this->counters['weekly'] / 40.0) - 6.0 * $diurnal));
        $observation->sensorReadings[] = new SensorReading('soil_ch1', 'soil', 1, 'soil_moisture', round($soil), '%', $at);
        $observation->sensorReadings[] = new SensorReading('temp_and_humidity_ch1', 'temperature_humidity', 1, 'temperature', round($indoorTemp - 3.5, 1), '°C', $at);
        $observation->sensorReadings[] = new SensorReading('temp_and_humidity_ch1', 'temperature_humidity', 1, 'humidity', round($indoorHum + 8), '%', $at);
        $observation->sensorReadings[] = new SensorReading('battery.sensor_array', 'battery', null, 'battery', 0.0, '', $at);
        $observation->sensorReadings[] = new SensorReading('battery.soilmoisture_sensor_ch1', 'battery', 1, 'battery', 1.4, 'V', $at);

        return $observation;
    }

    /**
     * Advances the rain counters by one step and returns the current rate.
     *
     * @return array{rate: float, increment: float}
     */
    private function advanceRain(int $ts, int $step): array
    {
        if ($this->lastTimestamp !== null && $ts <= $this->lastTimestamp) {
            // Same step requested again: never accumulate twice.
            return ['rate' => $this->rainRate($ts), 'increment' => 0.0];
        }

        $local = (new \DateTimeImmutable('@' . $ts))->setTimezone($this->timezone);
        if ($this->lastTimestamp !== null) {
            $prev = (new \DateTimeImmutable('@' . $this->lastTimestamp))->setTimezone($this->timezone);
            if ($prev->format('Y-m-d') !== $local->format('Y-m-d')) {
                $this->counters['daily'] = 0.0;
            }
            if ($prev->format('o-W') !== $local->format('o-W')) {
                $this->counters['weekly'] = 0.0;
            }
            if ($prev->format('Y-m') !== $local->format('Y-m')) {
                $this->counters['monthly'] = 0.0;
            }
            if ($prev->format('Y') !== $local->format('Y')) {
                $this->counters['yearly'] = 0.0;
            }
        }

        $rate = $this->rainRate($ts);
        $increment = round($rate * $step / 3600.0, 2);
        // Tipping-bucket resolution: 0.1 mm; accumulate fractional remainder.
        if ($increment > 0) {
            $this->counters['event'] = ($ts - $this->lastRainAt > 6 * 3600) ? $increment : $this->counters['event'] + $increment;
            $this->counters['daily'] += $increment;
            $this->counters['weekly'] += $increment;
            $this->counters['monthly'] += $increment;
            $this->counters['yearly'] += $increment;
            $this->lastRainAt = $ts;
        } elseif ($ts - $this->lastRainAt > 24 * 3600) {
            $this->counters['event'] = 0.0;
        }

        $this->lastHour[] = [$ts, $increment];
        $this->lastHour = array_values(array_filter($this->lastHour, static fn (array $e): bool => $e[0] > $ts - 3600));
        $this->lastTimestamp = $ts;

        return ['rate' => $rate, 'increment' => $increment];
    }

    /** Rain rate (mm/h) at a time, from a deterministic daily event. */
    private function rainRate(int $ts): float
    {
        $event = $this->rainEventToday($ts);
        if ($event === null) {
            return 0.0;
        }
        [$start, $duration, $total] = $event;
        if ($ts < $start || $ts >= $start + $duration) {
            return 0.0;
        }
        // Bell-shaped intensity profile whose integral equals $total.
        $x = ($ts - $start) / $duration;            // 0…1
        $shape = sin(M_PI * $x) ** 2;               // integral over [0,1] = 0.5
        $peak = $total / ($duration / 3600.0) / 0.5;
        $rate = $peak * $shape * (0.75 + 0.5 * $this->noise1('rr', $ts / 300));

        return $rate < 0.2 ? 0.0 : $rate;
    }

    /** @return array{0: int, 1: int, 2: float}|null [start ts, duration s, total mm] */
    private function rainEventToday(int $ts): ?array
    {
        $local = (new \DateTimeImmutable('@' . $ts))->setTimezone($this->timezone);
        $dayKey = (int) $local->format('Ymd');
        $month = (int) $local->format('n') - 1;

        if ($this->noise1('rainday', $dayKey) > self::RAIN_DAY_PROBABILITY[$month]) {
            return null;
        }
        $midnight = (new \DateTimeImmutable($local->format('Y-m-d') . ' 00:00:00', $this->timezone))->getTimestamp();
        $startHour = 2 + $this->noise1('rainstart', $dayKey) * 18.0;
        $duration = (int) ((1.0 + $this->noise1('raindur', $dayKey) * 6.0) * 3600);
        // Skewed totals: many light events, occasional heavy autumn storms.
        $total = self::RAIN_EVENT_MM[$month] * (0.15 + 2.2 * $this->noise1('raintotal', $dayKey) ** 2.2);

        return [$midnight + (int) ($startHour * 3600), $duration, round($total, 1)];
    }

    private function cloudCover(int $ts, bool $rainDay): float
    {
        $base = 0.35 + 0.35 * $this->smoothNoise('cloud', $ts / 86400.0 * 1.5);
        if ($rainDay) {
            $base += 0.45;
        }

        return max(0.0, min(1.0, $base));
    }

    /** Smooth interpolation of a monthly table at a fractional day of year. */
    private function seasonal(array $monthly, float $dayOfYear): float
    {
        $position = $dayOfYear / 365.25 * 12.0 - 0.5;
        $i = (int) floor($position);
        $f = $position - $i;
        $a = $monthly[(($i % 12) + 12) % 12];
        $b = $monthly[((($i + 1) % 12) + 12) % 12];
        $f = (1 - cos(M_PI * $f)) / 2;

        return $a + ($b - $a) * $f;
    }

    /** Deterministic pseudo-random value in [0, 1). */
    private function noise1(string $channel, float $x): float
    {
        $h = crc32($channel . ':' . $this->seed . ':' . sprintf('%.4f', $x));

        return ($h & 0x7fffffff) / 2147483648.0;
    }

    /** Smooth value noise in [-1, 1]. */
    private function smoothNoise(string $channel, float $x): float
    {
        $i = floor($x);
        $f = $x - $i;
        $a = $this->noise1($channel, $i) * 2 - 1;
        $b = $this->noise1($channel, $i + 1) * 2 - 1;
        $t = $f * $f * (3 - 2 * $f);

        return $a + ($b - $a) * $t;
    }
}
