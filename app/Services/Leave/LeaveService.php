<?php

declare(strict_types=1);

namespace App\Services\Leave;

use App\Core\Database;
use App\Core\Logger;
use App\Exceptions\AuthorizationException;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Services\Attendance\WorkingDayService;
use App\Services\Notification\NotificationDispatcher;
use App\Services\Rbac\AuthorizationService;
use App\Services\Tenant\TenantContext;
use App\Support\Uid;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * LEAVE — AND ITS LINK TO ATTENDANCE.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * The interaction that matters, and the one most systems get wrong:
 *
 *     Approving leave must CHANGE the attendance already recorded.
 *
 * A child is marked absent on Tuesday. On Thursday the parent's leave request
 * is approved. If the Tuesday record still says "absent", the percentage the
 * parent sees contradicts the approval they were just given — and the school
 * gets a phone call it cannot answer.
 *
 * So approval rewrites the affected records to `leave`, and because those
 * records were already finalised, every rewrite goes through the SAME
 * append-only correction trail a manual correction uses. The audit log does not
 * care whether a human or a workflow made the change; it records both
 * identically, with `leave request approved` as the reason.
 *
 * WHAT APPROVAL DOES NOT DO: it never CREATES attendance records. If nobody
 * marked the register that day, approving leave leaves nothing behind — the
 * denominator is built from sessions that actually happened, and inventing
 * rows for unmarked days would corrupt it.
 */
final class LeaveService
{
    private const TYPES = ['sick', 'casual', 'emergency', 'planned', 'medical',
                           'maternity', 'bereavement', 'other'];

    public function __construct(
        private readonly Database $db,
        private readonly TenantContext $tenant,
        private readonly AuthorizationService $authorization,
        private readonly WorkingDayService $workingDays,
        private readonly Logger $logger,
        private readonly ?NotificationDispatcher $notifications = null,
    ) {}

    /**
     * Submit a leave request.
     *
     * $studentUid is supplied when a PARENT applies on behalf of a child. A
     * student applying for themselves omits it, and a faculty member applying
     * for themselves omits it too — the applicant is always derived from the
     * authenticated user, never from the payload.
     */
    public function apply(string $fromDate, string $toDate, string $reason,
                          string $leaveType = 'casual', ?string $studentUid = null): array
    {
        if (!in_array($leaveType, self::TYPES, true)) {
            throw (new ValidationException('That leave type is not valid.'))
                ->withErrors(['leave_type' => ['Must be one of: ' . implode(', ', self::TYPES) . '.']]);
        }

        $reason = trim($reason);

        if (mb_strlen($reason) < 5) {
            throw (new ValidationException('A reason is required.'))
                ->withErrors(['reason' => ['Please explain the reason for this leave.']]);
        }

        $this->assertDateRange($fromDate, $toDate);

        [$applicantType, $applicantId, $onBehalf] = $this->resolveApplicant($studentUid);

        $this->assertNoOverlap($applicantType, $applicantId, $fromDate, $toDate);

        // Non-working days are excluded, so a Friday-to-Monday request over a
        // weekend counts as two days, not four. Schools count leave in working
        // days, and a total that disagrees with the calendar erodes trust in
        // every other number the system produces.
        $totalDays = $this->workingDays->countWorkingDays($fromDate, $toDate);

        if ($totalDays === 0) {
            throw (new ValidationException('That date range contains no working days.'))
                ->withErrors(['from_date' => ['The whole range is holidays or weekends.']]);
        }

        $uid = Uid::generate();

        $this->db->transaction(function (\PDO $pdo) use (
            $uid, $applicantType, $applicantId, $onBehalf, $leaveType,
            $fromDate, $toDate, $totalDays, $reason
        ): void {
            $pdo->prepare(
                'INSERT INTO leave_requests
                    (uid, tenant_id, academic_year_id, applicant_type, applicant_id, submitted_by,
                     on_behalf, leave_type, from_date, to_date, total_days, reason, status)
                 VALUES
                    (:uid, :tenant_id, :year_id, :applicant_type, :applicant_id, :submitted_by,
                     :on_behalf, :leave_type, :from_date, :to_date, :total_days, :reason, "pending")'
            )->execute([
                ':uid'            => $uid,
                ':tenant_id'      => $this->tenant->id(),
                ':year_id'        => $this->tenant->academicYearId(),
                ':applicant_type' => $applicantType,
                ':applicant_id'   => $applicantId,
                ':submitted_by'   => $this->tenant->userId(),
                ':on_behalf'      => $onBehalf ? 1 : 0,
                ':leave_type'     => $leaveType,
                ':from_date'      => $fromDate,
                ':to_date'        => $toDate,
                ':total_days'     => $totalDays,
                ':reason'         => $reason,
            ]);

            $this->history((int) $pdo->lastInsertId(), 'submitted', null, 'pending', $pdo);
        });

        $this->logger->info('Leave requested', [
            'uid' => $uid, 'type' => $applicantType, 'days' => $totalDays,
        ] + $this->tenant->toLogContext());

        return ['uid' => $uid, 'total_days' => $totalDays, 'status' => 'pending'];
    }

