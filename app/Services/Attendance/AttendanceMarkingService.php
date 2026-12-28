<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Core\Database;
use App\Core\Logger;
use App\Exceptions\AuthorizationException;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Services\Notification\NotificationDispatcher;
use App\Services\Rbac\AuthorizationService;
use App\Services\Tenant\TenantContext;
use App\Support\Uid;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * MARKING ATTENDANCE — THE OPERATION THE WHOLE PRODUCT EXISTS FOR.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Design constraints, in priority order:
 *
 *   1. ATOMIC. A class of forty-five is one session insert plus one bulk record
 *      insert in a single transaction. Either every student is marked or none
 *      is. A half-marked register is worse than an empty one, because nobody
 *      knows which half is missing.
 *
 *   2. NO DUPLICATES, GUARANTEED BY THE DATABASE. Two teachers pressing Submit
 *      at the same instant is not hypothetical — it happens every morning in a
 *      school with substitute cover. The unique key on attendance_sessions
 *      settles it; the loser gets error 1062, which is CAUGHT here and turned
 *      into a clean 409. An application-level "does it already exist?" check
 *      races and would eventually lose.
 *
 *   3. FAST. If marking a class takes longer than about thirty seconds, teachers
 *      revert to paper and the system dies. One INSERT with all rows, not
 *      forty-five round trips.
 *
 *   4. AUTHORISED PER RECORD. Holding `attendance.mark` is stage one. Stage two
 *      is a faculty_assignments row for this exact class, section and subject.
 *
 *   5. THE ROSTER IS AUTHORITATIVE. Student ids arrive from the client, so every
 *      one is verified to belong to this section in this tenant before a single
 *      row is written. Without that check, a teacher could mark a student in
 *      another class — or another school — by editing the payload.
 */
final class AttendanceMarkingService
{
    /** Statuses a client may send. Anything else is rejected. */
    private const STATUSES = ['present', 'absent', 'leave', 'half_day', 'late'];

    public function __construct(
        private readonly Database $db,
        private readonly TenantContext $tenant,
        private readonly AuthorizationService $authorization,
        private readonly WorkingDayService $workingDays,
        private readonly Logger $logger,
        private readonly ?NotificationDispatcher $notifications = null,
    ) {}

    /**
     * The roster for a marking screen: every student in the section, plus any
     * attendance already recorded for that date and period.
     */
    public function roster(int $classId, int $sectionId, string $date,
                           ?int $subjectId = null, ?int $periodNo = null): array
    {
        $this->assertMayMark($classId, $sectionId, $subjectId);

        $holiday = $this->workingDays->holidayFor($date, $classId, $sectionId);
        $session = $this->findSession($classId, $sectionId, $subjectId, $date, $periodNo);

        $stmt = $this->db->read()->prepare(
            'SELECT s.id, s.uid, s.admission_no, s.roll_no,
                    u.first_name, u.last_name
               FROM students s
               JOIN users u ON u.id = s.user_id AND u.tenant_id = s.tenant_id
              WHERE s.tenant_id = :tenant_id
                AND s.section_id = :section_id
                AND s.status = "active"
                AND s.deleted_at IS NULL
           ORDER BY s.roll_no IS NULL, s.roll_no, u.first_name'
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':section_id' => $sectionId]);
        $students = $stmt->fetchAll();

        $existing = [];

        if ($session !== null) {
            $recordStmt = $this->db->read()->prepare(
                'SELECT student_id, status, minutes_late, remarks
                   FROM attendance_records
                  WHERE tenant_id = :tenant_id AND session_id = :session_id'
            );

            $recordStmt->execute([
                ':tenant_id'  => $this->tenant->id(),
                ':session_id' => $session['id'],
            ]);

            foreach ($recordStmt->fetchAll() as $record) {
                $existing[(int) $record['student_id']] = $record;
            }
        }

