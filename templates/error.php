<?php
/**
 * @var \Meteo\Http\View $view
 * @var string $page
 * @var \Meteo\Support\Config $config
 * @var int $status
 * @var \Closure $t
 */

declare(strict_types=1);

use function Meteo\Support\e;

$key = $status === 404 ? '404' : '500';
ob_start();
?>
<section class="card empty-state">
    <svg class="icon icon--xl" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-<?= $status === 404 ? 'compass' : 'triangle-alert' ?>"></use></svg>
    <h1><?= e($t('error.' . $key . '_title')) ?></h1>
    <p><?= e($t('error.' . $key . '_text')) ?></p>
    <p><a class="button button--primary" href="/"><?= e($t('error.back')) ?></a></p>
</section>
<?php
$content = (string) ob_get_clean();

echo $view->render('layouts/app', [
    'page' => $page,
    'title' => $t('error.' . $key . '_title') . ' — ' . $config->string('app.name'),
    'content' => $content,
]);
