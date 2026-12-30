<?php

declare(strict_types=1);

namespace App\Services\Rbac;

use App\Core\Database;
use App\Exceptions\AuthorizationException;
use App\Services\Tenant\TenantContext;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * STAGE TWO OF AUTHORIZATION — THE STAGE THAT ACTUALLY PREVENTS IDOR.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * PermissionMiddleware answers:  "may this ROLE do X at all?"
 * This class answers:            "may this USER do X to THIS RECORD?"
 *
 * Both must pass. A permission on its own has never stopped an IDOR, and
 * treating it as though it does is how school systems end up letting a parent
 * read another family's attendance by changing a number in a URL.
 *
 * Three scoping rules exist, one per role shape:
 *
 *   FACULTY  → faculty_assignments. A teacher may touch a class/section (and
 *              optionally a subject) only if a row assigns them to it. Holding
 *              `attendance.mark` grants nothing on its own.
 *   PARENT   → parent_students. A guardian may see only children linked to
 *              them, and the link also decides whether they may apply for
 *              leave.
 *   STUDENT  → ownership. Their own record and nothing else.
 *
 * SCHOOL ADMIN and CO-ADMIN are scoped by tenant alone, which BaseRepository
 * already enforces — inside their school they legitimately see everything.
 *
 * Results are memoised per request. A roster screen asks the same question for
 * forty-five students, and forty-five identical queries is a page that feels
 * slow for no reason.
 */
final class AuthorizationService
{
    /** @var array<string,bool> */
    private array $cache = [];

    public function __construct(
        private readonly Database $db,
        private readonly TenantContext $tenant,
    ) {}

    // ─────────────────────────────────────────────────────────────────────
    // Faculty scoping
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Is this faculty member assigned to this class/section (and subject)?
     *
     * A NULL $subjectId means "any assignment to this section is enough" — a
     * class teacher marking daily attendance. A given subject id requires
     * either a matching subject assignment or a class-teacher row, because a
     * class teacher covers the whole section.
     */
    public function facultyIsAssigned(int $facultyId, int $classId, int $sectionId,
                                      ?int $subjectId = null): bool
    {
        $key = "fa:{$facultyId}:{$classId}:{$sectionId}:" . ($subjectId ?? 'any');

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $sql = 'SELECT 1
                  FROM faculty_assignments
                 WHERE tenant_id = :tenant_id
                   AND faculty_id = :faculty_id
                   AND class_id = :class_id
                   AND section_id = :section_id
                   AND is_active = 1';

        $bindings = [
            ':tenant_id'  => $this->tenant->id(),
            ':faculty_id' => $facultyId,
            ':class_id'   => $classId,
            ':section_id' => $sectionId,
        ];

        if ($subjectId !== null) {
            // subject_id IS NULL identifies a class-teacher row, which covers
            // every subject in that section.
            $sql .= ' AND (subject_id = :subject_id OR subject_id IS NULL)';
            $bindings[':subject_id'] = $subjectId;
        }

        // The academic year is part of the scope: last year's assignment must
        // not authorise this year's attendance.
        if ($this->tenant->academicYearId() !== null) {
            $sql .= ' AND academic_year_id = :year_id';
            $bindings[':year_id'] = $this->tenant->academicYearId();
        }

        $stmt = $this->db->read()->prepare($sql . ' LIMIT 1');
        $stmt->execute($bindings);

        return $this->cache[$key] = ($stmt->fetchColumn() !== false);
    }

    /** @throws AuthorizationException */
    public function assertFacultyIsAssigned(int $facultyId, int $classId, int $sectionId,
                                            ?int $subjectId = null): void
    {
        if (!$this->facultyIsAssigned($facultyId, $classId, $sectionId, $subjectId)) {
            throw new AuthorizationException(
                'You are not assigned to this class or subject.'
            );
        }
    }

    /**
     * The section ids a faculty member may work with.
     *
     * Used to constrain LIST queries. Returning an empty array means "no access
     * to anything", and callers must treat it as such rather than as "no filter"
     * — an empty IN () that silently becomes unfiltered is the classic way this
     * pattern fails open.
     *
     * @return int[]
     */
    public function facultySectionIds(int $facultyId): array
    {
        $sql = 'SELECT DISTINCT section_id
                  FROM faculty_assignments
                 WHERE tenant_id = :tenant_id AND faculty_id = :faculty_id AND is_active = 1';

        $bindings = [':tenant_id' => $this->tenant->id(), ':faculty_id' => $facultyId];

        if ($this->tenant->academicYearId() !== null) {
            $sql .= ' AND academic_year_id = :year_id';
            $bindings[':year_id'] = $this->tenant->academicYearId();
        }

        $stmt = $this->db->read()->prepare($sql);
        $stmt->execute($bindings);

        return array_map('intval', array_column($stmt->fetchAll(), 'section_id'));
    }

