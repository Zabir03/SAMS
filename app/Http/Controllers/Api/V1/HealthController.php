<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Support\ApiResponse;

/**
 * Liveness and readiness endpoints, for uptime monitoring.
 *
 * The distinction matters operationally:
 *   /health  — is PHP running? No dependencies touched, so it stays fast and
 *              cannot be brought down by a slow database.
 *   /ready   — can this instance actually serve traffic? Checks the database,
 *              storage writability and pending migrations.
 *
 * A monitor pointed at /health alone will report "up" while every request 500s
 * because the database is unreachable, which is the worst kind of green light.
 */
final class HealthController
{
    public function __construct(private readonly Database $db) {}

    public function health(Request $request): Response
    {
        return ApiResponse::success([
            'status'  => 'ok',
            'time'    => date('c'),
            'version' => config('app.version'),
        ], 'Service is running');
    }

    public function ready(Request $request): Response
    {
        $checks = [];
        $healthy = true;

        // Database
        try {
            $start = microtime(true);
            $this->db->read()->query('SELECT 1');
            $checks['database'] = [
                'ok' => true,
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
            ];
        } catch (\Throwable $e) {
            $checks['database'] = ['ok' => false, 'error' => 'connection failed'];
            $healthy = false;
        }

        // Migrations — an instance running against a schema older than its code
        // is a real deployment failure mode, and one that otherwise shows up as
        // random "unknown column" errors.
        try {
            $applied = (int) $this->db->read()->query('SELECT COUNT(*) FROM migrations')->fetchColumn();
            $onDisk  = count(glob(base_path('database/migrations/*.sql')) ?: []);

            $checks['migrations'] = [
                'ok'      => $applied >= $onDisk,
                'applied' => $applied,
                'on_disk' => $onDisk,
            ];

            $healthy = $healthy && $applied >= $onDisk;
        } catch (\Throwable) {
            $checks['migrations'] = ['ok' => false, 'error' => 'ledger unreadable'];
            $healthy = false;
        }

        // Storage
        $storage = storage_path('logs');
        $checks['storage'] = ['ok' => is_dir($storage) && is_writable($storage)];
        $healthy = $healthy && $checks['storage']['ok'];

        return ApiResponse::success(
            ['status' => $healthy ? 'ready' : 'degraded', 'checks' => $checks],
            $healthy ? 'All checks passed' : 'One or more checks failed',
            [],
            $healthy ? 200 : 503
        );
    }
}
