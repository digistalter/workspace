<?php

// Nur für die Entwicklung mit `php -S`: vorhandene Dateien direkt ausliefern, alles andere an Symfony.
$file = __DIR__.'/../public'.parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ('/' !== $_SERVER['REQUEST_URI'] && is_file($file)) {
    return false;
}
$_SERVER['SCRIPT_FILENAME'] = __DIR__.'/../public/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';

require __DIR__.'/../public/index.php';
