<?php
/**
 * Base layout.
 *
 * @var \Meteo\Support\Config $config
 * @var string $assetVersion
 * @var string $page
 * @var string $title
 * @var string $content
 * @var array<string, mixed> $i18n
 * @var string $bodyClass
 * @var list<string> $scripts
 * @var \Closure $t
 */

declare(strict_types=1);

use function Meteo\Support\e;

$v = '?v=' . rawurlencode($assetVersion);
$scripts ??= [];
$bodyClass ??= '';
$appConfig = [
    'page' => $page,
    'demo' => $config->isDemo(),
    'timezone' => $config->string('app.timezone'),
    'refreshInterval' => $config->int('weather.refresh_interval'),
    'staleThreshold' => $config->int('weather.stale_threshold'),
    'assetVersion' => $assetVersion,
];
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
?>
<!DOCTYPE html>
<html lang="ca" data-theme="auto">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title><?= e($title) ?></title>
    <meta name="description" content="<?= e($config->string('station.name') . ' — ' . $config->string('station.location')) ?>">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" content="#0b5cad" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0b1220" media="(prefers-color-scheme: dark)">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="<?= e($config->string('app.name')) ?>">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/assets/icons/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="/assets/icons/icon-192.png" sizes="192x192" type="image/png">
    <link rel="apple-touch-icon" href="/assets/icons/apple-touch-icon.png">
    <link rel="stylesheet" href="/assets/css/app.css<?= e($v) ?>">
    <script src="/assets/js/theme.js<?= e($v) ?>"></script>
    <?php foreach ($scripts as $script): ?>
    <script type="module" src="/assets/js/<?= e($script) ?><?= e($v) ?>"></script>
    <?php endforeach; ?>
</head>
<body class="<?= e(trim('page-' . $page . ' ' . $bodyClass)) ?>">
    <a class="skip-link" href="#main"><?= e($t('app.skip')) ?></a>
    <div class="sky" aria-hidden="true"></div>

    <?= $view->partial('components/header', ['page' => $page, 'current' => $current ?? null]) ?>

    <?php if ($config->isDemo()): ?>
    <div class="banner banner--demo" role="note">
        <svg class="icon" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-info"></use></svg>
        <span><?= e($t('app.demo_banner')) ?></span>
    </div>
    <?php endif; ?>
    <div class="banner banner--offline" id="offline-banner" role="status" hidden>
        <svg class="icon" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-wifi-off"></use></svg>
        <span><?= e($t('app.offline_cached')) ?></span>
    </div>

    <main id="main" class="container" tabindex="-1">
        <?= $content ?>
    </main>

    <footer class="site-footer container">
        <p><?= e($t('app.footer')) ?></p>
        <p>
            <span><?= e($config->string('station.name')) ?> · <?= e($config->string('station.location')) ?></span>
            · <a href="/api/v1/openapi.yaml"><?= e($t('app.api_docs')) ?></a>
        </p>
    </footer>

    <script type="application/json" id="app-config"><?= json_encode($appConfig, $jsonFlags) ?></script>
    <script type="application/json" id="i18n"><?= json_encode($i18n, $jsonFlags) ?></script>
</body>
</html>
