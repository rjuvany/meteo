<?php
/**
 * Live weather dashboard (server-rendered; dashboard.js keeps it updated).
 *
 * @var \Meteo\Http\View $view
 * @var string $page
 * @var \Meteo\Support\Config $config
 * @var \Meteo\Support\Format $fmt
 * @var array<string, mixed> $current
 * @var array<string, list<float|null>> $sparklines
 * @var list<array<string, mixed>> $sensors
 * @var array<string, mixed>|null $forecast
 * @var string|null $error
 * @var array<string, mixed> $i18n
 * @var \Closure $t
 */

declare(strict_types=1);

use Meteo\Support\Sparkline;

use function Meteo\Support\e;
use function Meteo\Support\num;

$get = static function (string $path) use ($current): mixed {
    $node = $current;
    foreach (explode('.', $path) as $key) {
        if (!is_array($node) || !array_key_exists($key, $node)) {
            return null;
        }
        $node = $node[$key];
    }

    return $node;
};
$val = static fn (string $column): ?float => $get('values.' . $column);
$has = static fn (string ...$columns): bool => array_filter($columns, static fn (string $c): bool => $val($c) !== null) !== [];
$icon = static fn (string $name, string $class = 'icon'): string
    => '<svg class="' . e($class) . '" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-' . e($name) . '"></use></svg>';
$trendIcon = static fn (?string $trend): string => match ($trend) {
    'rising' => 'trending-up',
    'falling' => 'trending-down',
    default => 'minus',
};
$enum = static fn (string $group, mixed $key): string => ($key === null || $key === '') ? '—' : (string) ($i18n[$group][$key] ?? $key);
$spark = static function (string $metric, string $class) use ($sparklines): string {
    $p = Sparkline::paths($sparklines[$metric] ?? []);
    if ($p['line'] === '') {
        return '<svg class="sparkline ' . e($class) . '" viewBox="0 0 120 32" preserveAspectRatio="none" data-sparkline="' . e($metric) . '" aria-hidden="true"><path class="sparkline__area" d=""/><path class="sparkline__line" d=""/></svg>';
    }

    return '<svg class="sparkline ' . e($class) . '" viewBox="0 0 120 32" preserveAspectRatio="none" data-sparkline="' . e($metric) . '" aria-hidden="true">'
        . '<path class="sparkline__area" d="' . e($p['area']) . '"/><path class="sparkline__line" d="' . e($p['line']) . '"/></svg>';
};

$condition = $current['condition'] ?? null;
$conditionCode = $condition['code'] ?? null;
$isDay = (bool) ($condition['is_day'] ?? ($current['astronomy']['is_day'] ?? true));
$conditionIcon = match ($conditionCode) {
    'clear' => $isDay ? 'sun' : 'moon',
    'partly_cloudy' => $isDay ? 'cloud-sun' : 'cloud-moon',
    'cloudy' => 'cloud',
    'rain' => match ($condition['rain_intensity'] ?? null) {
        'light' => 'cloud-drizzle',
        'heavy', 'very_heavy', 'torrential' => 'cloud-rain-wind',
        default => 'cloud-rain',
    },
    'mist' => 'cloud-fog',
    'night' => 'moon-star',
    default => $isDay ? 'sun-dim' : 'moon-star',
};
$sky = match (true) {
    $conditionCode === 'rain' => 'rain',
    in_array($conditionCode, ['cloudy', 'mist'], true) => $isDay ? 'cloudy' : 'night',
    !$isDay => 'night',
    default => 'day',
};

$status = $current['status'] ?? 'no_data';
$tempTrend = $get('trends.temperature.trend');
$pressureTrend = $get('trends.pressure.trend');
$windDir = $val('wind_direction');
$compassIndex = $get('wind.compass_index');
$beaufort = $get('wind.beaufort');
$uv = $val('uv_index');
$uvMarker = $uv === null ? 0 : min(100, max(0, $uv / 12 * 100));
$moon = $current['astronomy']['moon'] ?? null;
$derived = $current['derived'] ?? [];
$calcBadge = static fn (string $column): string => in_array($column, $derived, true)
    ? ' <span class="tag" title="' . e($t('label.calculated')) . '">' . e($t('label.calculated')) . '</span>'
    : '';

