<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Core\Database;
use App\Services\Rbac\AuthorizationService;
use App\Services\Tenant\TenantContext;

/**
 * Attendance percentages, computed LIVE from attendance_records.
 *
 * THE RULE FROM THE ARCHITECTURE PLAN, ENFORCED HERE:
 *   attendance_summaries is a nightly cache for dashboards and list screens.
 *   Anything a PARENT sees — a report, a certificate, a percentage on a portal —
 *   is computed from the source rows. A cached number that has drifted is worse
 *   than a slow one, because nobody can tell it has.
 *
 * The formula:
 *   numerator   = SUM(weight)          present 1.0, late 1.0, half_day 0.5
 *   denominator = SUM(counts_in_total) rows the school counts against the student
 *   percentage  = numerator / denominator * 100
 *
 * Note the denominator is the number of SESSIONS the student was expected at,
 * not calendar days — a student admitted in August is not marked absent for
 * April through July, because no rows exist for them then.
 */
final class AttendanceCalculationService
{
    public function __construct(
        private readonly Database $db,
        private readonly TenantContext $tenant,
        private readonly AuthorizationService $authorization,
    ) {}

    /**
     * A student's overall figures for a date range.
     *
     * @return array{marked:int,present:int,absent:int,leave:int,half_day:int,late:int,
     *               weighted_present:float,countable:int,percentage:float}
     */
    public function forStudent(int $studentId, ?string $from = null, ?string $to = null): array
    {
        [$where, $bindings] = $this->range($from, $to);

        $stmt = $this->db->read()->prepare(
            "SELECT COUNT(*)                                    AS marked,
                    SUM(status = 'present')                     AS present,
                    SUM(status = 'absent')                      AS absent,
                    SUM(status = 'leave')                       AS leave_count,
                    SUM(status = 'half_day')                    AS half_day,
                    SUM(status = 'late')                        AS late,
                    COALESCE(SUM(weight), 0)                    AS weighted_present,
                    COALESCE(SUM(counts_in_total), 0)           AS countable
               FROM attendance_records
              WHERE tenant_id = :tenant_id AND student_id = :student_id {$where}"
        );

        $stmt->execute($bindings + [
            ':tenant_id'  => $this->tenant->id(),
            ':student_id' => $studentId,
        ]);

        return $this->shape($stmt->fetch() ?: []);
    }

    /**
     * Subject-wise breakdown for a student.
     *
     * @return array<array{subject:string,percentage:float,...}>
     */
    public function subjectWiseForStudent(int $studentId, ?string $from = null, ?string $to = null): array
    {
        [$where, $bindings] = $this->range($from, $to);

        $stmt = $this->db->read()->prepare(
            "SELECT sub.name AS subject, sub.code AS subject_code,
                    COUNT(*)                          AS marked,
                    SUM(r.status = 'present')         AS present,
                    SUM(r.status = 'absent')          AS absent,
                    SUM(r.status = 'leave')           AS leave_count,
                    SUM(r.status = 'half_day')        AS half_day,
                    SUM(r.status = 'late')            AS late,
                    COALESCE(SUM(r.weight), 0)        AS weighted_present,
                    COALESCE(SUM(r.counts_in_total), 0) AS countable
               FROM attendance_records r
               JOIN subjects sub ON sub.id = r.subject_id AND sub.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id AND r.student_id = :student_id
                AND r.subject_id IS NOT NULL "
                . str_replace(['attendance_date', 'status', 'weight'], ['r.attendance_date', 'r.status', 'r.weight'], $where) .
           " GROUP BY sub.id ORDER BY sub.name"
        );

        $stmt->execute($bindings + [
            ':tenant_id'  => $this->tenant->id(),
            ':student_id' => $studentId,
        ]);

        return array_map(function (array $row): array {
            return ['subject' => $row['subject'], 'subject_code' => $row['subject_code']]
                 + $this->shape($row);
        }, $stmt->fetchAll());
    }

