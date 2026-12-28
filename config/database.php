<?php

declare(strict_types=1);

use App\Core\Env;

/**
 * The 'read' key is intentionally absent. Database::read() falls back to the
 * write connection until a replica exists; adding one here is the ONLY change
 * needed to split reads later.
 */
return [
    'host'     => Env::get('DB_HOST', '127.0.0.1'),
    'port'     => Env::get('DB_PORT', '3306'),
    'database' => Env::get('DB_DATABASE', 'sams'),
    'username' => Env::get('DB_USERNAME', ''),
    'password' => Env::get('DB_PASSWORD', ''),
    'charset'  => Env::get('DB_CHARSET', 'utf8mb4'),
];
