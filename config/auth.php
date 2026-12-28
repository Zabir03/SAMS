<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'access_ttl'          => (int) Env::get('JWT_ACCESS_TTL', 900),
    'refresh_ttl'         => (int) Env::get('JWT_REFRESH_TTL', 2592000),
    'password_min'        => 10,
    'password_min_admin'  => 12,
    'lockout_threshold'   => 5,
    'lockout_minutes'     => 15,
    'admin_roles'         => ['super_admin', 'school_admin', 'co_admin'],
];
