<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use App\Core\Database;
use App\Exceptions\AuthorizationException;
use App\Exceptions\NotFoundException;
use App\Services\Attendance\WorkingDayService;
use App\Services\Rbac\AuthorizationService;
use App\Services\Tenant\TenantContext;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * THE MONTHLY REGISTER — the artefact a school actually hands to a parent.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * A student × day grid, one row per student, one column per working day, plus
 * totals and a percentage.
 *
 *   Roll  Name            1  2  3  4  5 ... P   A   L   %
 *   1     Aarav Sharma    P  P  A  P  P     18  2   0   90.00
 *
 * Three things this class is careful about:
 *
 * 1. COLUMNS ARE WORKING DAYS, NOT CALENDAR DAYS. Sundays and holidays are not
 *    printed at all. A register with empty columns for days the school was shut
 *    invites the question "why is my child absent on Diwali?", and the answer
 *    is always "they are not, that column should not be there".
 *
 * 2. THE TOTALS ARE COMPUTED FROM THE SAME ROWS THAT ARE PRINTED. A summary
 *    calculated by a separate query can disagree with the grid beside it, and
 *    when it does, nobody trusts either number again.
 *
 * 3. IT IS SCOPED. A teacher can only build a register for a section they are
 *    assigned to. The report layer is a common place for authorization to be
 *    forgotten, because it feels like "just reading".
 */
final class MonthlyRegisterReport
{
    /** Single-letter codes — a month grid has no room for words. */
    private const CODES = [
        'present'  => 'P',
        'absent'   => 'A',
        'leave'    => 'L',
        'half_day' => 'H',
        'late'     => 'T',
        'holiday'  => '—',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly TenantContext $tenant,
        private readonly AuthorizationService $authorization,
        private readonly WorkingDayService $workingDays,
    ) {}

    /**
     * @param int $year  e.g. 2026
     * @param int $month 1-12
     */
    public function build(string $sectionUid, int $year, int $month): ReportData
    {
        $section = $this->resolveSection($sectionUid);
        $this->assertMayView((int) $section['id']);

        $start = sprintf('%04d-%02d-01', $year, $month);
        $end   = (new \DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d');

        $days     = $this->workingDaysIn($start, $end, (int) $section['class_id'], (int) $section['id']);
        $students = $this->students((int) $section['id']);
        $marks    = $this->marks((int) $section['id'], $start, $end);

        $columns = ['roll' => 'Roll', 'name' => 'Student'];

        foreach ($days as $day) {
            // Column key is the full date; the heading is just the day number,
            // which is all that fits.
            $columns[$day] = (string) (int) substr($day, 8, 2);
        }

        $columns += [
            'present'    => 'P',
            'absent'     => 'A',
            'leave'      => 'L',
            'half_day'   => 'H',
            'late'       => 'T',
            'percentage' => '%',
        ];

        $rows    = [];
        $summary = ['present' => 0, 'absent' => 0, 'leave' => 0, 'half_day' => 0, 'late' => 0];
        $totalWeighted = 0.0;
        $totalCountable = 0;

        foreach ($students as $student) {
            $row = [
                'roll' => $student['roll_no'] ?? '',
                'name' => trim($student['first_name'] . ' ' . (string) $student['last_name']),
            ];

            $counts    = ['present' => 0, 'absent' => 0, 'leave' => 0, 'half_day' => 0, 'late' => 0];
            $weighted  = 0.0;
            $countable = 0;

            foreach ($days as $day) {
                $record = $marks[(int) $student['id']][$day] ?? null;

                if ($record === null) {
                    // Not marked. Blank, NOT absent — an unmarked register is a
                    // teacher who forgot, not a child who was away, and
                    // conflating the two manufactures absences.
                    $row[$day] = '';
                    continue;
                }

                $status     = (string) $record['status'];
                $row[$day]  = self::CODES[$status] ?? '?';
                $counts[$status] = ($counts[$status] ?? 0) + 1;
                $weighted  += (float) $record['weight'];
                $countable += (int) $record['counts_in_total'];
            }

            $row += $counts;
            $row['percentage'] = $countable > 0
                ? number_format($weighted / $countable * 100, 2)
                : '';

            foreach ($counts as $status => $count) {
                $summary[$status] += $count;
            }

            $totalWeighted  += $weighted;
            $totalCountable += $countable;

            $rows[] = $row;
        }

        $totals = ['roll' => '', 'name' => 'Class total'] + $summary;
        $totals['percentage'] = $totalCountable > 0
            ? number_format($totalWeighted / $totalCountable * 100, 2)
            : '';

        foreach ($days as $day) {
            $totals[$day] = '';
        }

        return new ReportData(
            title: 'Monthly Attendance Register',
            columns: $columns,
            rows: $rows,
            meta: [
                'school'       => $this->tenant->tenantName() ?? '',
                'class'        => $section['class_name'] . ' — ' . $section['section_name'],
                'month'        => (new \DateTimeImmutable($start))->format('F Y'),
                'working_days' => count($days),
                'students'     => count($students),
                'generated_at' => date('j M Y, H:i'),
            ],
            totals: $totals,
            subtitle: sprintf(
                '%s · %s · %d working days',
                $section['class_name'] . ' ' . $section['section_name'],
                (new \DateTimeImmutable($start))->format('F Y'),
                count($days)
            ),
        );
    }

    /** How many rows this report will produce — drives the sync/async decision. */
    public function estimateRows(string $sectionUid): int
    {
        $section = $this->resolveSection($sectionUid);
        $this->assertMayView((int) $section['id']);

        $stmt = $this->db->read()->prepare(
            "SELECT COUNT(*) FROM students
              WHERE tenant_id = :tenant_id AND section_id = :section_id
                AND status = 'active' AND deleted_at IS NULL"
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':section_id' => $section['id']]);

        return (int) $stmt->fetchColumn();
    }

