<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Exceptions\NotFoundException;
use App\Services\Attendance\AttendanceCalculationService;
use App\Services\Attendance\AttendanceCorrectionService;
use App\Services\Attendance\AttendanceMarkingService;
use App\Services\Rbac\AuthorizationService;
use App\Services\Tenant\TenantContext;
use App\Support\ApiResponse;

/**
 * Attendance endpoints.
 *
 * Public uids in, internal ids resolved here, never exposed back out. Every
 * resolution is tenant-scoped, so a class or section uid from another school is
 * a 404 before any attendance logic runs.
 */
final class AttendanceController
{
    public function __construct(
        private readonly AttendanceMarkingService $marking,
        private readonly AttendanceCalculationService $calculation,
        private readonly AttendanceCorrectionService $corrections,
        private readonly AuthorizationService $authorization,
        private readonly TenantContext $tenant,
        private readonly Database $db,
    ) {}

    /** The marking screen: roster plus anything already recorded. */
    public function roster(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'class_uid'   => 'required|string|uid',
            'section_uid' => 'required|string|uid',
            'date'        => 'required|date_format:Y-m-d',
            'subject_uid' => 'nullable|string|uid',
            'period_no'   => 'nullable|int|min:1|max:20',
        ])->validate();

        return ApiResponse::success(
            $this->marking->roster(
                $this->resolve('classes', $data['class_uid']),
                $this->resolve('sections', $data['section_uid']),
                $data['date'],
                isset($data['subject_uid']) ? $this->resolve('subjects', $data['subject_uid']) : null,
                isset($data['period_no']) ? (int) $data['period_no'] : null,
            ),
            'Roster loaded.'
        );
    }

    public function mark(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'class_uid'        => 'required|string|uid',
            'section_uid'      => 'required|string|uid',
            'date'             => 'required|date_format:Y-m-d',
            'entries'          => 'required|array',
            'subject_uid'      => 'nullable|string|uid',
            'period_no'        => 'nullable|int|min:1|max:20',
            'override_holiday' => 'nullable|bool',
            'override_reason'  => 'nullable|string|max:255',
        ])->validate();

        $result = $this->marking->mark(
            $this->resolve('classes', $data['class_uid']),
            $this->resolve('sections', $data['section_uid']),
            $data['date'],
            $data['entries'],
            isset($data['subject_uid']) ? $this->resolve('subjects', $data['subject_uid']) : null,
            isset($data['period_no']) ? (int) $data['period_no'] : null,
            (bool) ($data['override_holiday'] ?? false),
            $data['override_reason'] ?? null,
        );

        return ApiResponse::created($result, 'Attendance marked successfully.');
    }

    public function correct(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'status'       => 'required|string|in:present,absent,leave,half_day,late',
            'reason'       => 'required|string|min:5|max:500',
            'minutes_late' => 'nullable|int|min:0|max:600',
        ])->validate();

        return ApiResponse::success(
            $this->corrections->correct(
                (string) $request->route('uid'),
                $data['status'],
                $data['reason'],
                isset($data['minutes_late']) ? (int) $data['minutes_late'] : null,
            ),
            'Attendance corrected. The change has been recorded.'
        );
    }

    public function history(Request $request): Response
    {
        return ApiResponse::success(
            $this->corrections->history((string) $request->route('uid')),
            'Correction history loaded.'
        );
    }

    /**
     * A student's attendance summary.
     *
     * Reuses AuthorizationService::canViewStudent(), so a parent sees their
     * child, a teacher their assigned students, a student themselves — and
     * anybody else gets a 404 rather than a 403, because a 403 would confirm
     * the student exists.
     */
    public function studentSummary(Request $request): Response
    {
        $uid = (string) $request->route('uid');

        $stmt = $this->db->read()->prepare(
            'SELECT id FROM students
              WHERE tenant_id = :tenant_id AND uid = :uid AND deleted_at IS NULL LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $this->tenant->id(), ':uid' => $uid]);
        $studentId = $stmt->fetchColumn();

        if ($studentId === false || !$this->authorization->canViewStudent((int) $studentId, 'attendance.view')) {
            throw new NotFoundException('Resource not found.');
        }

        $from = $request->query('from');
        $to   = $request->query('to');

        return ApiResponse::success([
            'overall'      => $this->calculation->forStudent((int) $studentId, $from, $to),
            'subject_wise' => $this->calculation->subjectWiseForStudent((int) $studentId, $from, $to),
        ], 'Attendance summary loaded.');
    }

    /** Students below the attendance threshold. */
    public function defaulters(Request $request): Response
    {
        $threshold = (float) ($request->query('threshold') ?? 75);

        return ApiResponse::success(
            $this->calculation->defaulters(
                $threshold,
                $request->query('section_uid')
                    ? $this->resolve('sections', (string) $request->query('section_uid'))
                    : null,
                $request->query('from'),
                $request->query('to'),
            ),
            'Defaulter list generated.'
        );
    }

    /**
     * Resolve a public uid to an internal id, scoped to this tenant.
     *
     * The table name comes from a fixed literal at every call site, never from
     * user input — an interpolated identifier is the one place a prepared
     * statement cannot protect you.
     */
    private function resolve(string $table, string $uid): int
    {
        if (!in_array($table, ['classes', 'sections', 'subjects'], true)) {
            throw new \LogicException("Refusing to resolve against '{$table}'.");
        }

        $stmt = $this->db->read()->prepare(
            "SELECT id FROM `{$table}` WHERE tenant_id = :tenant_id AND uid = :uid
              AND deleted_at IS NULL LIMIT 1"
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':uid' => $uid]);
        $id = $stmt->fetchColumn();

        if ($id === false) {
            throw new NotFoundException('Resource not found.');
        }

        return (int) $id;
    }
}