$sensorGroups = [];
foreach ($sensors as $row) {
    $sensorGroups[(string) $row['sensor_type']][(string) $row['sensor_key']][] = $row;
}

ob_start();
?>
<div class="dashboard" data-sky="<?= e($sky) ?>" id="dashboard">

<?php if ($error !== null): ?>
    <div class="alert alert--error" role="alert"><?= $icon('circle-alert') ?><span><?= e($t('status.db_error')) ?></span></div>
<?php endif; ?>

    <div class="alert alert--warning" id="stale-alert" role="status"<?= ($current['stale'] ?? true) && $current['measured_at'] !== null ? '' : ' hidden' ?>>
        <?= $icon('triangle-alert') ?>
        <span><?= e($t('status.stale_warning', ['minutes' => (int) round($config->int('weather.stale_threshold') / 60)])) ?></span>
    </div>
    <div class="alert alert--warning" id="connection-alert" role="status" hidden>
        <?= $icon('wifi-off') ?><span><?= e($t('status.connection_error')) ?></span>
    </div>

<?php if (($current['measured_at'] ?? null) === null && $error === null): ?>
    <section class="card empty-state">
        <?= $icon('cloud', 'icon icon--xl') ?>
        <h1><?= e($t('status.no_data_title')) ?></h1>
        <p><?= e($t('status.no_data_text')) ?></p>
    </section>
<?php else: ?>

    <!-- Hero -->
    <section class="hero card" aria-labelledby="hero-title">
        <h1 id="hero-title" class="visually-hidden"><?= e($t('metric.outdoor_temperature')) ?></h1>
        <div class="hero__main">
            <div class="hero__temp" data-stale-target>
                <span class="hero__value" data-bind="values.outdoor_temperature" data-format="num:1"><?= e(num($val('outdoor_temperature'), 1)) ?></span><span class="hero__unit">°C</span>
            </div>
            <div class="hero__condition">
                <svg class="hero__icon" aria-hidden="true" data-condition-icon><use href="/assets/icons/sprite.svg#i-<?= e($conditionIcon) ?>"></use></svg>
                <div>
                    <p class="hero__description">
                        <span data-bind="condition" data-format="condition"><?php
                            $label = $conditionCode === 'rain'
                                ? $enum('rain_intensity', $condition['rain_intensity'] ?? 'moderate')
                                : $enum('condition', $conditionCode);
                            echo e($label);
                        ?></span><?php if ($condition['windy'] ?? false): ?> · <span><?= e($t('condition.windy')) ?></span><?php endif; ?>
                    </p>
                    <p class="hero__estimate" data-show-if="condition.estimated"<?= ($condition['estimated'] ?? false) ? '' : ' hidden' ?> title="<?= e($t('hero.estimated_note')) ?>">
                        <?= $icon('info', 'icon icon--xs') ?> <?= e($t('hero.estimated')) ?>
                    </p>
                </div>
            </div>
        </div>

        <dl class="hero__facts">
            <div class="fact">
                <dt><?= e($t('hero.feels_like')) ?></dt>
                <dd><span data-bind="values.feels_like" data-format="num:1"><?= e(num($val('feels_like'), 1)) ?></span> °C</dd>
            </div>
            <div class="fact">
                <dt><?= $icon('arrow-down', 'icon icon--xs') ?> <?= e($t('hero.min')) ?></dt>
                <dd><span data-bind="today.temperature_min" data-format="num:1"><?= e(num($get('today.temperature_min'), 1)) ?></span> °C
                    <small data-bind="today.temperature_min_at" data-format="time"><?= e($fmt->time($get('today.temperature_min_at'))) ?></small></dd>
            </div>
            <div class="fact">
                <dt><?= $icon('arrow-up', 'icon icon--xs') ?> <?= e($t('hero.max')) ?></dt>
                <dd><span data-bind="today.temperature_max" data-format="num:1"><?= e(num($get('today.temperature_max'), 1)) ?></span> °C
                    <small data-bind="today.temperature_max_at" data-format="time"><?= e($fmt->time($get('today.temperature_max_at'))) ?></small></dd>
            </div>
            <div class="fact">
                <dt><?= e($t('hero.trend')) ?></dt>
                <dd class="trend" data-trend="<?= e($tempTrend ?? 'unknown') ?>" data-trend-bind="trends.temperature.trend">
                    <svg class="icon" aria-hidden="true" data-trend-icon><use href="/assets/icons/sprite.svg#i-<?= e($trendIcon($tempTrend)) ?>"></use></svg>
                    <span data-bind="trends.temperature.delta_1h" data-format="signed:1"><?= e($fmt->signed($get('trends.temperature.delta_1h'))) ?></span> °C/h
                </dd>
            </div>
            <div class="fact">
                <dt><?= e($t('hero.humidity')) ?></dt>
                <dd><span data-bind="values.outdoor_humidity" data-format="num:0"><?= e(num($val('outdoor_humidity'), 0)) ?></span> %</dd>
            </div>
        </dl>
    </section>