    // ─────────────────────────────────────────────────────────────────────

    /** @return string[] */
    private function workingDaysIn(string $start, string $end, int $classId, int $sectionId): array
    {
        $days   = [];
        $cursor = new \DateTimeImmutable($start);
        $last   = new \DateTimeImmutable($end);

        while ($cursor <= $last) {
            $date = $cursor->format('Y-m-d');

            if ($this->workingDays->isWorkingDay($date, $classId, $sectionId)) {
                $days[] = $date;
            }

            $cursor = $cursor->modify('+1 day');
        }

        return $days;
    }

    private function students(int $sectionId): array
    {
        $stmt = $this->db->read()->prepare(
            "SELECT s.id, s.roll_no, u.first_name, u.last_name
               FROM students s
               JOIN users u ON u.id = s.user_id AND u.tenant_id = s.tenant_id
              WHERE s.tenant_id = :tenant_id AND s.section_id = :section_id
                AND s.status = 'active' AND s.deleted_at IS NULL
           ORDER BY s.roll_no IS NULL, s.roll_no, u.first_name"
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':section_id' => $sectionId]);

        return $stmt->fetchAll();
    }

    /**
     * All marks for the section and month, in ONE query.
     *
     * The alternative — a query per student, or worse per student per day —
     * would be 1,200 × 26 round trips for a large section. This is one.
     *
     * @return array<int,array<string,array>> student id => date => record
     */
    private function marks(int $sectionId, string $start, string $end): array
    {
        $stmt = $this->db->read()->prepare(
            'SELECT r.student_id, r.attendance_date, r.status, r.weight, r.counts_in_total
               FROM attendance_records r
               JOIN students s ON s.id = r.student_id AND s.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id
                AND s.section_id = :section_id
                AND r.attendance_date BETWEEN :start_date AND :end_date
                AND r.subject_id IS NULL'
        );

        $stmt->execute([
            ':tenant_id'  => $this->tenant->id(),
            ':section_id' => $sectionId,
            ':start_date' => $start,
            ':end_date'   => $end,
        ]);

        $marks = [];

        foreach ($stmt->fetchAll() as $row) {
            $marks[(int) $row['student_id']][(string) $row['attendance_date']] = $row;
        }

        return $marks;
    }

    private function resolveSection(string $uid): array
    {
        $stmt = $this->db->read()->prepare(
            'SELECT sec.id, sec.class_id, sec.name AS section_name, c.name AS class_name
               FROM sections sec
               JOIN classes c ON c.id = sec.class_id AND c.tenant_id = sec.tenant_id
              WHERE sec.tenant_id = :tenant_id AND sec.uid = :uid AND sec.deleted_at IS NULL
              LIMIT 1'
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':uid' => $uid]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw new NotFoundException('Resource not found.');
        }

        return $row;
    }

    /**
     * Reports are still authorization decisions.
     *
     * A whole-school permission passes. Otherwise the caller must be a teacher
     * assigned to this section — reading a register for a class you do not
     * teach is the same disclosure as reading its student list.
     */
    private function assertMayView(int $sectionId): void
    {
        if ($this->tenant->can('report.view')) {
            return;
        }

        if (!$this->tenant->can('report.view.assigned')) {
            throw new AuthorizationException('You cannot view this register.');
        }

        $facultyId = $this->authorization->facultyIdForUser($this->tenant->userId());

        if ($facultyId === null
            || !in_array($sectionId, $this->authorization->facultySectionIds($facultyId), true)) {
            throw new AuthorizationException('You cannot view the register for this class.');
        }
    }
}
