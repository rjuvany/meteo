<?php

declare(strict_types=1);

use Meteo\Http\Kernel;
use Meteo\Http\Request;
use Meteo\Http\Response;
use Meteo\Support\ConfigException;
use Meteo\Support\Container;

// PHP built-in development server: let it serve existing static files.
if (PHP_SAPI === 'cli-server') {
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if ($path !== '/' && !str_contains($path, '..') && is_file(__DIR__ . $path)) {
        return false;
    }
}

require dirname(__DIR__) . '/vendor/autoload.php';

// Never display errors to visitors; they are logged instead.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

try {
    $app = Container::boot(dirname(__DIR__));
} catch (ConfigException $e) {
    error_log($e->getMessage());
    (new Response(
        '<!doctype html><html lang="ca"><meta charset="utf-8"><title>Configuració</title>'
        . '<p>L\'aplicació no està configurada correctament.</p></html>',
        500,
        ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'],
    ))->send();
    exit;
}

$request = Request::fromGlobals($app->config()->get('http.trusted_proxies', []));
$response = (new Kernel($app))->handle($request);
$response->send($request->method === 'HEAD');