    /**
     * Approve leave, and reconcile the attendance already recorded.
     *
     * @return array{uid:string,status:string,attendance_updated:int}
     */
    public function approve(string $uid, ?string $note = null): array
    {
        $request = $this->findOrFail($uid);

        if (!$this->tenant->can('leave.approve')) {
            throw new AuthorizationException('You do not have permission to approve leave.');
        }

        if ($request['status'] !== 'pending') {
            throw new ConflictException(
                "This request has already been {$request['status']} and cannot be approved again."
            );
        }

        // Nobody approves their own leave, whatever permissions they hold.
        if ((int) $request['submitted_by'] === $this->tenant->userId()) {
            throw new AuthorizationException('You cannot approve your own leave request.');
        }

        return $this->db->transaction(function (\PDO $pdo) use ($request, $note): array {
            $pdo->prepare(
                'UPDATE leave_requests
                    SET status = "approved", decided_by = :decided_by, decided_at = NOW(),
                        decision_note = :note
                  WHERE tenant_id = :tenant_id AND id = :id'
            )->execute([
                ':decided_by' => $this->tenant->userId(),
                ':note'       => $note,
                ':tenant_id'  => $this->tenant->id(),
                ':id'         => $request['id'],
            ]);

            $this->history((int) $request['id'], 'approved', 'pending', 'approved', $pdo, $note);

            $updated = 0;

            if ((bool) $request['affects_attendance'] && $request['applicant_type'] === 'student') {
                $updated = $this->syncAttendance($pdo, $request);
            }

            $this->logger->info('Leave approved', [
                'uid'                => $request['uid'],
                'attendance_updated' => $updated,
            ] + $this->tenant->toLogContext());

            $this->notifyDecision($request, 'leave.approved', 'Leave approved', sprintf(
                'Leave from %s to %s has been approved.%s',
                $request['from_date'],
                $request['to_date'],
                $updated > 0
                    ? ' The attendance register has been updated for those dates.'
                    : ''
            ));

            return [
                'uid'                => $request['uid'],
                'status'             => 'approved',
                'attendance_updated' => $updated,
            ];
        });
    }

    public function reject(string $uid, string $note): array
    {
        $request = $this->findOrFail($uid);

        if (!$this->tenant->can('leave.reject') && !$this->tenant->can('leave.approve')) {
            throw new AuthorizationException('You do not have permission to decide leave requests.');
        }

        if ($request['status'] !== 'pending') {
            throw new ConflictException("This request has already been {$request['status']}.");
        }

        if (trim($note) === '') {
            // A rejection without a reason is the fastest way to make staff
            // stop using the system.
            throw (new ValidationException('A reason is required when rejecting leave.'))
                ->withErrors(['note' => ['Explain why this request is being rejected.']]);
        }

        $this->db->transaction(function (\PDO $pdo) use ($request, $note): void {
            $pdo->prepare(
                'UPDATE leave_requests
                    SET status = "rejected", decided_by = :decided_by, decided_at = NOW(),
                        decision_note = :note
                  WHERE tenant_id = :tenant_id AND id = :id'
            )->execute([
                ':decided_by' => $this->tenant->userId(),
                ':note'       => $note,
                ':tenant_id'  => $this->tenant->id(),
                ':id'         => $request['id'],
            ]);

            $this->history((int) $request['id'], 'rejected', 'pending', 'rejected', $pdo, $note);

            $this->notifyDecision($request, 'leave.rejected', 'Leave rejected', sprintf(
                "Leave from %s to %s was not approved.\n\nReason: %s",
                $request['from_date'],
                $request['to_date'],
                $note
            ));
        });

        // Deliberately does NOT touch attendance. A rejected request leaves the
        // register exactly as the teacher marked it.
        return ['uid' => $request['uid'], 'status' => 'rejected'];
    }