    /** The faculty row id for the current user, if they are a teacher. */
    public function facultyIdForUser(int $userId): ?int
    {
        $stmt = $this->db->read()->prepare(
            'SELECT id FROM faculty
              WHERE tenant_id = :tenant_id AND user_id = :user_id AND deleted_at IS NULL
              LIMIT 1'
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':user_id' => $userId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Guardian scoping
    // ─────────────────────────────────────────────────────────────────────

    public function guardianIdForUser(int $userId): ?int
    {
        $stmt = $this->db->read()->prepare(
            'SELECT id FROM guardians
              WHERE tenant_id = :tenant_id AND user_id = :user_id AND deleted_at IS NULL
              LIMIT 1'
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':user_id' => $userId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @return int[] Student ids linked to this guardian. */
    public function guardianChildIds(int $guardianId): array
    {
        $stmt = $this->db->read()->prepare(
            'SELECT student_id FROM parent_students
              WHERE tenant_id = :tenant_id AND guardian_id = :guardian_id'
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':guardian_id' => $guardianId]);

        return array_map('intval', array_column($stmt->fetchAll(), 'student_id'));
    }

    public function guardianIsLinkedTo(int $guardianId, int $studentId): bool
    {
        $key = "gs:{$guardianId}:{$studentId}";

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $stmt = $this->db->read()->prepare(
            'SELECT 1 FROM parent_students
              WHERE tenant_id = :tenant_id AND guardian_id = :guardian_id AND student_id = :student_id
              LIMIT 1'
        );

        $stmt->execute([
            ':tenant_id'   => $this->tenant->id(),
            ':guardian_id' => $guardianId,
            ':student_id'  => $studentId,
        ]);

        return $this->cache[$key] = ($stmt->fetchColumn() !== false);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Student ownership
    // ─────────────────────────────────────────────────────────────────────

    public function studentIdForUser(int $userId): ?int
    {
        $stmt = $this->db->read()->prepare(
            'SELECT id FROM students
              WHERE tenant_id = :tenant_id AND user_id = :user_id AND deleted_at IS NULL
              LIMIT 1'
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':user_id' => $userId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    // ─────────────────────────────────────────────────────────────────────
    // The scope resolver — used by every student-facing list endpoint
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Work out which students the current user may see.
     *
     * Returns one of:
     *   ['type' => 'all']                        — admin: the whole school
     *   ['type' => 'sections', 'ids' => [...]]   — faculty: assigned sections
     *   ['type' => 'students', 'ids' => [...]]   — parent/student: named ids
     *   ['type' => 'none']                       — no access
     *
     * FAILS CLOSED. Any role or permission combination not explicitly handled
     * below returns 'none'. A resolver that returns 'all' when it does not
     * recognise the situation is how a bug becomes a breach; returning nothing
     * is merely a support ticket.
     *
     * @return array{type:string,ids?:int[]}
     */
    public function studentScope(string $permission = 'student.view'): array
    {
        // Whole-school access. Held by admins, and by anyone a school has
        // deliberately granted the unscoped permission to.
        if ($this->tenant->can($permission)) {
            return ['type' => 'all'];
        }

        if ($this->tenant->can($permission . '.assigned')) {
            $facultyId = $this->facultyIdForUser($this->tenant->userId());

            if ($facultyId === null) {
                return ['type' => 'none'];
            }

            $sections = $this->facultySectionIds($facultyId);

            return $sections === []
                ? ['type' => 'none']          // assigned to nothing = sees nothing
                : ['type' => 'sections', 'ids' => $sections];
        }

        if ($this->tenant->can($permission . '.children')) {
            $guardianId = $this->guardianIdForUser($this->tenant->userId());

            if ($guardianId === null) {
                return ['type' => 'none'];
            }

            $children = $this->guardianChildIds($guardianId);

            return $children === []
                ? ['type' => 'none']
                : ['type' => 'students', 'ids' => $children];
        }

        if ($this->tenant->can($permission . '.own')) {
            $studentId = $this->studentIdForUser($this->tenant->userId());

            return $studentId === null
                ? ['type' => 'none']
                : ['type' => 'students', 'ids' => [$studentId]];
        }

        return ['type' => 'none'];
    }

    /**
     * May the current user see this specific student?
     *
     * Deliberately built on studentScope() rather than duplicating the rules.
     * Two independent implementations of the same policy drift apart, and the
     * one that drifts is usually the single-record check nobody reads.
     */
    public function canViewStudent(int $studentId, string $permission = 'student.view'): bool
    {
        $scope = $this->studentScope($permission);

        return match ($scope['type']) {
            'all'      => true,
            'students' => in_array($studentId, $scope['ids'], true),
            'sections' => $this->studentIsInSections($studentId, $scope['ids']),
            default    => false,
        };
    }

    private function studentIsInSections(int $studentId, array $sectionIds): bool
    {
        if ($sectionIds === []) {
            return false;
        }

        $placeholders = [];
        $bindings     = [':tenant_id' => $this->tenant->id(), ':student_id' => $studentId];

        foreach (array_values($sectionIds) as $index => $id) {
            $name              = ':s' . $index;
            $placeholders[]    = $name;
            $bindings[$name]   = $id;
        }

        $stmt = $this->db->read()->prepare(
            'SELECT 1 FROM students
              WHERE tenant_id = :tenant_id AND id = :student_id
                AND section_id IN (' . implode(', ', $placeholders) . ')
              LIMIT 1'
        );

        $stmt->execute($bindings);

        return $stmt->fetchColumn() !== false;
    }
}