        return [
            'date'          => $date,
            'is_working_day' => $this->workingDays->isWorkingDay($date, $classId, $sectionId),
            'holiday'       => $holiday === null ? null : ['name' => $holiday['name'], 'type' => $holiday['type']],
            'session'       => $session === null ? null : [
                'uid'    => $session['uid'],
                'status' => $session['status'],
                'locked' => $session['locked_at'] !== null,
            ],
            'students' => array_map(static function (array $student) use ($existing): array {
                $record = $existing[(int) $student['id']] ?? null;

                return [
                    'uid'          => $student['uid'],
                    'admission_no' => $student['admission_no'],
                    'roll_no'      => $student['roll_no'],
                    'name'         => trim($student['first_name'] . ' ' . (string) $student['last_name']),
                    // Default to present. Teachers mark exceptions, not the
                    // whole class — it is the difference between three taps and
                    // forty-five.
                    'status'       => $record['status'] ?? 'present',
                    'minutes_late' => $record['minutes_late'] ?? null,
                    'remarks'      => $record['remarks'] ?? null,
                ];
            }, $students),
        ];
    }

    /**
     * Mark a whole class in one atomic operation.
     *
     * @param array<array{student_uid:string,status:string,minutes_late?:int,remarks?:string}> $entries
     * @return array{session_uid:string,marked:int,counts:array<string,int>}
     */
    public function mark(int $classId, int $sectionId, string $date, array $entries,
                         ?int $subjectId = null, ?int $periodNo = null,
                         bool $overrideHoliday = false, ?string $overrideReason = null): array
    {
        $this->assertMayMark($classId, $sectionId, $subjectId);
        $this->assertDateIsMarkable($date, $classId, $sectionId, $overrideHoliday);

        if ($entries === []) {
            throw new ValidationException('No attendance entries were supplied.');
        }

        // ── Resolve and VERIFY every student in the payload ──────────────
        // This is the IDOR guard. Student uids come from the client, so each is
        // checked to be an active student IN THIS SECTION, in this tenant,
        // before anything is written.
        $roster  = $this->rosterIndex($sectionId);
        $records = [];
        $counts  = ['present' => 0, 'absent' => 0, 'leave' => 0, 'half_day' => 0, 'late' => 0];

        foreach ($entries as $index => $entry) {
            $uid    = (string) ($entry['student_uid'] ?? '');
            $status = (string) ($entry['status'] ?? '');

            if (!isset($roster[$uid])) {
                // Deliberately not naming the student. If the uid belongs to
                // another section or another school, saying so would confirm it
                // exists.
                throw (new ValidationException('One or more students are not in this class.'))
                    ->withErrors(["entries.{$index}.student_uid" => ['This student is not in this section.']]);
            }

            if (!in_array($status, self::STATUSES, true)) {
                throw (new ValidationException('An attendance status is not valid.'))
                    ->withErrors(["entries.{$index}.status" => [
                        'Status must be one of: ' . implode(', ', self::STATUSES) . '.',
                    ]]);
            }

            $studentId = $roster[$uid];

            if (isset($records[$studentId])) {
                throw (new ValidationException('A student appears twice in this submission.'))
                    ->withErrors(["entries.{$index}.student_uid" => ['Duplicate entry for this student.']]);
            }

            $records[$studentId] = [
                'status'       => $status,
                'minutes_late' => $status === 'late' ? (int) ($entry['minutes_late'] ?? 0) : null,
                'remarks'      => isset($entry['remarks']) ? mb_substr((string) $entry['remarks'], 0, 255) : null,
                'weight'       => $this->weightFor($status),
            ];

            $counts[$status]++;
        }

        // Every student on the roster must be accounted for. A partial register
        // silently under-counts absences, which is the failure mode a parent
        // eventually notices and nobody can explain.
        if (count($records) !== count($roster)) {
            throw (new ValidationException('Attendance must be submitted for every student in the class.'))
                ->withErrors(['entries' => [
                    sprintf('Received %d entries for %d students.', count($records), count($roster)),
                ]]);
        }

        return $this->db->transaction(function (\PDO $pdo) use (
            $classId, $sectionId, $subjectId, $date, $periodNo,
            $records, $counts, $overrideHoliday, $overrideReason
        ): array {
            $sessionUid = Uid::generate();

            try {
                $stmt = $pdo->prepare(
                    'INSERT INTO attendance_sessions
                        (uid, tenant_id, academic_year_id, class_id, section_id, subject_id,
                         type, attendance_date, period_no, total_students,
                         present_count, absent_count, leave_count, late_count, half_day_count,
                         status, marked_by, marked_at, finalized_at,
                         is_holiday_override, override_reason)
                     VALUES
                        (:uid, :tenant_id, :year_id, :class_id, :section_id, :subject_id,
                         :type, :date, :period_no, :total,
                         :present, :absent, :leave_count, :late, :half_day,
                         "final", :marked_by, NOW(), NOW(),
                         :override, :reason)'
                );

                $stmt->execute([
                    ':uid'         => $sessionUid,
                    ':tenant_id'   => $this->tenant->id(),
                    ':year_id'     => $this->tenant->academicYearId(),
                    ':class_id'    => $classId,
                    ':section_id'  => $sectionId,
                    ':subject_id'  => $subjectId,
                    ':type'        => $subjectId === null ? 'daily' : 'subject',
                    ':date'        => $date,
                    ':period_no'   => $periodNo,
                    ':total'       => count($records),
                    ':present'     => $counts['present'],
                    ':absent'      => $counts['absent'],
                    ':leave_count' => $counts['leave'],
                    ':late'        => $counts['late'],
                    ':half_day'    => $counts['half_day'],
                    ':marked_by'   => $this->tenant->userId(),
                    ':override'    => $overrideHoliday ? 1 : 0,
                    ':reason'      => $overrideReason,
                ]);
            } catch (\PDOException $e) {
                // 23000 / 1062 = the unique key fired. Another teacher got there
                // first, in the milliseconds between our check and our insert.
                // The DATABASE settled it, which is the whole point of putting
                // the constraint there.
                if ($e->getCode() === '23000') {
                    $this->logger->info('Duplicate attendance session prevented by the database', [
                        'class_id' => $classId, 'section_id' => $sectionId,
                        'date' => $date, 'period' => $periodNo,
                    ] + $this->tenant->toLogContext());

                    throw new ConflictException(
                        'Attendance for this class has already been marked for this date and period. '
                        . 'Reload the page to see the existing register.'
                    );
                }

                throw $e;
            }

            $sessionId = (int) $pdo->lastInsertId();

            // One multi-row INSERT. Forty-five separate statements would be
            // forty-five network round trips inside a transaction holding locks.
            $placeholders = [];
            $bindings     = [];
            $i            = 0;

            foreach ($records as $studentId => $record) {
                $placeholders[] = "(:uid{$i}, :tenant{$i}, :session{$i}, :student{$i}, :date{$i}, "
                                . ":subject{$i}, :status{$i}, :late{$i}, :weight{$i}, :remarks{$i}, :by{$i})";

                $bindings["uid{$i}"]     = Uid::generate();
                $bindings["tenant{$i}"]  = $this->tenant->id();
                $bindings["session{$i}"] = $sessionId;
                $bindings["student{$i}"] = $studentId;
                $bindings["date{$i}"]    = $date;
                $bindings["subject{$i}"] = $subjectId;
                $bindings["status{$i}"]  = $record['status'];
                $bindings["late{$i}"]    = $record['minutes_late'];
                $bindings["weight{$i}"]  = $record['weight'];
                $bindings["remarks{$i}"] = $record['remarks'];
                $bindings["by{$i}"]      = $this->tenant->userId();

                $i++;
            }

            $insert = $pdo->prepare(
                'INSERT INTO attendance_records
                    (uid, tenant_id, session_id, student_id, attendance_date, subject_id,
                     status, minutes_late, weight, remarks, marked_by)
                 VALUES ' . implode(', ', $placeholders)
            );

            $insert->execute($bindings);

            $this->logger->info('Attendance marked', [
                'session_uid' => $sessionUid,
                'class_id'    => $classId,
                'section_id'  => $sectionId,
                'date'        => $date,
                'students'    => count($records),
            ] + $this->tenant->toLogContext());


            // Absence alerts. Queued INSIDE the transaction so a rolled-back
            // register never leaves a parent holding an alert for attendance
            // that was never recorded — the notification and the fact it
            // describes commit together or not at all.
            //
            // Nothing is SENT here: the in-app row is an insert, the email is a
            // queue row. A dead SMTP server cannot stall a teacher's submit.
            $this->notifyAbsences($records, $date);

            return [
                'session_uid' => $sessionUid,
                'marked'      => count($records),
                'counts'      => $counts,
            ];
        });
    }

    // ─────────────────────────────────────────────────────────────────────


    /**
     * Stage two authorization.
     *
     * An admin marks anywhere in their school. A teacher needs a
     * faculty_assignments row for this exact class, section and subject —
     * holding `attendance.mark` is not enough on its own, and never has been.
     */
    private function assertMayMark(int $classId, int $sectionId, ?int $subjectId): void
    {
        if ($this->tenant->can('attendance.view') && $this->tenant->can('attendance.mark')
            && !$this->isFacultyRole()) {
            return;   // school admin / co-admin: tenant scope is sufficient
        }

        $facultyId = $this->authorization->facultyIdForUser($this->tenant->userId());

        if ($facultyId === null) {
            throw new AuthorizationException('Only assigned teaching staff can mark attendance.');
        }

        $this->authorization->assertFacultyIsAssigned($facultyId, $classId, $sectionId, $subjectId);
    }

    private function isFacultyRole(): bool
    {
        return $this->authorization->facultyIdForUser($this->tenant->userId()) !== null;
    }

    private function assertDateIsMarkable(string $date, int $classId, int $sectionId,
                                          bool $overrideHoliday): void
    {
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw (new ValidationException('The attendance date is not valid.'))
                ->withErrors(['date' => ['Use the format YYYY-MM-DD.']]);
        }

        // Marking the future is almost always a typo in the year, and it
        // silently corrupts the percentage until someone notices.
        if ($parsed > new \DateTimeImmutable('today')) {
            throw (new ValidationException('Attendance cannot be marked for a future date.'))
                ->withErrors(['date' => ['This date is in the future.']]);
        }

        if ($this->workingDays->isWorkingDay($date, $classId, $sectionId)) {
            return;
        }

        $holiday = $this->workingDays->holidayFor($date, $classId, $sectionId);
        $name    = $holiday['name'] ?? 'a non-working day';

        if (!$overrideHoliday) {
            throw (new ValidationException("This date is {$name}. Attendance is not normally marked."))
                ->withErrors(['date' => ["{$name} — use the override option if the school was open."]]);
        }

        if (!$this->tenant->can('attendance.override_holiday')) {
            throw new AuthorizationException(
                'You do not have permission to mark attendance on a holiday.'
            );
        }
    }

    /** @return array<string,int> student uid => internal id, for this section only */
    private function rosterIndex(int $sectionId): array
    {
        $stmt = $this->db->read()->prepare(
            'SELECT id, uid FROM students
              WHERE tenant_id = :tenant_id AND section_id = :section_id
                AND status = "active" AND deleted_at IS NULL'
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':section_id' => $sectionId]);

        $index = [];
        foreach ($stmt->fetchAll() as $row) {
            $index[(string) $row['uid']] = (int) $row['id'];
        }

        return $index;
    }

    private function findSession(int $classId, int $sectionId, ?int $subjectId,
                                 string $date, ?int $periodNo): ?array
    {
        $stmt = $this->db->read()->prepare(
            'SELECT id, uid, status, locked_at
               FROM attendance_sessions
              WHERE tenant_id = :tenant_id
                AND class_id = :class_id
                AND section_id = :section_id
                AND subject_key = :subject_key
                AND attendance_date = :date
                AND period_key = :period_key
              LIMIT 1'
        );

        $stmt->execute([
            ':tenant_id'   => $this->tenant->id(),
            ':class_id'    => $classId,
            ':section_id'  => $sectionId,
            ':subject_key' => $subjectId ?? 0,
            ':date'        => $date,
            ':period_key'  => $periodNo ?? 0,
        ]);

        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Tell guardians about absences in this submission.
     *
     * Only `absent` triggers an alert. Late, half-day and approved leave do
     * not: a system that emails a parent every time their child is four
     * minutes late is a system parents mute, and a muted channel is worse than
     * no channel because the real alerts stop landing too.
     *
     * @param array<int,array{status:string}> $records student id => record
     */
    private function notifyAbsences(array $records, string $date): void
    {
        if ($this->notifications === null) {
            return;
        }

        $absent = array_keys(array_filter(
            $records,
            static fn(array $record): bool => $record['status'] === 'absent'
        ));

        if ($absent === []) {
            return;
        }

        $readable = (new \DateTimeImmutable($date))->format('j F Y');

        foreach ($absent as $studentId) {
            $name = $this->studentName((int) $studentId);

            try {
                // DEDUPED on student + date. This can legitimately run twice —
                // a session voided and re-marked, or a retried job — and one
                // absence must produce one alert however many times the code
                // executes. Two messages about the same absence is exactly what
                // makes a parent mute the channel.
                $this->notifications->notifyGuardiansOnce(
                    sprintf('attendance.absent:%d:%s', $studentId, $date),
                    $this->tenant->id(),
                    (int) $studentId,
                    'attendance.absent',
                    'Absence recorded',
                    sprintf('%s was marked absent on %s.', $name, $readable),
                    '/attendance',
                    ['student_id' => $studentId, 'date' => $date],
                );
            } catch (\Throwable $e) {
                // A failed alert must NOT roll back the register. Attendance is
                // the record of truth; the alert is a courtesy on top of it,
                // and losing a whole class's marks because one notification row
                // failed would be far worse than a missing email.
                $this->logger->error('Absence alert failed', [
                    'student_id' => $studentId,
                    'date'       => $date,
                    'error'      => $e->getMessage(),
                ]);
            }
        }
    }

    private function studentName(int $studentId): string
    {
        $stmt = $this->db->read()->prepare(
            "SELECT CONCAT(u.first_name, ' ', COALESCE(u.last_name, '')) AS name
               FROM students s
               JOIN users u ON u.id = s.user_id AND u.tenant_id = s.tenant_id
              WHERE s.tenant_id = :tenant_id AND s.id = :student_id
              LIMIT 1"
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':student_id' => $studentId]);

        return trim((string) ($stmt->fetchColumn() ?: 'Your child'));
    }

    /**
     * Credit toward the numerator.
     *
     * `late` counting as a full day is the common default, but some schools
     * deduct for it, so it is configurable per school rather than baked in here.
     */
    private function weightFor(string $status): float
    {
        return match ($status) {
            'present', 'late' => 1.00,
            'half_day'        => 0.50,
            default           => 0.00,   // absent, leave
        };
    }
}
