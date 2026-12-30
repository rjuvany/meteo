<?php
/**
 * Site header: identity, clock, freshness, navigation, theme and refresh.
 *
 * @var \Meteo\Support\Config $config
 * @var string $page
 * @var array<string, mixed>|null $current
 * @var \Meteo\Support\Format $fmt
 * @var \Closure $t
 */

declare(strict_types=1);

use function Meteo\Support\e;

$current ??= null;
$status = $current['status'] ?? 'no_data';
$now = new DateTimeImmutable('now', $config->timezone());
?>
<header class="site-header">
    <div class="container site-header__inner">
        <a class="brand" href="/" aria-label="<?= e($config->string('station.name')) ?>">
            <svg class="brand__logo" viewBox="0 0 32 32" aria-hidden="true">
                <circle cx="16" cy="16" r="15" class="brand__ring"/>
                <path d="M9 19a5 5 0 0 1 1-9.9A7 7 0 0 1 23.5 11 4.5 4.5 0 0 1 23 20H10" class="brand__cloud"/>
                <circle cx="21" cy="9" r="3.2" class="brand__sun"/>
            </svg>
            <span class="brand__text">
                <span class="brand__name"><?= e($config->string('station.name')) ?></span>
                <span class="brand__location"><?= e($config->string('station.location')) ?></span>
            </span>
            <?php if ($config->isDemo()): ?><span class="badge badge--demo"><?= e($t('app.demo_badge')) ?></span><?php endif; ?>
        </a>

        <nav class="nav" aria-label="Principal">
            <a href="/" class="nav__link<?= $page === 'dashboard' ? ' is-active' : '' ?>"<?= $page === 'dashboard' ? ' aria-current="page"' : '' ?>>
                <svg class="icon" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-activity"></use></svg>
                <span><?= e($t('app.nav_live')) ?></span>
            </a>
            <a href="/historical" class="nav__link<?= $page === 'historical' ? ' is-active' : '' ?>"<?= $page === 'historical' ? ' aria-current="page"' : '' ?>>
                <svg class="icon" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-history"></use></svg>
                <span><?= e($t('app.nav_history')) ?></span>
            </a>
        </nav>

        <div class="header-tools">
            <button type="button" class="icon-button" id="theme-toggle" aria-label="<?= e($t('app.theme_toggle')) ?>" title="<?= e($t('app.theme_toggle')) ?>">
                <svg class="icon theme-icon theme-icon--auto" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-sun-moon"></use></svg>
                <svg class="icon theme-icon theme-icon--light" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-sun"></use></svg>
                <svg class="icon theme-icon theme-icon--dark" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-moon"></use></svg>
                <span class="visually-hidden" id="theme-label"><?= e($t('app.theme_auto')) ?></span>
            </button>
        </div>
    </div>

    <?php if ($page === 'dashboard'): ?>
    <div class="container status-bar" aria-live="polite">
        <div class="status-bar__item">
            <svg class="icon" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-clock"></use></svg>
            <span class="visually-hidden"><?= e($t('status.local_time')) ?>:</span>
            <time id="local-clock" datetime="<?= e($now->format(DATE_ATOM)) ?>"><?= e($fmt->longDate($now)) ?> · <?= e($now->format('H:i')) ?></time>
        </div>
        <div class="status-bar__item">
            <span class="status-dot status-dot--<?= e($status) ?>" data-status-dot aria-hidden="true"></span>
            <span data-bind="status" data-format="status"><?= e($t('status.' . $status)) ?></span>
            <span class="status-bar__sep" aria-hidden="true">·</span>
            <span><?= e($t('status.last_measurement')) ?>:</span>
            <time data-bind="measured_at" data-format="datetime" datetime="<?= e($current['measured_at'] ?? '') ?>"><?= e($fmt->dateTime($current['measured_at'] ?? null)) ?></time>
            <span class="status-bar__age" data-bind="age_seconds" data-format="age">(<?= e($fmt->age($current['age_seconds'] ?? null)) ?>)</span>
        </div>
        <button type="button" class="button button--ghost button--small" id="refresh-button">
            <svg class="icon" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-refresh-cw"></use></svg>
            <span><?= e($t('app.refresh')) ?></span>
        </button>
    </div>
    <?php endif; ?>
</header>
