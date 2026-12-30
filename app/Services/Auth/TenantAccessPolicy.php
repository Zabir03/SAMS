<?php

declare(strict_types=1);

namespace App\Services\Auth;

final class TenantAccessPolicy
{
    public static function maySignIn(array $user): bool
    {
        return $user['tenant_id'] === null
            || in_array($user['tenant_status'] ?? null, ['active', 'grace', 'suspended'], true);
    }

    public static function mayUseRoute(array $user, string $method, string $path): bool
    {
        if (!self::maySignIn($user)) {
            return false;
        }

        if ($user['tenant_id'] === null || $user['tenant_status'] !== 'suspended') {
            return true;
        }

        // Account recovery remains available. Report generation can enqueue
        // writes even though its endpoint uses GET.
        if (in_array($path, ['/api/v1/auth/me', '/api/v1/auth/change-password',
                             '/api/v1/auth/logout-all'], true)) {
            return true;
        }

        return $method === 'GET' && $path !== '/api/v1/reports/monthly-register';
    }
}