    /** Cancel a request. Only the submitter, and only while pending. */
    public function cancel(string $uid): array
    {
        $request = $this->findOrFail($uid);

        if ((int) $request['submitted_by'] !== $this->tenant->userId()
            && !$this->tenant->can('leave.approve')) {
            throw new AuthorizationException('You can only cancel your own leave requests.');
        }

        if ($request['status'] !== 'pending') {
            throw new ConflictException(
                "This request has already been {$request['status']} and cannot be cancelled."
            );
        }

        $this->db->transaction(function (\PDO $pdo) use ($request): void {
            $pdo->prepare(
                'UPDATE leave_requests SET status = "cancelled", cancelled_at = NOW()
                  WHERE tenant_id = :tenant_id AND id = :id'
            )->execute([':tenant_id' => $this->tenant->id(), ':id' => $request['id']]);

            $this->history((int) $request['id'], 'cancelled', 'pending', 'cancelled', $pdo);
        });

        return ['uid' => $request['uid'], 'status' => 'cancelled'];
    }

    public function history(int $leaveId, string $action, ?string $from, ?string $to,
                            ?\PDO $pdo = null, ?string $note = null): void
    {
        $connection = $pdo ?? $this->db->write();

        $connection->prepare(
            'INSERT INTO leave_history
                (tenant_id, leave_request_id, action, from_status, to_status, actor_id, note)
             VALUES (:tenant_id, :leave_id, :action, :from_status, :to_status, :actor_id, :note)'
        )->execute([
            ':tenant_id'   => $this->tenant->id(),
            ':leave_id'    => $leaveId,
            ':action'      => $action,
            ':from_status' => $from,
            ':to_status'   => $to,
            ':actor_id'    => $this->tenant->userId(),
            ':note'        => $note,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────

    /**
     * Tell the person who submitted the request what was decided.
     *
     * The SUBMITTER is notified, not the applicant — those differ when a parent
     * applies for a child, and the parent is the one waiting for an answer. The
     * child gets nothing, which is the correct default: a rejection is a
     * conversation for the adults.
     */
    private function notifyDecision(array $request, string $type, string $title, string $body): void
    {
        if ($this->notifications === null) {
            return;
        }

        $stmt = $this->db->read()->prepare(
            "SELECT id, email, CONCAT(first_name, ' ', COALESCE(last_name, '')) AS name
               FROM users
              WHERE tenant_id = :tenant_id AND id = :user_id AND status = 'active'
                AND deleted_at IS NULL
              LIMIT 1"
        );

        $stmt->execute([
            ':tenant_id' => $this->tenant->id(),
            ':user_id'   => $request['submitted_by'],
        ]);

        $user = $stmt->fetch();

        if ($user === false) {
            return;   // submitter deactivated since — nothing to notify
        }

        $this->notifications->send(
            $this->tenant->id(),
            (int) $user['id'],
            $type,
            $title,
            $body,
            '/leave/' . $request['uid'],
            ['leave_uid' => $request['uid']],
            (string) $user['email'],
            trim((string) $user['name']),
        );
    }

    /**
     * Rewrite attendance in the approved range to `leave`.
     *
     * Only records that ALREADY EXIST are touched — approval never invents a
     * row for a day nobody marked. Each rewrite writes an attendance_corrections
     * row, so the trail is identical to a manual correction and a parent
     * disputing a figure months later gets the same answer either way.
     */
    private function syncAttendance(\PDO $pdo, array $request): int
    {
        $stmt = $pdo->prepare(
            "SELECT id, session_id, student_id, status, minutes_late, attendance_date
               FROM attendance_records
              WHERE tenant_id = :tenant_id
                AND student_id = :student_id
                AND attendance_date BETWEEN :from_date AND :to_date
                AND status <> 'leave'"
        );

        $stmt->execute([
            ':tenant_id'  => $this->tenant->id(),
            ':student_id' => $request['applicant_id'],
            ':from_date'  => $request['from_date'],
            ':to_date'    => $request['to_date'],
        ]);

        $records = $stmt->fetchAll();

        if ($records === []) {
            return 0;
        }

        $update = $pdo->prepare(
            "UPDATE attendance_records
                SET status = 'leave', weight = 0.00, minutes_late = NULL,
                    leave_request_id = :leave_id, is_corrected = 1,
                    corrected_by = :corrected_by, corrected_at = NOW()
              WHERE tenant_id = :tenant_id AND id = :id"
        );

        $trail = $pdo->prepare(
            'INSERT INTO attendance_corrections
                (uid, tenant_id, record_id, session_id, student_id,
                 old_status, new_status, old_minutes_late, new_minutes_late,
                 reason, corrected_by, days_after_event)
             VALUES
                (:uid, :tenant_id, :record_id, :session_id, :student_id,
                 :old_status, "leave", :old_minutes, NULL,
                 :reason, :corrected_by, :days_after)'
        );

        $sessions = [];

        foreach ($records as $record) {
            $update->execute([
                ':leave_id'     => $request['id'],
                ':corrected_by' => $this->tenant->userId(),
                ':tenant_id'    => $this->tenant->id(),
                ':id'           => $record['id'],
            ]);

            $trail->execute([
                ':uid'          => Uid::generate(),
                ':tenant_id'    => $this->tenant->id(),
                ':record_id'    => $record['id'],
                ':session_id'   => $record['session_id'],
                ':student_id'   => $record['student_id'],
                ':old_status'   => $record['status'],
                ':old_minutes'  => $record['minutes_late'],
                ':reason'       => 'Leave request ' . $request['uid'] . ' approved',
                ':corrected_by' => $this->tenant->userId(),
                ':days_after'   => max(0, (int) (new \DateTimeImmutable($record['attendance_date']))
                    ->diff(new \DateTimeImmutable('today'))->days),
            ]);

            $sessions[(int) $record['session_id']] = true;
        }

        // Keep each affected session's cached counts honest.
        foreach (array_keys($sessions) as $sessionId) {
            $pdo->prepare(
                "UPDATE attendance_sessions s
                    SET present_count  = (SELECT COUNT(*) FROM attendance_records r
                                           WHERE r.session_id = s.id AND r.status = 'present'),
                        absent_count   = (SELECT COUNT(*) FROM attendance_records r
                                           WHERE r.session_id = s.id AND r.status = 'absent'),
                        leave_count    = (SELECT COUNT(*) FROM attendance_records r
                                           WHERE r.session_id = s.id AND r.status = 'leave'),
                        late_count     = (SELECT COUNT(*) FROM attendance_records r
                                           WHERE r.session_id = s.id AND r.status = 'late'),
                        half_day_count = (SELECT COUNT(*) FROM attendance_records r
                                           WHERE r.session_id = s.id AND r.status = 'half_day'),
                        status = 'corrected'
                  WHERE s.tenant_id = :tenant_id AND s.id = :session_id"
            )->execute([':tenant_id' => $this->tenant->id(), ':session_id' => $sessionId]);
        }

        return count($records);
    }

    /**
     * Work out who this request is for.
     *
     * The applicant is derived from the AUTHENTICATED USER, never from the
     * payload. A parent may name a child, and that link is verified against
     * parent_students — including the `can_apply_leave` flag, because a school
     * may link a second guardian for visibility without giving them authority.
     *
     * @return array{0:string,1:int,2:bool}
     */
    private function resolveApplicant(?string $studentUid): array
    {
        if ($studentUid !== null) {
            if (!$this->tenant->can('leave.apply.children')) {
                throw new AuthorizationException('You cannot apply for leave on behalf of someone else.');
            }

            $guardianId = $this->authorization->guardianIdForUser($this->tenant->userId());

            if ($guardianId === null) {
                throw new AuthorizationException('No guardian profile is linked to your account.');
            }

            $stmt = $this->db->read()->prepare(
                'SELECT s.id, ps.can_apply_leave
                   FROM students s
                   JOIN parent_students ps
                     ON ps.student_id = s.id AND ps.tenant_id = s.tenant_id
                  WHERE s.tenant_id = :tenant_id AND s.uid = :uid AND ps.guardian_id = :guardian_id
                  LIMIT 1'
            );

            $stmt->execute([
                ':tenant_id'   => $this->tenant->id(),
                ':uid'         => $studentUid,
                ':guardian_id' => $guardianId,
            ]);

            $row = $stmt->fetch();

            // 404, not 403 — a 403 would confirm the child exists at this school.
            if ($row === false) {
                throw new NotFoundException('Resource not found.');
            }

            if (!(bool) $row['can_apply_leave']) {
                throw new AuthorizationException(
                    'You are not authorised to apply for leave for this student.'
                );
            }

            return ['student', (int) $row['id'], true];
        }

        $studentId = $this->authorization->studentIdForUser($this->tenant->userId());

        if ($studentId !== null) {
            return ['student', $studentId, false];
        }

        $facultyId = $this->authorization->facultyIdForUser($this->tenant->userId());

        if ($facultyId !== null) {
            return ['faculty', $facultyId, false];
        }

        throw new AuthorizationException('Your account cannot apply for leave.');
    }

    private function assertDateRange(string $from, string $to): void
    {
        $start = \DateTimeImmutable::createFromFormat('Y-m-d', $from);
        $end   = \DateTimeImmutable::createFromFormat('Y-m-d', $to);

        if ($start === false || $end === false
            || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to) {
            throw (new ValidationException('The leave dates are not valid.'))
                ->withErrors(['from_date' => ['Use the format YYYY-MM-DD.']]);
        }

        if ($end < $start) {
            throw (new ValidationException('The end date cannot be before the start date.'))
                ->withErrors(['to_date' => ['This date is before the start date.']]);
        }

        if ($start->diff($end)->days > 180) {
            throw (new ValidationException('A single leave request cannot exceed 180 days.'))
                ->withErrors(['to_date' => ['Split long absences into separate requests.']]);
        }
    }

    /**
     * Refuse an overlapping request.
     *
     * Two approved requests covering the same day would each try to rewrite the
     * same attendance record, and the leave balance would double-count.
     */
    private function assertNoOverlap(string $type, int $applicantId, string $from, string $to): void
    {
        $stmt = $this->db->read()->prepare(
            "SELECT uid FROM leave_requests
              WHERE tenant_id = :tenant_id
                AND applicant_type = :applicant_type
                AND applicant_id = :applicant_id
                AND status IN ('pending', 'approved')
                AND from_date <= :to_date
                AND to_date >= :from_date
              LIMIT 1"
        );

        $stmt->execute([
            ':tenant_id'      => $this->tenant->id(),
            ':applicant_type' => $type,
            ':applicant_id'   => $applicantId,
            ':to_date'        => $to,
            ':from_date'      => $from,
        ]);

        if ($stmt->fetchColumn() !== false) {
            throw new ConflictException(
                'There is already a pending or approved leave request covering these dates.'
            );
        }
    }

    private function findOrFail(string $uid): array
    {
        $stmt = $this->db->read()->prepare(
            'SELECT * FROM leave_requests
              WHERE tenant_id = :tenant_id AND uid = :uid LIMIT 1'
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':uid' => $uid]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw new NotFoundException('Resource not found.');
        }

        return $row;
    }
}