    /**
     * Students below a threshold — the report a school actually acts on.
     *
     * @return array<array{uid:string,name:string,percentage:float}>
     */
    public function defaulters(float $threshold = 75.0, ?int $sectionId = null,
                               ?string $from = null, ?string $to = null): array
    {
        [$where, $bindings] = $this->range($from, $to);

        $sectionClause = '';
        if (!$this->tenant->can('report.view')) {
            $facultyId = $this->authorization->facultyIdForUser($this->tenant->userId());
            $sections = $facultyId === null ? [] : $this->authorization->facultySectionIds($facultyId);
            if ($sectionId !== null) {
                $sections = array_values(array_intersect($sections, [$sectionId]));
            }
            if ($sections === []) {
                return [];
            }

            $names = [];
            foreach ($sections as $i => $id) {
                $name = ':allowed_section_' . $i;
                $names[] = $name;
                $bindings[$name] = $id;
            }
            $sectionClause = ' AND s.section_id IN (' . implode(', ', $names) . ')';
            $sectionId = null;
        }
        if ($sectionId !== null) {
            $sectionClause          = ' AND s.section_id = :section_id';
            $bindings[':section_id'] = $sectionId;
        }

        $stmt = $this->db->read()->prepare(
            "SELECT s.uid, s.admission_no,
                    CONCAT(u.first_name, ' ', COALESCE(u.last_name, '')) AS name,
                    c.name AS class_name, sec.name AS section_name,
                    COUNT(*)                            AS marked,
                    COALESCE(SUM(r.weight), 0)          AS weighted_present,
                    COALESCE(SUM(r.counts_in_total), 0) AS countable,
                    ROUND(100 * SUM(r.weight) / NULLIF(SUM(r.counts_in_total), 0), 2) AS percentage
               FROM attendance_records r
               JOIN students s   ON s.id = r.student_id AND s.tenant_id = r.tenant_id
               JOIN users u      ON u.id = s.user_id AND u.tenant_id = s.tenant_id
               JOIN classes c    ON c.id = s.class_id AND c.tenant_id = s.tenant_id
               JOIN sections sec ON sec.id = s.section_id AND sec.tenant_id = s.tenant_id
              WHERE r.tenant_id = :tenant_id AND s.deleted_at IS NULL {$sectionClause}"
                . str_replace('attendance_date', 'r.attendance_date', $where) .
           " GROUP BY s.id
             HAVING percentage < :threshold AND countable > 0
              ORDER BY percentage ASC
              LIMIT 500"
        );

        $stmt->execute($bindings + [
            ':tenant_id' => $this->tenant->id(),
            ':threshold' => $threshold,
        ]);

        return $stmt->fetchAll();
    }

    /** @return array{0:string,1:array<string,mixed>} */
    private function range(?string $from, ?string $to): array
    {
        $where    = '';
        $bindings = [];

        if ($from !== null) {
            $where           .= ' AND attendance_date >= :from';
            $bindings[':from'] = $from;
        }

        if ($to !== null) {
            $where         .= ' AND attendance_date <= :to';
            $bindings[':to'] = $to;
        }

        return [$where, $bindings];
    }

    private function shape(array $row): array
    {
        $weighted  = (float) ($row['weighted_present'] ?? 0);
        $countable = (int) ($row['countable'] ?? 0);

        return [
            'marked'           => (int) ($row['marked'] ?? 0),
            'present'          => (int) ($row['present'] ?? 0),
            'absent'           => (int) ($row['absent'] ?? 0),
            'leave'            => (int) ($row['leave_count'] ?? 0),
            'half_day'         => (int) ($row['half_day'] ?? 0),
            'late'             => (int) ($row['late'] ?? 0),
            'weighted_present' => round($weighted, 2),
            'countable'        => $countable,
            // Zero countable sessions means "no data", NOT "zero percent".
            // Showing 0% to a parent whose child has just joined would be
            // alarming and wrong.
            'percentage'       => $countable > 0 ? round($weighted / $countable * 100, 2) : null,
        ];
    }
}
