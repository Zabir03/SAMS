<?php

declare(strict_types=1);

namespace App\Services\Queue\Handlers;

use App\Contracts\JobHandlerInterface;
use App\Core\Database;
use App\Core\Logger;
use App\Services\Attendance\WorkingDayService;
use App\Services\Notification\NotificationDispatcher;
use App\Services\Rbac\AuthorizationService;
use App\Services\Reporting\Exporters\CsvExporter;
use App\Services\Reporting\Exporters\HtmlExporter;
use App\Services\Reporting\Exporters\PdfExporter;
use App\Services\Reporting\Exporters\XlsxExporter;
use App\Services\Reporting\MonthlyRegisterReport;
use App\Services\Tenant\TenantContext;
use App\Support\Uid;

/**
 * Generates a queued report and files the result.
 *
 * THE POINT OF DOING THIS OUT OF BAND: a CLI process has its own
 * memory_limit and no max_execution_time, so a register that would return a
 * white page in a web request completes here.
 *
 * THE AUTHORIZATION SUBTLETY: this runs with no HTTP request and no logged-in
 * user, so it must rebuild the requester's TenantContext from the job record —
 * their tenant, their user id, their permissions. It deliberately does NOT run
 * as an omnipotent system user: a teacher who queues a register must get
 * exactly the register they were entitled to at request time, and if their
 * access was revoked in the meantime the job must fail rather than produce it.
 */
final class GenerateReportHandler implements JobHandlerInterface
{
    public function __construct(
        private readonly Database $db,
        private readonly Logger $logger,
    ) {}

    public function handle(array $payload, ?int $tenantId): void
    {
        $jobUid = (string) ($payload['report_job_uid'] ?? '');

        $job = $this->loadJob($jobUid, $tenantId);

        if ($job === null) {
            // The row is gone — cancelled, or expired and pruned. Not an error.
            $this->logger->info('Report job no longer exists, skipping', ['uid' => $jobUid]);

            return;
        }

        // IDEMPOTENCY. The worker may have died after finishing the file but
        // before marking the job complete, so this handler can legitimately run
        // twice. Doing the work again would leave an orphaned file and a second
        // file_storage row.
        if ($job['status'] === 'completed') {
            $this->logger->info('Report job already completed, skipping', ['uid' => $jobUid]);

            return;
        }

        $this->markRunning((int) $job['id']);

        try {
            $context = $this->rebuildContext($job);
            $params  = json_decode((string) $job['parameters'], true) ?: [];

            $authorization = new AuthorizationService($this->db, $context);
            $workingDays   = new WorkingDayService($this->db, $context);
            $register      = new MonthlyRegisterReport($this->db, $context, $authorization, $workingDays);

            $report = $register->build(
                (string) $params['section_uid'],
                (int) $params['year'],
                (int) $params['month'],
            );

            $exporter = match ((string) $job['format']) {
                'xlsx'  => new XlsxExporter(),
                'pdf'   => new PdfExporter(),
                'html'  => new HtmlExporter(),
                default => new CsvExporter(),
            };

            $directory = $this->storageDirectory($context->id());
            $stored    = Uid::generate() . '.' . $exporter->extension();
            $path      = $exporter->export($report, $directory . '/' . $stored);

            // The real extension may differ from the requested one — PDF falls
            // back to HTML when Dompdf is absent.
            $stored = basename($path);

            $fileId = $this->recordFile($context, $job, $path, $stored, $exporter->mimeType());

            $rowCount = is_array($report->rows) ? count($report->rows) : 0;

            $this->markCompleted((int) $job['id'], $fileId, $rowCount);

            // The API tells the user "you will be notified when it is ready".
            // Until this line existed that sentence was false, which is worse
            // than not saying it.
            $this->notify($context, $job, 'report.ready', 'Your report is ready', sprintf(
                'The %s you requested has been generated (%d rows) and is ready to download.',
                str_replace('_', ' ', (string) $job['report_type']),
                $rowCount
            ));

            $this->logger->info('Report generated', [
                'job_uid' => $jobUid,
                'rows'    => $rowCount,
                'bytes'   => filesize($path),
            ]);
        } catch (\Throwable $e) {
            $this->markFailed((int) $job['id'], $e->getMessage());

            // Tell them it failed, but never why in detail — an exception
            // message can carry table names and paths, and it goes to the log
            // instead.
            if (isset($context)) {
                $this->notify($context, $job, 'report.failed', 'Report could not be generated',
                    'The report you requested could not be generated. '
                    . 'Please try again, or contact your administrator if it keeps failing.');
            }

            throw $e;   // let the queue apply its backoff and retry policy
        }
    }

    private function notify(TenantContext $context, array $job, string $type,
                           string $title, string $body): void
    {
        try {
            $stmt = $this->db->read()->prepare(
                "SELECT email, CONCAT(first_name, ' ', COALESCE(last_name, '')) AS name
                   FROM users WHERE id = :id AND tenant_id = :tenant_id LIMIT 1"
            );
            $stmt->execute([':id' => $job['requested_by'], ':tenant_id' => $job['tenant_id']]);
            $user = $stmt->fetch();

            (new NotificationDispatcher($this->db, $this->logger))->send(
                $context->id(),
                (int) $job['requested_by'],
                $type,
                $title,
                $body,
                '/reports/jobs/' . $job['uid'],
                ['job_uid' => $job['uid']],
                $user === false ? null : (string) $user['email'],
                $user === false ? null : trim((string) $user['name']),
            );
        } catch (\Throwable $e) {
            // A failed notification must never fail the report. The work is
            // done and the file exists; losing the alert is a smaller problem
            // than retrying the whole generation because of it.
            $this->logger->warning('Could not send report notification', [
                'job_uid' => $job['uid'],
                'error'   => $e->getMessage(),
            ]);
        }
    }