<?php if ($forecast !== null): ?>
    <!-- Forecast (third party, not measurements) -->
    <?= $view->partial('components/forecast', ['forecast' => $forecast]) ?>
<?php endif; ?>

    <!-- Measurement cards -->
    <div class="cards">

        <!-- Temperature -->
        <section class="card metric-card" aria-labelledby="card-temp">
            <header class="card__header">
                <h2 id="card-temp"><?= $icon('thermometer') ?> <?= e($t('card.temperature')) ?></h2>
            </header>
            <dl class="kv">
                <div><dt><?= e($t('label.outdoor')) ?></dt><dd><span data-bind="values.outdoor_temperature" data-format="num:1"><?= e(num($val('outdoor_temperature'), 1)) ?></span> °C</dd></div>
                <div data-requires="values.indoor_temperature"<?= $has('indoor_temperature') ? '' : ' hidden' ?>><dt><?= e($t('label.indoor')) ?></dt><dd><span data-bind="values.indoor_temperature" data-format="num:1"><?= e(num($val('indoor_temperature'), 1)) ?></span> °C</dd></div>
                <div><dt><?= e($t('metric.feels_like')) ?><?= $calcBadge('feels_like') ?></dt><dd><span data-bind="values.feels_like" data-format="num:1"><?= e(num($val('feels_like'), 1)) ?></span> °C</dd></div>
                <div><dt><?= e($t('metric.dew_point')) ?><?= $calcBadge('dew_point') ?></dt><dd><span data-bind="values.dew_point" data-format="num:1"><?= e(num($val('dew_point'), 1)) ?></span> °C</dd></div>
                <div><dt><?= e($t('metric.wind_chill')) ?></dt><dd><span data-bind="values.wind_chill" data-format="num:1" data-missing="<?= e($t('label.not_applicable')) ?>"><?= e(num($val('wind_chill'), 1, $t('label.not_applicable'))) ?></span><span data-unit-for="values.wind_chill"<?= $val('wind_chill') === null ? ' hidden' : '' ?>> °C</span></dd></div>
                <div><dt><?= e($t('metric.heat_index')) ?></dt><dd><span data-bind="values.heat_index" data-format="num:1" data-missing="<?= e($t('label.not_applicable')) ?>"><?= e(num($val('heat_index'), 1, $t('label.not_applicable'))) ?></span><span data-unit-for="values.heat_index"<?= $val('heat_index') === null ? ' hidden' : '' ?>> °C</span></dd></div>
                <div><dt><?= e($t('label.today_range')) ?></dt><dd><span data-bind="today.temperature_min" data-format="num:1"><?= e(num($get('today.temperature_min'), 1)) ?></span> / <span data-bind="today.temperature_max" data-format="num:1"><?= e(num($get('today.temperature_max'), 1)) ?></span> °C</dd></div>
            </dl>
            <figure class="spark-figure">
                <?= $spark('outdoor_temperature', 'sparkline--temp') ?>
                <figcaption><?= e($t('card.last_24h')) ?></figcaption>
            </figure>
        </section>

        <!-- Humidity -->
        <section class="card metric-card" aria-labelledby="card-hum">
            <header class="card__header">
                <h2 id="card-hum"><?= $icon('droplets') ?> <?= e($t('card.humidity')) ?></h2>
            </header>
            <p class="big-value"><span data-bind="values.outdoor_humidity" data-format="num:0"><?= e(num($val('outdoor_humidity'), 0)) ?></span><span class="unit">%</span></p>
            <dl class="kv">
                <div data-requires="values.indoor_humidity"<?= $has('indoor_humidity') ? '' : ' hidden' ?>><dt><?= e($t('label.indoor')) ?></dt><dd><span data-bind="values.indoor_humidity" data-format="num:0"><?= e(num($val('indoor_humidity'), 0)) ?></span> %</dd></div>
                <div><dt><?= e($t('label.today_range')) ?></dt><dd><span data-bind="today.humidity_min" data-format="num:0"><?= e(num($get('today.humidity_min'), 0)) ?></span> / <span data-bind="today.humidity_max" data-format="num:0"><?= e(num($get('today.humidity_max'), 0)) ?></span> %</dd></div>
            </dl>
            <figure class="spark-figure">
                <?= $spark('outdoor_humidity', 'sparkline--hum') ?>
                <figcaption><?= e($t('card.last_24h')) ?></figcaption>
            </figure>
        </section>

        <!-- Pressure -->
        <section class="card metric-card" aria-labelledby="card-press">
            <header class="card__header">
                <h2 id="card-press"><?= $icon('gauge') ?> <?= e($t('card.pressure')) ?></h2>
            </header>
            <p class="big-value"><span data-bind="values.pressure_relative" data-format="num:1"><?= e(num($val('pressure_relative'), 1)) ?></span><span class="unit">hPa</span></p>
            <dl class="kv">
                <div data-requires="values.pressure_absolute"<?= $has('pressure_absolute') ? '' : ' hidden' ?>><dt><?= e($t('label.absolute')) ?></dt><dd><span data-bind="values.pressure_absolute" data-format="num:1"><?= e(num($val('pressure_absolute'), 1)) ?></span> hPa</dd></div>
                <div>
                    <dt><?= e($t('label.trend_3h')) ?></dt>
                    <dd class="trend" data-trend="<?= e($pressureTrend ?? 'unknown') ?>" data-trend-bind="trends.pressure.trend">
                        <svg class="icon" aria-hidden="true" data-trend-icon><use href="/assets/icons/sprite.svg#i-<?= e($trendIcon($pressureTrend)) ?>"></use></svg>
                        <span data-bind="trends.pressure" data-format="pressureTrend"><?php
                            $rate = $get('trends.pressure.rate');
                            echo e($pressureTrend === null ? $t('trend.unknown') : trim($t('trend.' . $pressureTrend) . ' ' . ($pressureTrend !== 'steady' ? $enum('pressure_rate', $rate) : '')));
                        ?></span>
                        (<span data-bind="trends.pressure.delta_3h" data-format="signed:1"><?= e($fmt->signed($get('trends.pressure.delta_3h'))) ?></span> hPa)
                    </dd>
                </div>
                <div><dt><?= e($t('label.today_range')) ?></dt><dd><span data-bind="today.pressure_min" data-format="num:1"><?= e(num($get('today.pressure_min'), 1)) ?></span> / <span data-bind="today.pressure_max" data-format="num:1"><?= e(num($get('today.pressure_max'), 1)) ?></span> hPa</dd></div>
            </dl>
            <figure class="spark-figure">
                <?= $spark('pressure_relative', 'sparkline--press') ?>
                <figcaption><?= e($t('card.last_24h')) ?></figcaption>
            </figure>
        </section>

        <!-- Wind -->
        <section class="card metric-card card--wind" aria-labelledby="card-wind">
            <header class="card__header">
                <h2 id="card-wind"><?= $icon('wind') ?> <?= e($t('card.wind')) ?></h2>
            </header>
            <div class="wind">
                <svg class="compass" viewBox="0 0 100 100" role="img" aria-labelledby="compass-label">
                    <title id="compass-label"><?= e($t('label.direction')) ?></title>
                    <circle cx="50" cy="50" r="46" class="compass__ring"/>
                    <?php for ($i = 0; $i < 72; $i++): $a = deg2rad($i * 5); $r1 = $i % 18 === 0 ? 38 : ($i % 2 === 0 ? 41 : 43); ?>
                    <line x1="<?= round(50 + sin($a) * $r1, 2) ?>" y1="<?= round(50 - cos($a) * $r1, 2) ?>" x2="<?= round(50 + sin($a) * 45, 2) ?>" y2="<?= round(50 - cos($a) * 45, 2) ?>" class="compass__tick<?= $i % 18 === 0 ? ' compass__tick--major' : '' ?>"/>
                    <?php endfor; ?>
                    <?php foreach (['N' => [50, 25], 'E' => [76, 52.5], 'S' => [50, 80], 'O' => [24, 52.5]] as $label => [$x, $y]): ?>
                    <text x="<?= $x ?>" y="<?= $y ?>" class="compass__label"><?= e($label) ?></text>
                    <?php endforeach; ?>
                    <g class="compass__needle" data-compass-needle transform="rotate(<?= e((string) ($windDir ?? 0)) ?> 50 50)"<?= $windDir === null ? ' hidden' : '' ?>>
                        <path d="M50 12 L56 50 L50 46 L44 50 Z" class="compass__arrow"/>
                        <path d="M50 88 L54 54 L50 57 L46 54 Z" class="compass__tail"/>
                    </g>
                    <circle cx="50" cy="50" r="4" class="compass__hub"/>
                </svg>
                <div class="wind__values">
                    <p class="big-value"><span data-bind="values.wind_speed" data-format="num:1"><?= e(num($val('wind_speed'), 1)) ?></span><span class="unit">km/h</span></p>
                    <p class="wind__dir">
                        <span data-bind="wind.compass_index" data-format="compass"><?= e($compassIndex === null ? '—' : ($i18n['compass'][$compassIndex] ?? '—')) ?></span>
                        · <span data-bind="values.wind_direction" data-format="num:0"><?= e(num($windDir, 0)) ?></span>°
                    </p>
                    <p class="wind__bft"><span data-bind="wind.beaufort" data-format="beaufort"><?= e($beaufort === null ? '—' : 'F' . $beaufort . ' · ' . ($i18n['beaufort'][$beaufort] ?? '')) ?></span></p>
                </div>
            </div>
            <dl class="kv">
                <div><dt><?= e($t('label.gust')) ?></dt><dd><span data-bind="values.wind_gust" data-format="num:1"><?= e(num($val('wind_gust'), 1)) ?></span> km/h</dd></div>
                <div><dt><?= e($t('label.max_gust_today')) ?></dt><dd><span data-bind="today.wind_gust_max" data-format="num:1"><?= e(num($get('today.wind_gust_max'), 1)) ?></span> km/h <small data-bind="today.wind_gust_max_at" data-format="time"><?= e($fmt->time($get('today.wind_gust_max_at'))) ?></small></dd></div>
            </dl>
            <figure class="spark-figure">
                <?= $spark('wind_speed', 'sparkline--wind') ?>
                <figcaption><?= e($t('card.last_24h')) ?></figcaption>
            </figure>
        </section>

        <!-- Rain -->
        <section class="card metric-card" aria-labelledby="card-rain">
            <header class="card__header">
                <h2 id="card-rain"><?= $icon('umbrella') ?> <?= e($t('card.rain')) ?></h2>
                <span class="chip chip--rain" data-bind="rain.intensity" data-format="enum:rain_intensity" data-intensity="<?= e($get('rain.intensity') ?? 'none') ?>"><?= e($enum('rain_intensity', $get('rain.intensity'))) ?></span>
            </header>
            <p class="big-value"><span data-bind="rain.today" data-format="num:1"><?= e(num($get('rain.today'), 1)) ?></span><span class="unit">mm <?= e(mb_strtolower($t('label.today'))) ?></span></p>
            <dl class="kv kv--2col">
                <div><dt><?= e($t('label.rate')) ?></dt><dd><span data-bind="values.rainfall_rate" data-format="num:1"><?= e(num($val('rainfall_rate'), 1)) ?></span> mm/h</dd></div>
                <div><dt><?= e($t('label.last_hour')) ?></dt><dd><span data-bind="rain.last_hour" data-format="num:1"><?= e(num($get('rain.last_hour'), 1)) ?></span> mm</dd></div>
                <div><dt><?= e($t('label.last_24h')) ?></dt><dd><span data-bind="rain.last_24h" data-format="num:1"><?= e(num($get('rain.last_24h'), 1)) ?></span> mm</dd></div>
                <div><dt><?= e($t('label.week')) ?></dt><dd><span data-bind="rain.week" data-format="num:1"><?= e(num($get('rain.week'), 1)) ?></span> mm</dd></div>
                <div><dt><?= e($t('label.month')) ?></dt><dd><span data-bind="rain.month" data-format="num:1"><?= e(num($get('rain.month'), 1)) ?></span> mm</dd></div>
                <div><dt><?= e($t('label.year')) ?></dt><dd><span data-bind="rain.year" data-format="num:1"><?= e(num($get('rain.year'), 1)) ?></span> mm</dd></div>
            </dl>
            <p class="card__note"><?= $icon('clock', 'icon icon--xs') ?> <?= e($t('label.last_rain')) ?>:
                <time data-bind="rain.last_rain_at" data-format="datetime" data-missing="<?= e($t('label.never')) ?>"><?= e($get('rain.last_rain_at') ? $fmt->dateTime($get('rain.last_rain_at')) : $t('label.never')) ?></time></p>
        </section>

        <!-- Solar radiation -->
        <section class="card metric-card" aria-labelledby="card-solar" data-requires="values.solar_radiation"<?= $has('solar_radiation') ? '' : ' hidden' ?>>
            <header class="card__header">
                <h2 id="card-solar"><?= $icon('sun') ?> <?= e($t('card.solar')) ?></h2>
            </header>
            <p class="big-value"><span data-bind="values.solar_radiation" data-format="num:0"><?= e(num($val('solar_radiation'), 0)) ?></span><span class="unit">W/m²</span></p>
            <dl class="kv">
                <div><dt><?= e($t('label.max_today')) ?></dt><dd><span data-bind="today.solar_radiation_max" data-format="num:0"><?= e(num($get('today.solar_radiation_max'), 0)) ?></span> W/m²</dd></div>
            </dl>
            <figure class="spark-figure">
                <?= $spark('solar_radiation', 'sparkline--solar') ?>
                <figcaption><?= e($t('card.last_24h')) ?></figcaption>
            </figure>
        </section>

        <!-- UV index -->
        <section class="card metric-card" aria-labelledby="card-uv" data-requires="values.uv_index"<?= $has('uv_index') ? '' : ' hidden' ?>>
            <header class="card__header">
                <h2 id="card-uv"><?= $icon('sun-dim') ?> <?= e($t('card.uv')) ?></h2>
                <span class="chip chip--uv" data-bind="uv.risk" data-format="enum:uv_risk" data-risk="<?= e($get('uv.risk') ?? '') ?>"><?= e($enum('uv_risk', $get('uv.risk'))) ?></span>
            </header>
            <p class="big-value"><span data-bind="values.uv_index" data-format="num:1"><?= e(num($uv, 1)) ?></span></p>
            <svg class="uv-scale" viewBox="0 0 100 14" preserveAspectRatio="none" role="img" aria-label="<?= e($t('card.uv')) ?>">
                <rect x="0" y="4" width="18" height="6" class="uv-scale__band uv-low"/>
                <rect x="18" y="4" width="25" height="6" class="uv-scale__band uv-moderate"/>
                <rect x="43" y="4" width="17" height="6" class="uv-scale__band uv-high"/>
                <rect x="60" y="4" width="25" height="6" class="uv-scale__band uv-very-high"/>
                <rect x="85" y="4" width="15" height="6" class="uv-scale__band uv-extreme"/>
                <rect x="<?= e((string) round($uvMarker - 0.8, 2)) ?>" y="0" width="1.6" height="14" class="uv-scale__marker" data-uv-marker/>
            </svg>
            <div class="uv-scale__labels" aria-hidden="true"><span>0</span><span>3</span><span>6</span><span>8</span><span>11+</span></div>
            <dl class="kv">
                <div><dt><?= e($t('label.max_today')) ?></dt><dd><span data-bind="today.uv_index_max" data-format="num:1"><?= e(num($get('today.uv_index_max'), 1)) ?></span></dd></div>
            </dl>
        </section>

        <!-- Air quality -->
        <section class="card metric-card" aria-labelledby="card-air" data-requires="values.pm25,values.pm10,values.co2,values.pm1"<?= $has('pm25', 'pm10', 'co2', 'pm1') ? '' : ' hidden' ?>>
            <header class="card__header">
                <h2 id="card-air"><?= $icon('leaf') ?> <?= e($t('card.air')) ?></h2>
                <span class="chip chip--air" data-bind="air.pm25" data-format="enum:air_band" data-band="<?= e($get('air.pm25') ?? '') ?>"><?= e($enum('air_band', $get('air.pm25'))) ?></span>
            </header>
            <dl class="kv kv--2col">
                <div data-requires="values.pm1"<?= $has('pm1') ? '' : ' hidden' ?>><dt><?= e($t('metric.pm1')) ?></dt><dd><span data-bind="values.pm1" data-format="num:1"><?= e(num($val('pm1'), 1)) ?></span> µg/m³</dd></div>
                <div data-requires="values.pm25"<?= $has('pm25') ? '' : ' hidden' ?>><dt><?= e($t('metric.pm25')) ?></dt><dd><span data-bind="values.pm25" data-format="num:1"><?= e(num($val('pm25'), 1)) ?></span> µg/m³</dd></div>
                <div data-requires="values.pm10"<?= $has('pm10') ? '' : ' hidden' ?>><dt><?= e($t('metric.pm10')) ?></dt><dd><span data-bind="values.pm10" data-format="num:1"><?= e(num($val('pm10'), 1)) ?></span> µg/m³ <small data-bind="air.pm10" data-format="enum:air_band"><?= e($enum('air_band', $get('air.pm10'))) ?></small></dd></div>
                <div data-requires="values.co2"<?= $has('co2') ? '' : ' hidden' ?>><dt><?= e($t('metric.co2')) ?></dt><dd><span data-bind="values.co2" data-format="num:0"><?= e(num($val('co2'), 0)) ?></span> ppm <small data-bind="air.co2" data-format="enum:co2_band"><?= e($enum('co2_band', $get('air.co2'))) ?></small></dd></div>
            </dl>
        </section>

        <!-- Astronomy -->
        <section class="card metric-card" aria-labelledby="card-astro">
            <header class="card__header">
                <h2 id="card-astro"><?= $icon('sunrise') ?> <?= e($t('card.astronomy')) ?></h2>
            </header>
            <dl class="kv kv--2col">
                <div><dt><?= $icon('sunrise', 'icon icon--xs') ?> <?= e($t('label.sunrise')) ?></dt><dd data-bind="astronomy.sunrise" data-format="time"><?= e($fmt->time($get('astronomy.sunrise'))) ?></dd></div>
                <div><dt><?= $icon('sunset', 'icon icon--xs') ?> <?= e($t('label.sunset')) ?></dt><dd data-bind="astronomy.sunset" data-format="time"><?= e($fmt->time($get('astronomy.sunset'))) ?></dd></div>
                <div><dt><?= e($t('label.day_length')) ?></dt><dd data-bind="astronomy.day_length_seconds" data-format="duration"><?= e($fmt->duration($get('astronomy.day_length_seconds'))) ?></dd></div>
                <div><dt><?= e($t('label.solar_noon')) ?></dt><dd data-bind="astronomy.solar_noon" data-format="time"><?= e($fmt->time($get('astronomy.solar_noon'))) ?></dd></div>
            </dl>
            <div class="moon">
                <svg class="moon__disc" viewBox="0 0 100 100" aria-hidden="true">
                    <circle cx="50" cy="50" r="40" class="moon__dark"/>
                    <path class="moon__lit" data-moon-path d="<?= e(\Meteo\Support\MoonShape::path((float) ($moon['phase'] ?? 0))) ?>"/>
                    <circle cx="50" cy="50" r="40" class="moon__outline"/>
                </svg>
                <div>
                    <p class="moon__name" data-bind="astronomy.moon.name" data-format="enum:moon"><?= e($enum('moon', $moon['name'] ?? null)) ?></p>
                    <p class="moon__illum"><?= e($t('label.illumination')) ?>: <span data-bind="astronomy.moon.illumination" data-format="percent"><?= e(num(isset($moon['illumination']) ? $moon['illumination'] * 100 : null, 0)) ?></span> %</p>
                </div>
            </div>
        </section>

        <?php if ($sensorGroups !== []): ?>
        <!-- Additional sensors -->
        <section class="card metric-card card--wide" aria-labelledby="card-sensors">
            <header class="card__header">
                <h2 id="card-sensors"><?= $icon('layers') ?> <?= e($t('card.sensors')) ?></h2>
            </header>
            <div class="sensor-groups">
                <?php foreach ($sensorGroups as $type => $byKey): if ($type === 'station') { continue; } ?>
                <div class="sensor-group">
                    <h3><?= e($enum('sensor_type', $type)) ?></h3>
                    <ul class="sensor-list">
                        <?php foreach ($byKey as $key => $readings): ?>
                        <li class="sensor">
                            <span class="sensor__name"><?php
                                $first = $readings[0];
                                if ($type === 'battery') {
                                    echo e(str_replace(['battery.', '_'], ['', ' '], $key));
                                } else {
                                    echo e($first['channel'] !== null ? $t('label.channel', ['n' => (int) $first['channel']]) : $key);
                                }
                            ?></span>
                            <span class="sensor__values">
                            <?php foreach ($readings as $reading):
                                $value = $reading['value'] === null ? null : (float) $reading['value'];
                                $unit = (string) $reading['unit'];
                                if ($type === 'battery') {
                                    $text = $unit === 'V' ? num($value, 2) . ' V' : ($value === null ? '—' : ((float) $value === 0.0 ? $t('label.battery_ok') : ($value <= 1.0 ? $t('label.battery_low') : num($value, 0))));
                                } else {
                                    $text = num($value, $unit === '°C' ? 1 : 0) . ($unit !== '' ? ' ' . $unit : '');
                                }
                            ?>
                                <span class="sensor__value" title="<?= e($enum('sensor_metric', $reading['metric'])) ?>"><?= e($text) ?></span>
                            <?php endforeach; ?>
                            </span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>

    <!-- Charts -->
    <section class="charts" aria-labelledby="charts-title">
        <div class="section-header">
            <h2 id="charts-title"><?= $icon('chart-line') ?> <?= e($t('charts.title')) ?></h2>
            <div class="segmented" role="radiogroup" aria-label="<?= e($t('charts.range_label')) ?>" id="chart-range">
                <?php foreach (['1h', '6h', '12h', '24h', '48h', '7d'] as $r): ?>
                <button type="button" role="radio" class="segmented__item" data-range="<?= e($r) ?>" aria-checked="<?= $r === '24h' ? 'true' : 'false' ?>"<?= $r === '24h' ? '' : ' tabindex="-1"' ?>><?= e($i18n['range']['short'][$r]) ?></button>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="chart-grid">
            <?php foreach ([
                'temp_humidity' => 'charts.temp_humidity',
                'pressure' => 'charts.pressure',
                'wind' => 'charts.wind',
                'rain' => 'charts.rain',
                'solar_uv' => 'charts.solar_uv',
            ] as $id => $label): ?>
            <figure class="card chart-card">
                <figcaption class="chart-card__title"><?= e($t($label)) ?></figcaption>
                <div class="chart" data-chart="<?= e($id) ?>" role="img" aria-label="<?= e($t($label)) ?>">
                    <p class="chart__placeholder"><?= e($t('charts.loading')) ?></p>
                </div>
            </figure>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
</div>
<script type="application/json" id="initial-data"><?= json_encode($current, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<?php
$content = (string) ob_get_clean();

echo $view->render('layouts/app', [
    'page' => $page,
    'title' => $config->string('station.name') . ' — ' . $t('app.nav_live'),
    'content' => $content,
    'current' => $current,
    'bodyClass' => 'sky--' . $sky,
    'scripts' => ['dashboard.js'],
]);
