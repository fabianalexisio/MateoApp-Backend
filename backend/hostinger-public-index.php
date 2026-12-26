<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Este archivo se publica como index.php en domains/<sitio>/public_html.
// La aplicación Laravel permanece fuera de ese directorio público.
$applicationRoot = dirname(__DIR__, 3).'/apps/mateoapp-catalog';

if (! is_file($applicationRoot.'/bootstrap/app.php') || ! is_file($applicationRoot.'/vendor/autoload.php')) {
    http_response_code(503);
    exit('Servicio temporalmente no disponible.');
}

if (file_exists($maintenance = $applicationRoot.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

require $applicationRoot.'/vendor/autoload.php';

/** @var Application $app */
$app = require_once $applicationRoot.'/bootstrap/app.php';

$app->handleRequest(Request::capture());
