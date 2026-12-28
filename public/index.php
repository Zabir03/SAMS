<?php

declare(strict_types=1);

/**
 * Front controller. The ONLY PHP file reachable by a URL.
 *
 * Everything else — app/, config/, database/, storage/, .env — lives above the
 * document root. That single arrangement removes an entire class of
 * vulnerability: there is no path an attacker can request that reaches a
 * configuration file or a class definition.
 */

use App\Core\Application;
use App\Core\Request;

define('SAMS_START', microtime(true));
define('SAMS_ROOT', dirname(__DIR__));

// Composer when available, the built-in PSR-4 loader otherwise, so a missing
// vendor/ directory produces a working application rather than a white screen.
if (is_file(SAMS_ROOT . '/vendor/autoload.php')) {
    require SAMS_ROOT . '/vendor/autoload.php';
} else {
    require SAMS_ROOT . '/app/Core/Autoloader.php';

    $autoloader = new App\Core\Autoloader();
    $autoloader->addNamespace('App', SAMS_ROOT . '/app');
    $autoloader->register();

    require SAMS_ROOT . '/app/Support/helpers.php';
}

$app = new Application(SAMS_ROOT);

// Production hides errors from the browser and logs them instead. Development
// shows them. Getting this backwards on a live server leaks file paths, SQL and
// stack traces to anyone who can trigger an exception.
$isDebug = (bool) App\Core\Env::get('APP_DEBUG', false);
ini_set('display_errors', $isDebug ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
date_default_timezone_set((string) App\Core\Env::get('APP_TIMEZONE', 'UTC'));

$app->errorHandler()->register();
$app->loadRoutes(SAMS_ROOT . '/routes/api.php');

$request  = Request::capture();
$response = $app->handle($request);

$response->send();
