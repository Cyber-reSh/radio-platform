<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * Ort des Zwischenspeichers. Das Abbild setzt APP_CACHE_DIR auf einen Pfad außerhalb des Volumes für var/: Ein
     * Zwischenspeicher im Volume überlebte jedes Update, und neue Routen fehlten (#44). Ohne Angabe gilt var/cache.
     */
    public function getCacheDir(): string
    {
        $dir = $_SERVER['APP_CACHE_DIR'] ?? $_ENV['APP_CACHE_DIR'] ?? null;
        if (!\is_string($dir) || $dir === '') {
            return parent::getCacheDir();
        }
        if (!str_starts_with($dir, '/') && preg_match('~^[A-Za-z]:[\\\\/]~', $dir) !== 1) {
            throw new \InvalidArgumentException(\sprintf('APP_CACHE_DIR muss ein absoluter Pfad sein, etwa /app/cache, ist aber „%s“.', $dir));
        }

        return rtrim($dir, '/\\').'/'.$this->environment;
    }
}
