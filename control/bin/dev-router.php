<?php

// Nur für die Entwicklung mit `php -S`: vorhandene Dateien unter public/ direkt ausliefern, alles andere an Symfony.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (is_string($path) && $path !== '/' && is_file(__DIR__.'/../public'.$path)) {
    return false;
}

require __DIR__.'/../public/index.php';