    private function loadJob(string $uid, ?int $tenantId): ?array
    {
        $stmt = $this->db->read()->prepare(
            'SELECT * FROM report_jobs WHERE uid = :uid AND tenant_id = :tenant_id LIMIT 1'
        );

        $stmt->execute([':uid' => $uid, ':tenant_id' => $tenantId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Rebuild the requester's context from the database.
     *
     * Permissions are re-read NOW rather than snapshotted at request time, so a
     * user who lost access between queueing and processing cannot collect a
     * report they are no longer entitled to.
     */
    private function rebuildContext(array $job): TenantContext
    {
        $stmt = $this->db->read()->prepare(
            'SELECT u.id, u.uid, u.tenant_id, u.role_id, u.status, u.two_factor_enabled,
                    r.slug AS role_slug, r.level AS role_level,
                    t.uid AS tenant_uid, t.name AS tenant_name, t.status AS tenant_status
               FROM users u
               JOIN roles r ON r.id = u.role_id
               JOIN tenants t ON t.id = u.tenant_id
              WHERE u.id = :user_id AND u.tenant_id = :tenant_id AND u.deleted_at IS NULL
              LIMIT 1'
        );

        $stmt->execute([
            ':user_id'   => $job['requested_by'],
            ':tenant_id' => $job['tenant_id'],
        ]);

        $user = $stmt->fetch();

        if ($user === false || $user['status'] !== 'active' || (bool) $user['two_factor_enabled']
            || !\App\Services\Auth\TenantAccessPolicy::mayUseRoute(
                $user, 'GET', '/api/v1/reports/monthly-register'
            )) {
            throw new \RuntimeException(
                'The user who requested this report no longer exists or has been deactivated.'
            );
        }

        $permissions = (new \App\Repositories\AuthUserRepository($this->db))
            ->effectivePermissions((int) $user['id'], (int) $user['role_id']);

        if (!in_array('report.export', $permissions, true)) {
            throw new \RuntimeException('The requester no longer has export permission.');
        }

        $yearStmt = $this->db->read()->prepare(
            'SELECT id FROM academic_years
              WHERE tenant_id = :tenant_id AND is_current = 1 AND deleted_at IS NULL LIMIT 1'
        );
        $yearStmt->execute([':tenant_id' => $job['tenant_id']]);
        $yearId = $yearStmt->fetchColumn();

        return new TenantContext(
            tenantId:       (int) $user['tenant_id'],
            userId:         (int) $user['id'],
            userUid:        (string) $user['uid'],
            roleSlug:       (string) $user['role_slug'],
            roleLevel:      (int) $user['role_level'],
            permissions:    $permissions,
            tenantUid:      $user['tenant_uid'],
            tenantName:     $user['tenant_name'],
            academicYearId: $yearId === false ? null : (int) $yearId,
        );
    }

    private function storageDirectory(int $tenantId): string
    {
        $directory = base_path('storage/app/private/' . $tenantId . '/reports/' . date('Y/m'));

        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        return $directory;
    }

    /** File metadata goes in the database; the file itself stays outside the web root. */
    private function recordFile(TenantContext $context, array $job, string $path,
                                string $storedName, string $mimeType): int
    {
        $this->db->write()->prepare(
            'INSERT INTO file_storage
                (uid, tenant_id, uploaded_by, original_name, stored_name, extension,
                 mime_type, file_size, checksum_sha256, disk, storage_path, visibility,
                 entity_type, entity_id)
             VALUES
                (:uid, :tenant_id, :uploaded_by, :original_name, :stored_name, :extension,
                 :mime_type, :file_size, :checksum, "local", :storage_path, "private",
                 "report", :entity_id)'
        )->execute([
            ':uid'           => Uid::generate(),
            ':tenant_id'     => $context->id(),
            ':uploaded_by'   => (int) $job['requested_by'],
            ':original_name' => sprintf('%s-%s.%s',
                str_replace('_', '-', (string) $job['report_type']),
                date('Y-m-d'),
                pathinfo($path, PATHINFO_EXTENSION)),
            ':stored_name'   => $storedName,
            ':extension'     => pathinfo($path, PATHINFO_EXTENSION),
            ':mime_type'     => $mimeType,
            ':file_size'     => filesize($path) ?: 0,
            ':checksum'      => hash_file('sha256', $path),
            ':storage_path'  => str_replace(base_path() . '/', '', $path),
            ':entity_id'     => (int) $job['id'],
        ]);

        return (int) $this->db->write()->lastInsertId();
    }

    private function markRunning(int $jobId): void
    {
        $this->db->write()->prepare(
            'UPDATE report_jobs SET status = "processing", started_at = NOW() WHERE id = :id'
        )->execute([':id' => $jobId]);
    }

    private function markCompleted(int $jobId, int $fileId, int $rows): void
    {
        $this->db->write()->prepare(
            'UPDATE report_jobs
                SET status = "completed", file_id = :file_id, row_count = :rows,
                    progress = 100, finished_at = NOW(),
                    duration_sec = TIMESTAMPDIFF(SECOND, started_at, NOW())
              WHERE id = :id'
        )->execute([':file_id' => $fileId, ':rows' => $rows, ':id' => $jobId]);
    }

    private function markFailed(int $jobId, string $message): void
    {
        $this->db->write()->prepare(
            'UPDATE report_jobs
                SET status = "failed", error_message = :message, finished_at = NOW()
              WHERE id = :id'
        )->execute([':message' => mb_substr($message, 0, 500), ':id' => $jobId]);
    }
}
