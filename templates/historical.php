<?php
/**
 * Historical analysis page. Server-rendered shell; historical.js loads
 * data and charts lazily from the internal API.
 *
 * @var \Meteo\Http\View $view
 * @var string $page
 * @var \Meteo\Support\Config $config
 * @var array<string, array<string, mixed>> $metrics
 * @var list<string> $presets
 * @var array<string, mixed> $i18n
 * @var \Closure $t
 */

declare(strict_types=1);

use function Meteo\Support\e;

$icon = static fn (string $name, string $class = 'icon'): string
    => '<svg class="' . e($class) . '" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-' . e($name) . '"></use></svg>';
$defaultMetrics = ['outdoor_temperature', 'outdoor_humidity'];
$groups = [];
foreach ($metrics as $name => $definition) {
    $groups[$definition['group']][] = $name;
}
$groupLabels = [
    'temperature' => $t('card.temperature'),
    'humidity' => $t('card.humidity'),
    'pressure' => $t('card.pressure'),
    'wind' => $t('card.wind'),
    'rain' => $t('card.rain'),
    'solar' => $t('card.solar') . ' / ' . $t('card.uv'),
    'air' => $t('card.air'),
];
$toolbar = static fn (string $chart): string => '
    <div class="chart-toolbar" role="toolbar" aria-label="' . e($t('charts.title')) . '">
        <button type="button" class="icon-button icon-button--small" data-chart-action="reset" data-chart-target="' . e($chart) . '" title="' . e($t('charts.reset_zoom')) . '" aria-label="' . e($t('charts.reset_zoom')) . '">' . $icon('rotate-ccw') . '</button>
        <button type="button" class="icon-button icon-button--small" data-chart-action="png" data-chart-target="' . e($chart) . '" title="' . e($t('charts.export_png')) . '" aria-label="' . e($t('charts.export_png')) . '">' . $icon('image') . '</button>
        <button type="button" class="icon-button icon-button--small" data-chart-action="fullscreen" data-chart-target="' . e($chart) . '" title="' . e($t('charts.fullscreen')) . '" aria-label="' . e($t('charts.fullscreen')) . '">' . $icon('maximize') . '</button>
    </div>';

