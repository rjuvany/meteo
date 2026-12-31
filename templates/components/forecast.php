<?php
/**
 * Three-day forecast from Open-Meteo (kept up to date by dashboard.js).
 * All slots are always rendered so the script can fill or hide them.
 *
 * @var array<string, mixed> $forecast
 * @var \Meteo\Support\Format $fmt
 * @var array<string, mixed> $i18n
 * @var \Closure $t
 */

declare(strict_types=1);

use Meteo\Services\ForecastService;

use function Meteo\Support\e;
use function Meteo\Support\num;

$icon = static fn (string $name, string $attributes = 'class="icon"'): string
    => '<svg ' . $attributes . ' aria-hidden="true"><use href="/assets/icons/sprite.svg#i-' . e($name) . '"></use></svg>';
$source = $forecast['source'];
?>
<section class="forecast" id="forecast" aria-labelledby="forecast-title"<?= $forecast['available'] ? '' : ' hidden' ?>>
    <header class="section-header">
        <h2 id="forecast-title"><?= $icon('calendar-range') ?> <?= e($t('forecast.title')) ?></h2>
        <p class="section-header__meta"><?= e($t('forecast.updated')) ?>
            <time data-forecast-updated datetime="<?= e($forecast['fetched_at']) ?>"><?= e($fmt->dateTime($forecast['fetched_at'])) ?></time></p>
    </header>
    <div class="alert alert--warning" role="status" data-forecast-stale<?= $forecast['stale'] ? '' : ' hidden' ?>>
        <?= $icon('triangle-alert') ?><span><?= e($t('forecast.stale')) ?></span>
    </div>
    <div class="forecast__days">
        <?php for ($i = 0; $i < ForecastService::DAYS; $i++): ?>
        <?php
        $day = $forecast['days'][$i] ?? null;
        $value = static fn (string $key): int|float|null => $day[$key] ?? null;
        ?>
        <article class="card forecast-day" data-forecast-day<?= $day === null ? ' hidden' : '' ?>>
            <h3 class="forecast-day__name"><span data-field="name"><?= e($day ? $fmt->relativeDay($day['date']) : '') ?></span>
                <small data-field="date"><?= e($day ? $fmt->shortDay($day['date']) : '') ?></small></h3>
            <div class="forecast-day__main">
                <?= $icon($day['icon'] ?? 'minus', 'class="forecast-day__icon" data-forecast-icon') ?>
                <p class="forecast-day__condition" data-field="condition"><?= e($t('forecast_condition.' . ($day['condition'] ?? 'unknown'))) ?></p>
                <p class="forecast-day__temp">
                    <span class="visually-hidden"><?= e($t('hero.min')) ?></span>
                    <span class="forecast-day__min"><span data-field="min"><?= e(num($value('temperature_min'), 0)) ?></span>°</span>
                    <span class="visually-hidden"><?= e($t('hero.max')) ?></span>
                    <span class="forecast-day__max"><span data-field="max"><?= e(num($value('temperature_max'), 0)) ?></span>°</span>
                </p>
            </div>
            <dl class="kv">
                <div><dt><?= e($t('forecast.rain_probability')) ?></dt><dd><span data-field="probability"><?= e(num($value('precipitation_probability'), 0)) ?></span> %</dd></div>
                <div><dt><?= e($t('metric.rainfall')) ?></dt><dd><span data-field="rain"><?= e(num($value('precipitation_sum'), 1)) ?></span> mm</dd></div>
                <div><dt><?= e($t('forecast.wind_max')) ?></dt><dd><span data-field="wind"><?= e(num($value('wind_speed_max'), 0)) ?></span> km/h
                    <small data-field="direction"><?= e($i18n['compass'][$value('compass_index') ?? -1] ?? '') ?></small></dd></div>
                <div><dt><?= e($t('forecast.gust_max')) ?></dt><dd><span data-field="gust"><?= e(num($value('wind_gust_max'), 0)) ?></span> km/h</dd></div>
            </dl>
        </article>
        <?php endfor; ?>
    </div>
    <p class="forecast__note"><?= e($t('forecast.note')) ?>
        <a href="<?= e($source['url']) ?>" rel="noopener"><?= e($t('forecast.attribution')) ?></a>
        (<a href="<?= e($source['license_url']) ?>" rel="noopener license"><?= e($source['license']) ?></a>).</p>
</section>
<script type="application/json" id="initial-forecast"><?= json_encode($forecast, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
