<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Core\Env;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\Reporting\Exporters\CsvExporter;
use App\Services\Reporting\Exporters\HtmlExporter;
use App\Services\Reporting\Exporters\PdfExporter;
use App\Services\Reporting\Exporters\XlsxExporter;
use App\Services\Reporting\MonthlyRegisterReport;
use App\Services\Reporting\ReportData;
use App\Services\Tenant\TenantContext;
use App\Support\ApiResponse;
use App\Support\Uid;

/**
 * Reports and exports.
 *
 * THE SYNC / ASYNC DECISION lives here, and it is a correctness decision rather
 * than a performance one. Beyond the configured row threshold, a PDF render on
 * shared hosting will exceed max_execution_time or memory_limit and return a
 * white page — so large reports are queued for a CLI worker with different
 * limits, and the user is told where to collect it.
 */
final class ReportController
{
    public function __construct(
        private readonly MonthlyRegisterReport $register,
        private readonly TenantContext $tenant,
        private readonly \App\Core\Database $db,
        private readonly \App\Core\Logger $logger,
    ) {}

    public function monthlyRegister(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'section_uid' => 'required|string|uid',
            'year'        => 'required|int|min:2000|max:2100',
            'month'       => 'required|int|min:1|max:12',
            'format'      => 'nullable|string|in:json,html,csv,xlsx,pdf',
        ])->validate();

        $format = $data['format'] ?? 'json';

        if ($format !== 'json' && !$this->tenant->can('report.export')) {
            throw new \App\Exceptions\AuthorizationException('You cannot export reports.');
        }

        $threshold = (int) Env::get('REPORT_SYNC_ROW_LIMIT', 5000);
        $estimate  = $this->register->estimateRows($data['section_uid']);

        if ($estimate > $threshold && $format !== 'json') {
            return $this->queue($data, $format, $estimate);
        }

        $report = $this->register->build(
            $data['section_uid'],
            (int) $data['year'],
            (int) $data['month'],
        );

        return match ($format) {
            'json' => ApiResponse::success([
                'title'    => $report->title,
                'subtitle' => $report->subtitle,
                'meta'     => $report->meta,
                'columns'  => $report->columns,
                'rows'     => $report->toArray(),
                'totals'   => $report->totals,
            ], 'Register generated.'),

            'html' => Response::html((new HtmlExporter())->render($report)),

            default => $this->streamExport($report, $format),
        };
    }

    /** Write to a temp file, then stream it with the right headers. */
    private function streamExport(ReportData $report, string $format): Response
    {
        $exporter = match ($format) {
            'csv'  => new CsvExporter(),
            'xlsx' => new XlsxExporter(),
            'pdf'  => new PdfExporter(),
            default => new CsvExporter(),
        };

        $directory = storage_path('reports');

        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        // The filename is built from a ULID, never from user input — a report
        // name is otherwise a path traversal waiting to happen.
        $path = $exporter->export(
            $report,
            $directory . '/' . Uid::generate() . '.' . $exporter->extension()
        );

        $filename = sprintf(
            'register-%s-%s.%s',
            preg_replace('/[^a-z0-9]+/i', '-', (string) ($report->meta['class'] ?? 'class')),
            preg_replace('/[^a-z0-9]+/i', '-', (string) ($report->meta['month'] ?? '')),
            pathinfo($path, PATHINFO_EXTENSION)
        );

        $body = (string) file_get_contents($path);
        @unlink($path);

        return (new Response($body, 200))
            ->header('Content-Type', $exporter->mimeType())
            ->header('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->header('Content-Length', (string) strlen($body))
            // Never sniff a downloaded report as something executable.
            ->header('X-Content-Type-Options', 'nosniff');
    }

    /** Queue a large report for the CLI worker. */
    private function queue(array $params, string $format, int $estimate): Response
    {
        $uid = Uid::generate();

        $this->db->write()->prepare(
            // Column names checked against the live schema, not from memory —
            // the table uses report_type and finished_at, not type/completed_at.
            'INSERT INTO report_jobs
                (uid, tenant_id, requested_by, report_type, format, parameters, status, expires_at)
             VALUES
                (:uid, :tenant_id, :requested_by, :report_type, :format, :parameters, "queued",
                 DATE_ADD(NOW(), INTERVAL 48 HOUR))'
        )->execute([
            ':uid'          => $uid,
            ':tenant_id'    => $this->tenant->id(),
            ':requested_by' => $this->tenant->userId(),
            ':report_type'  => 'monthly_register',
            ':format'       => $format,
            ':parameters'   => json_encode($params),
        ]);

        // Queue the actual work. Writing the report_jobs row alone would leave
        // the job visible in the UI and never processed — an API that promises
        // a background report and never delivers one is worse than an API that
        // refuses outright.
        (new \App\Services\Queue\DatabaseQueue($this->db, $this->logger))->push(
            'report.generate',
            ['report_job_uid' => $uid],
            $this->tenant->id(),
            'reports',
        );

        return ApiResponse::success([
            'job_uid'        => $uid,
            'status'         => 'queued',
            'estimated_rows' => $estimate,
        ], 'This report is large, so it is being prepared in the background. '
         . 'You will be notified when it is ready to download.', [], 202);
    }

    public function jobStatus(Request $request): Response
    {
        $stmt = $this->db->read()->prepare(
            'SELECT uid, report_type, format, status, progress, row_count,
                    error_message, created_at, finished_at, expires_at
               FROM report_jobs
              WHERE tenant_id = :tenant_id AND uid = :uid
                AND (requested_by = :user_id OR :school_wide = 1) LIMIT 1'
        );

        $stmt->execute([
            ':tenant_id' => $this->tenant->id(),
            ':uid'       => (string) $request->route('uid'),
            ':user_id'   => $this->tenant->userId(),
            ':school_wide' => (int) $this->tenant->can('report.view'),
        ]);

        $job = $stmt->fetch();

        if ($job === false) {
            throw new \App\Exceptions\NotFoundException('Resource not found.');
        }

        return ApiResponse::success($job, 'Job status loaded.');
    }

    /**
     * Download a completed report.
     *
     * The file lives OUTSIDE the web root and is only ever reachable through
     * this method, which re-checks the tenant and the requester before
     * streaming a byte. The path comes from the database, and is
     * realpath()-verified to sit inside the storage root — a stored path is
     * still user-adjacent data, and "the database said so" is not a substitute
     * for checking.
     */
    public function download(Request $request): Response
    {
        if (!$this->tenant->can('report.export')) {
            throw new \App\Exceptions\AuthorizationException('You cannot export reports.');
        }
        $stmt = $this->db->read()->prepare(
            'SELECT j.status, j.requested_by, f.storage_path, f.original_name,
                    f.mime_type, f.file_size, f.id AS file_id
               FROM report_jobs j
          LEFT JOIN file_storage f ON f.id = j.file_id AND f.tenant_id = j.tenant_id
              WHERE j.tenant_id = :tenant_id AND j.uid = :uid
              LIMIT 1'
        );

        $stmt->execute([
            ':tenant_id' => $this->tenant->id(),
            ':uid'       => (string) $request->route('uid'),
        ]);

        $job = $stmt->fetch();

        if ($job === false) {
            throw new \App\Exceptions\NotFoundException('Resource not found.');
        }

        // Only the requester, or someone with school-wide report access, may
        // collect it. A queued export is a whole class's data in one file.
        if ((int) $job['requested_by'] !== $this->tenant->userId()
            && !$this->tenant->can('report.view')) {
            throw new \App\Exceptions\NotFoundException('Resource not found.');
        }

        if ($job['status'] !== 'completed' || $job['storage_path'] === null) {
            return ApiResponse::error(
                'This report is not ready yet. Current status: ' . $job['status'] . '.',
                409
            );
        }

        $path = base_path((string) $job['storage_path']);
        $real = realpath($path);
        $root = realpath(base_path('storage/app'));

        // Containment check: a stored path that resolves outside the storage
        // root is either corruption or an attack, and either way is not served.
        if ($real === false || $root === false || !str_starts_with($real, $root)) {
            $this->logger->critical('Report path escaped the storage root', [
                'stored_path' => $job['storage_path'],
            ]);

            throw new \App\Exceptions\NotFoundException('Resource not found.');
        }

        $this->db->write()->prepare(
            'UPDATE file_storage
                SET download_count = download_count + 1, last_accessed_at = NOW()
              WHERE id = :id'
        )->execute([':id' => $job['file_id']]);

        return (new Response((string) file_get_contents($real), 200))
            ->header('Content-Type', (string) $job['mime_type'])
            ->header('Content-Disposition',
                'attachment; filename="' . basename((string) $job['original_name']) . '"')
            ->header('Content-Length', (string) $job['file_size'])
            ->header('X-Content-Type-Options', 'nosniff');
    }
}
