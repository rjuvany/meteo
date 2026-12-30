<?php

declare(strict_types=1);

namespace Meteo\Http;

/**
 * Cache-busting version for static assets, derived from the modification
 * times of the asset tree. Also used as the service-worker cache version.
 */
final class AssetVersion
{
    private static ?string $version = null;

    public static function get(string $publicPath): string
    {
        if (self::$version !== null) {
            return self::$version;
        }

        $versionFile = $publicPath . '/assets/version.txt';
        if (is_file($versionFile)) {
            return self::$version = trim((string) file_get_contents($versionFile)) ?: 'dev';
        }

        $latest = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($publicPath . '/assets', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $latest = max($latest, $file->getMTime());
            }
        }

        return self::$version = substr(hash('sha256', (string) $latest), 0, 10);
    }
}