ob_start();
?>
<div class="historical">
    <header class="page-header">
        <h1><?= $icon('history') ?> <?= e($t('history.title')) ?></h1>
        <p class="page-header__intro"><?= e($t('history.intro')) ?></p>
    </header>

    <!-- Filters -->
    <form class="card filters" id="filters" aria-labelledby="filters-title" novalidate>
        <h2 id="filters-title" class="visually-hidden"><?= e($t('history.filters')) ?></h2>

        <div class="filters__row">
            <div class="field">
                <label for="f-range"><?= $icon('calendar-range', 'icon icon--xs') ?> <?= e($t('history.period')) ?></label>
                <select id="f-range" name="range">
                    <?php foreach ($presets as $preset): ?>
                    <option value="<?= e($preset) ?>"<?= $preset === '7d' ? ' selected' : '' ?>><?= e($t('range.' . $preset)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field field--custom" data-custom-range hidden>
                <label for="f-from"><?= e($t('history.from')) ?></label>
                <input type="datetime-local" id="f-from" name="from">
            </div>
            <div class="field field--custom" data-custom-range hidden>
                <label for="f-to"><?= e($t('history.to')) ?></label>
                <input type="datetime-local" id="f-to" name="to">
            </div>
            <div class="field">
                <label for="f-interval"><?= $icon('sliders-horizontal', 'icon icon--xs') ?> <?= e($t('history.resolution')) ?></label>
                <select id="f-interval" name="interval">
                    <?php foreach (['auto', 'raw', '5m', '15m', '30m', '1h', '1d', '1w', '1M', '1y'] as $interval): ?>
                    <option value="<?= e($interval) ?>"><?= e($t('interval.' . $interval)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <fieldset class="field">
                <legend><?= e($t('history.chart_type')) ?></legend>
                <div class="segmented" role="radiogroup">
                    <?php foreach (['line' => 'chart-spline', 'area' => 'chart-line', 'bar' => 'chart-column'] as $type => $typeIcon): ?>
                    <label class="segmented__item">
                        <input type="radio" name="type" value="<?= e($type) ?>"<?= $type === 'line' ? ' checked' : '' ?>>
                        <?= $icon($typeIcon, 'icon icon--xs') ?> <span><?= e($t('history.type_' . $type)) ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
        </div>

        <fieldset class="metric-picker">
            <legend><?= e($t('history.variables')) ?> <small><?= e($t('history.variables_hint')) ?></small></legend>
            <div class="metric-picker__groups">
                <?php foreach ($groups as $group => $names): ?>
                <div class="metric-picker__group">
                    <span class="metric-picker__label"><?= e($groupLabels[$group] ?? $group) ?></span>
                    <div class="chips">
                        <?php foreach ($names as $name): ?>
                        <label class="chip-toggle">
                            <input type="checkbox" name="metrics" value="<?= e($name) ?>"<?= in_array($name, $defaultMetrics, true) ? ' checked' : '' ?>>
                            <span><?= e($t('metric.' . $name)) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <div class="filters__actions">
            <p class="form-error" id="filters-error" role="alert" hidden></p>
            <button type="submit" class="button button--primary"><?= $icon('refresh-cw', 'icon icon--xs') ?> <?= e($t('history.apply')) ?></button>
        </div>
    </form>

    <!-- Main chart -->
    <section class="card chart-card chart-card--large" aria-labelledby="main-chart-title">
        <div class="chart-card__head">
            <h2 id="main-chart-title" class="chart-card__title"><?= e($t('history.main_chart')) ?> <small id="main-chart-meta"></small></h2>
            <?= $toolbar('main') ?>
        </div>
        <div class="chart chart--large" data-hchart="main" role="img" aria-label="<?= e($t('history.main_chart')) ?>">
            <p class="chart__placeholder"><?= e($t('charts.loading')) ?></p>
        </div>
    </section>

    <!-- Summary -->
    <section aria-labelledby="summary-title" class="section">
        <div class="section-header">
            <h2 id="summary-title"><?= $icon('activity') ?> <?= e($t('history.summary')) ?></h2>
            <p class="section-header__meta" id="summary-meta"></p>
        </div>
        <div class="stat-grid" id="summary-grid" aria-live="polite">
            <p class="muted"><?= e($t('history.loading')) ?></p>
        </div>
    </section>

    <!-- Wind rose and comparison -->
    <div class="two-col">
        <section class="card chart-card" aria-labelledby="windrose-title">
            <div class="chart-card__head">
                <h2 id="windrose-title" class="chart-card__title"><?= $icon('compass') ?> <?= e($t('history.wind_rose')) ?> <small id="windrose-meta"></small></h2>
                <?= $toolbar('windrose') ?>
            </div>
            <div class="chart chart--square" data-hchart="windrose" data-lazy role="img" aria-label="<?= e($t('history.wind_rose')) ?>">
                <p class="chart__placeholder"><?= e($t('charts.loading')) ?></p>
            </div>
        </section>

        <section class="card chart-card" aria-labelledby="compare-title">
            <div class="chart-card__head">
                <h2 id="compare-title" class="chart-card__title"><?= $icon('git-compare') ?> <?= e($t('history.comparison')) ?></h2>
                <?= $toolbar('compare') ?>
            </div>
            <form class="compare-form" id="compare-form" novalidate>
                <div class="field">
                    <label for="c-metric"><?= e($t('history.compare_metric')) ?></label>
                    <select id="c-metric" name="metric">
                        <?php foreach (array_keys($metrics) as $name): if ($name === 'wind_direction') { continue; } ?>
                        <option value="<?= e($name) ?>"<?= $name === 'outdoor_temperature' ? ' selected' : '' ?>><?= e($t('metric.' . $name)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="c-preset"><?= e($t('history.compare_preset')) ?></label>
                    <select id="c-preset" name="preset">
                        <option value="today_yesterday"><?= e($t('history.compare_today')) ?></option>
                        <option value="month"><?= e($t('history.compare_month')) ?></option>
                        <option value="year"><?= e($t('history.compare_year')) ?></option>
                        <option value="custom"><?= e($t('history.compare_custom')) ?></option>
                    </select>
                </div>
                <div class="compare-form__custom" data-compare-custom hidden>
                    <fieldset>
                        <legend><?= e($t('history.period_a')) ?></legend>
                        <label class="visually-hidden" for="c-a-from"><?= e($t('history.period_a')) ?> — <?= e($t('history.from')) ?></label>
                        <input type="date" id="c-a-from" name="a_from">
                        <label class="visually-hidden" for="c-a-to"><?= e($t('history.period_a')) ?> — <?= e($t('history.to')) ?></label>
                        <input type="date" id="c-a-to" name="a_to">
                    </fieldset>
                    <fieldset>
                        <legend><?= e($t('history.period_b')) ?></legend>
                        <label class="visually-hidden" for="c-b-from"><?= e($t('history.period_b')) ?> — <?= e($t('history.from')) ?></label>
                        <input type="date" id="c-b-from" name="b_from">
                        <label class="visually-hidden" for="c-b-to"><?= e($t('history.period_b')) ?> — <?= e($t('history.to')) ?></label>
                        <input type="date" id="c-b-to" name="b_to">
                    </fieldset>
                </div>
                <button type="submit" class="button button--secondary button--small"><?= e($t('history.compare_button')) ?></button>
            </form>
            <div class="chart" data-hchart="compare" data-lazy role="img" aria-label="<?= e($t('history.comparison')) ?>">
                <p class="chart__placeholder"><?= e($t('charts.loading')) ?></p>
            </div>
            <p class="compare-summary" id="compare-summary" aria-live="polite"></p>
        </section>
    </div>

    <!-- Climatology -->
    <section class="section" aria-labelledby="climate-title">
        <div class="section-header">
            <h2 id="climate-title"><?= $icon('calendar') ?> <?= e($t('history.section_climate')) ?></h2>
        </div>
        <div class="chart-grid chart-grid--2">
            <?php foreach (['range' => 'history.daily_range', 'heatmap' => 'history.heatmap', 'monthly' => 'history.monthly_rain', 'annual' => 'history.annual_temp'] as $id => $label): ?>
            <figure class="card chart-card">
                <div class="chart-card__head">
                    <figcaption class="chart-card__title"><?= e($t($label)) ?></figcaption>
                    <?= $toolbar($id) ?>
                </div>
                <div class="chart<?= $id === 'heatmap' ? ' chart--heatmap' : '' ?>" data-hchart="<?= e($id) ?>" data-lazy role="img" aria-label="<?= e($t($label)) ?>">
                    <p class="chart__placeholder"><?= e($t('charts.loading')) ?></p>
                </div>
            </figure>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- Records -->
    <section class="section" aria-labelledby="records-title">
        <div class="section-header">
            <h2 id="records-title"><?= $icon('trophy') ?> <?= e($t('history.records')) ?></h2>
            <p class="section-header__meta" id="records-meta"></p>
        </div>
        <div class="record-grid" id="records" aria-live="polite">
            <p class="muted"><?= e($t('history.loading')) ?></p>
        </div>
    </section>

    <!-- Data table -->
    <section class="card section" aria-labelledby="table-title">
        <div class="section-header">
            <h2 id="table-title"><?= $icon('table') ?> <?= e($t('history.table')) ?></h2>
            <div class="table-tools">
                <label for="t-size"><?= e($t('history.page_size')) ?></label>
                <select id="t-size">
                    <?php foreach ([25, 50, 100, 250] as $size): ?>
                    <option value="<?= $size ?>"<?= $size === 50 ? ' selected' : '' ?>><?= $size ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="table-wrap" tabindex="0" role="region" aria-labelledby="table-title">
            <table class="data-table" id="data-table">
                <thead><tr><th scope="col"><?= e($t('history.table_date')) ?></th></tr></thead>
                <tbody><tr><td><?= e($t('history.loading')) ?></td></tr></tbody>
            </table>
        </div>
        <nav class="pagination" aria-label="<?= e($t('history.table')) ?>">
            <button type="button" class="button button--ghost button--small" id="t-prev"><?= $icon('chevron-left', 'icon icon--xs') ?> <?= e($t('history.previous')) ?></button>
            <span id="t-info" aria-live="polite"></span>
            <button type="button" class="button button--ghost button--small" id="t-next"><?= e($t('history.next')) ?> <?= $icon('chevron-right', 'icon icon--xs') ?></button>
        </nav>

        <div class="export">
            <p><?= $icon('download', 'icon icon--xs') ?> <?= e($t('history.export_hint')) ?></p>
            <div class="export__buttons">
                <a class="button button--secondary button--small" id="export-csv" href="/api/v1/weather/export?format=csv" download><?= $icon('file-spreadsheet', 'icon icon--xs') ?> <?= e($t('history.export_csv')) ?></a>
                <a class="button button--secondary button--small" id="export-json" href="/api/v1/weather/export?format=json" download><?= $icon('file-json', 'icon icon--xs') ?> <?= e($t('history.export_json')) ?></a>
            </div>
        </div>
    </section>
</div>
<?php
$content = (string) ob_get_clean();

echo $view->render('layouts/app', [
    'page' => $page,
    'title' => $config->string('station.name') . ' — ' . $t('history.title'),
    'content' => $content,
    'scripts' => ['historical.js'],
]);
