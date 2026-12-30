<?php

declare(strict_types=1);

namespace Meteo\Weather;

/**
 * Local astronomical calculations for the station coordinates.
 *
 * - Sunrise, sunset and solar noon: PHP's date_sun_info(), which uses the
 *   standard zenith of 90°50' (refraction plus solar semi-diameter).
 * - Solar elevation: NOAA solar position equations (accuracy ~0.1°).
 * - Moon phase: Meeus, Astronomical Algorithms (2nd ed.), ch. 47 mean
 *   elements and eq. 48.4 for the phase angle (accuracy: a few hours on
 *   phase instants; illuminated fraction within ~1 %).
 */
final class Astronomy
{
    public const float SYNODIC_MONTH = 29.530588853;

    public function __construct(
        private readonly float $latitude,
        private readonly float $longitude,
        private readonly \DateTimeZone $timezone,
    ) {
    }

    /**
     * @return array{sunrise: ?\DateTimeImmutable, sunset: ?\DateTimeImmutable, solar_noon: ?\DateTimeImmutable,
     *               day_length_seconds: ?int, polar: ?string}
     */
    public function sun(\DateTimeImmutable $date): array
    {
        $noon = new \DateTimeImmutable($date->setTimezone($this->timezone)->format('Y-m-d') . ' 12:00:00', $this->timezone);
        $info = date_sun_info($noon->getTimestamp(), $this->latitude, $this->longitude);

        $toDate = fn (mixed $ts): ?\DateTimeImmutable => is_int($ts)
            ? (new \DateTimeImmutable('@' . $ts))->setTimezone($this->timezone)
            : null;

        $sunrise = $toDate($info['sunrise'] ?? null);
        $sunset = $toDate($info['sunset'] ?? null);
        $polar = null;
        if ($sunrise === null || $sunset === null) {
            // true = sun always up, false = always down
            $polar = ($info['sunrise'] ?? null) === true ? 'midnight_sun' : 'polar_night';
        }

        return [
            'sunrise' => $sunrise,
            'sunset' => $sunset,
            'solar_noon' => $toDate($info['transit'] ?? null),
            'day_length_seconds' => $sunrise && $sunset ? $sunset->getTimestamp() - $sunrise->getTimestamp() : null,
            'polar' => $polar,
        ];
    }

    /** Solar elevation angle in degrees above the horizon (no refraction). */
    public function solarElevation(\DateTimeImmutable $at): float
    {
        $jd = self::julianDay($at);
        $t = ($jd - 2451545.0) / 36525.0;

        $l0 = fmod(280.46646 + $t * (36000.76983 + 0.0003032 * $t), 360.0);
        $m = 357.52911 + $t * (35999.05029 - 0.0001537 * $t);
        $e = 0.016708634 - $t * (0.000042037 + 0.0000001267 * $t);
        $mRad = deg2rad($m);
        $c = sin($mRad) * (1.914602 - $t * (0.004817 + 0.000014 * $t))
            + sin(2 * $mRad) * (0.019993 - 0.000101 * $t)
            + sin(3 * $mRad) * 0.000289;
        $trueLong = $l0 + $c;
        $omega = 125.04 - 1934.136 * $t;
        $lambda = $trueLong - 0.00569 - 0.00478 * sin(deg2rad($omega));
        $eps0 = 23.0 + (26.0 + ((21.448 - $t * (46.815 + $t * (0.00059 - $t * 0.001813)))) / 60.0) / 60.0;
        $eps = $eps0 + 0.00256 * cos(deg2rad($omega));
        $decl = asin(sin(deg2rad($eps)) * sin(deg2rad($lambda)));

        $y = tan(deg2rad($eps / 2)) ** 2;
        $l0Rad = deg2rad($l0);
        $eqTime = 4.0 * rad2deg(
            $y * sin(2 * $l0Rad) - 2 * $e * sin($mRad) + 4 * $e * $y * sin($mRad) * cos(2 * $l0Rad)
            - 0.5 * $y * $y * sin(4 * $l0Rad) - 1.25 * $e * $e * sin(2 * $mRad)
        ); // minutes

        $utc = $at->setTimezone(new \DateTimeZone('UTC'));
        $minutes = (int) $utc->format('G') * 60 + (int) $utc->format('i') + (int) $utc->format('s') / 60.0;
        $trueSolarTime = fmod($minutes + $eqTime + 4.0 * $this->longitude + 1440.0, 1440.0);
        $hourAngle = $trueSolarTime / 4.0 - 180.0;

        $latRad = deg2rad($this->latitude);
        $cosZenith = sin($latRad) * sin($decl) + cos($latRad) * cos($decl) * cos(deg2rad($hourAngle));
        $cosZenith = max(-1.0, min(1.0, $cosZenith));

        return 90.0 - rad2deg(acos($cosZenith));
    }

    /**
     * @return array{phase: float, illumination: float, age_days: float, name: string, waxing: bool}
     *         phase: 0 = new, 0.25 = first quarter, 0.5 = full, 0.75 = last quarter
     */
    public static function moon(\DateTimeImmutable $at): array
    {
        $t = (self::julianDay($at) - 2451545.0) / 36525.0;

        $d = self::normalize(297.8501921 + 445267.1114034 * $t - 0.0018819 * $t * $t);
        $m = self::normalize(357.5291092 + 35999.0502909 * $t - 0.0001536 * $t * $t);
        $mp = self::normalize(134.9633964 + 477198.8675055 * $t + 0.0087414 * $t * $t);

        $i = 180.0 - $d
            - 6.289 * sin(deg2rad($mp))
            + 2.100 * sin(deg2rad($m))
            - 1.274 * sin(deg2rad(2 * $d - $mp))
            - 0.658 * sin(deg2rad(2 * $d))
            - 0.214 * sin(deg2rad(2 * $mp))
            - 0.110 * sin(deg2rad($d));
        $i = self::normalize($i);

        $illumination = (1.0 + cos(deg2rad($i))) / 2.0;
        // Elongation (0…360) grows from new moon; 180 − i gives it in the
        // same orientation, so phase is elongation / 360.
        $phase = self::normalize(180.0 - $i) / 360.0;
        $waxing = $phase < 0.5;

        $names = ['new_moon', 'waxing_crescent', 'first_quarter', 'waxing_gibbous', 'full_moon', 'waning_gibbous', 'last_quarter', 'waning_crescent'];
        $index = (int) floor(($phase * 8.0) + 0.5) % 8;

        return [
            'phase' => round($phase, 4),
            'illumination' => round($illumination, 4),
            'age_days' => round($phase * self::SYNODIC_MONTH, 2),
            'name' => $names[$index],
            'waxing' => $waxing,
        ];
    }

    public static function julianDay(\DateTimeImmutable $at): float
    {
        return $at->getTimestamp() / 86400.0 + 2440587.5;
    }

    private static function normalize(float $degrees): float
    {
        return fmod(fmod($degrees, 360.0) + 360.0, 360.0);
    }
}
