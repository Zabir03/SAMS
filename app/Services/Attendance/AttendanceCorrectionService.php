<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Exceptions\AuthorizationException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Services\Rbac\AuthorizationService;
use App\Services\Tenant\TenantContext;
use App\Support\Uid;

/**
 * Correcting a finalised attendance record.
 *
 * This is the operation most open to abuse in the entire system — it changes
 * history — so it carries the most constraints:
 *
 *   * a separate permission (`attendance.correct`), NOT granted to faculty by
 *     default; a school must switch it on deliberately
 *   * a time window: corrections more than N days after the fact are refused
 *     unless the caller can approve them. "I'll fix last term" is exactly the
 *     pattern that makes attendance data meaningless
 *   * a MANDATORY reason. A correction without one is not accepted
 *   * the original value is never overwritten silently — every change writes an
 *     append-only attendance_corrections row recording old, new, who and why
 *   * days_after_event is stored, which quietly surfaces the teacher who
 *     routinely "corrects" absences three weeks later
 *
 * A parent may dispute a mark months afterwards. Without this trail you cannot
 * answer who changed it or why, and an unexplained change is worse than no
 * system at all.
 */
final class AttendanceCorrectionService
{
    private const STATUSES = ['present', 'absent', 'leave', 'half_day', 'late'];

    public function __construct(
        private readonly Database $db,
        private readonly TenantContext $tenant,
        private readonly AuthorizationService $authorization,
        private readonly Logger $logger,
    ) {}

    /**
     * @return array{record_uid:string,old_status:string,new_status:string}
     */
    public function correct(string $recordUid, string $newStatus, string $reason,
                            ?int $minutesLate = null): array
    {
        if (!in_array($newStatus, self::STATUSES, true)) {
            throw (new ValidationException('That attendance status is not valid.'))
                ->withErrors(['status' => ['Must be one of: ' . implode(', ', self::STATUSES) . '.']]);
        }

        $reason = trim($reason);

        if (mb_strlen($reason) < 5) {
            throw (new ValidationException('A reason is required for every correction.'))
                ->withErrors(['reason' => ['Explain why this record is being changed (at least 5 characters).']]);
        }

        $record = $this->findRecord($recordUid);

        if ($record === null) {
            throw new NotFoundException('Resource not found.');
        }

        if (!$this->tenant->can('attendance.correct')) {
            throw new AuthorizationException(
                'You do not have permission to correct attendance. Ask your school administrator.'
            );
        }

        // Stage two: a teacher may correct only their own assigned class.
        $facultyId = $this->authorization->facultyIdForUser($this->tenant->userId());

        if ($facultyId !== null) {
            $this->authorization->assertFacultyIsAssigned(
                $facultyId,
                (int) $record['class_id'],
                (int) $record['section_id'],
                $record['subject_id'] === null ? null : (int) $record['subject_id']
            );
        }

        $daysAfter = $this->daysSince((string) $record['attendance_date']);
        $window    = (int) Env::get('ATTENDANCE_CORRECTION_DAYS', 7);

        if ($daysAfter > $window && !$this->tenant->can('attendance.correct.approve')) {
            throw new AuthorizationException(sprintf(
                'This record is %d days old. Corrections after %d days need an administrator.',
                $daysAfter,
                $window
            ));
        }

        if ($record['status'] === $newStatus) {
            throw (new ValidationException('That record already has this status.'))
                ->withErrors(['status' => ['No change was requested.']]);
        }

        return $this->db->transaction(function (\PDO $pdo) use (
            $record, $newStatus, $reason, $minutesLate, $daysAfter
        ): array {
            $oldStatus = (string) $record['status'];

            $pdo->prepare(
                'UPDATE attendance_records
                    SET status = :status, minutes_late = :minutes, weight = :weight,
                        is_corrected = 1, corrected_by = :corrected_by, corrected_at = NOW()
                  WHERE tenant_id = :tenant_id AND id = :id'
            )->execute([
                ':status'       => $newStatus,
                ':minutes'      => $newStatus === 'late' ? ($minutesLate ?? 0) : null,
                ':weight'       => $this->weightFor($newStatus),
                ':corrected_by' => $this->tenant->userId(),
                ':tenant_id'    => $this->tenant->id(),
                ':id'           => $record['id'],
            ]);

            // Append-only. The original value survives regardless of what
            // happens to the record afterwards.
            $pdo->prepare(
                'INSERT INTO attendance_corrections
                    (uid, tenant_id, record_id, session_id, student_id,
                     old_status, new_status, old_minutes_late, new_minutes_late,
                     reason, corrected_by, days_after_event)
                 VALUES
                    (:uid, :tenant_id, :record_id, :session_id, :student_id,
                     :old_status, :new_status, :old_minutes, :new_minutes,
                     :reason, :corrected_by, :days_after)'
            )->execute([
                ':uid'          => Uid::generate(),
                ':tenant_id'    => $this->tenant->id(),
                ':record_id'    => $record['id'],
                ':session_id'   => $record['session_id'],
                ':student_id'   => $record['student_id'],
                ':old_status'   => $oldStatus,
                ':new_status'   => $newStatus,
                ':old_minutes'  => $record['minutes_late'],
                ':new_minutes'  => $newStatus === 'late' ? ($minutesLate ?? 0) : null,
                ':reason'       => $reason,
                ':corrected_by' => $this->tenant->userId(),
                ':days_after'   => $daysAfter,
            ]);

            // Keep the session's cached counts honest.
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
            )->execute([
                ':tenant_id'  => $this->tenant->id(),
                ':session_id' => $record['session_id'],
            ]);

            $this->logger->info('Attendance corrected', [
                'record_id'  => $record['id'],
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'days_after' => $daysAfter,
            ] + $this->tenant->toLogContext());

            return [
                'record_uid' => $record['uid'],
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
            ];
        });
    }

    /** The correction trail for one record. */
    public function history(string $recordUid): array
    {
        $record = $this->findRecord($recordUid);

        if ($record === null || !$this->authorization->canViewStudent((int) $record['student_id'], 'attendance.view')) {
            throw new NotFoundException('Resource not found.');
        }

        $stmt = $this->db->read()->prepare(
            "SELECT c.uid, c.old_status, c.new_status, c.reason, c.days_after_event, c.created_at,
                    CONCAT(u.first_name, ' ', COALESCE(u.last_name, '')) AS corrected_by
               FROM attendance_corrections c
               JOIN users u ON u.id = c.corrected_by AND u.tenant_id = c.tenant_id
              WHERE c.tenant_id = :tenant_id AND c.record_id = :record_id
           ORDER BY c.created_at DESC"
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':record_id' => $record['id']]);

        return $stmt->fetchAll();
    }

    /** Tenant-scoped lookup joined to its session for the authorization check. */
    private function findRecord(string $uid): ?array
    {
        $stmt = $this->db->read()->prepare(
            'SELECT r.id, r.uid, r.session_id, r.student_id, r.status, r.minutes_late,
                    r.attendance_date, r.subject_id,
                    s.class_id, s.section_id, s.locked_at
               FROM attendance_records r
               JOIN attendance_sessions s
                 ON s.id = r.session_id AND s.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id AND r.uid = :uid
              LIMIT 1'
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':uid' => $uid]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    private function daysSince(string $date): int
    {
        $then = new \DateTimeImmutable($date);
        $now  = new \DateTimeImmutable('today');

        return max(0, (int) $then->diff($now)->days);
    }

    private function weightFor(string $status): float
    {
        return match ($status) {
            'present', 'late' => 1.00,
            'half_day'        => 0.50,
            default           => 0.00,
        };
    }
}
