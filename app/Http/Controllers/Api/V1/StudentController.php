<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Core\Request;
use App\Core\Response;
use App\Exceptions\NotFoundException;
use App\Repositories\StudentRepository;
use App\Services\Rbac\AuthorizationService;
use App\Support\ApiResponse;

/**
 * Students.
 *
 * The two-stage pattern in practice:
 *   Stage 1 — the route declares `permission:student.view|student.view.assigned|
 *             student.view.children|student.view.own`. Any one gets you in.
 *   Stage 2 — AuthorizationService::studentScope() decides what "in" means for
 *             THIS user, and the repository is constrained to it.
 *
 * An admin sees the school, a teacher sees their sections, a parent sees their
 * children, a student sees themselves — through one endpoint, with no role
 * checks in this controller. Roles are not mentioned here at all, which is the
 * point: adding a seventh role should not require editing a controller.
 */
final class StudentController
{
    public function __construct(
        private readonly StudentRepository $students,
        private readonly AuthorizationService $authorization,
    ) {}

    public function index(Request $request): Response
    {
        $scope = $this->authorization->studentScope();

        $filters = array_filter([
            'class_id'   => $request->query('class_id'),
            'section_id' => $request->query('section_id'),
            'status'     => $request->query('status'),
        ], static fn($value): bool => $value !== null);

        $page = $this->students->paginateInScope(
            $scope,
            $filters,
            $request->page(),
            $request->perPage(),
            $request->query('sort'),
            $request->query('search'),
        );

        return ApiResponse::success(
            $page->map($this->present(...)),
            'Students retrieved successfully.',
            $page->meta()
        );
    }

    public function show(Request $request): Response
    {
        $uid = (string) $request->route('uid');

        // Tenant scoping happens here; a student from another school is already
        // a 404 before any record-level check runs.
        $student = $this->students->findByUidOrFail($uid);

        // Stage two. Note the response: 404, not 403. Telling a parent "you may
        // not view student X" confirms student X exists at this school, which
        // for a school is exactly the disclosure to avoid.
        if (!$this->authorization->canViewStudent((int) $student['id'])) {
            throw new NotFoundException('Resource not found.');
        }

        $detailed = $this->students->findDetailed($uid);

        return ApiResponse::success($this->present($detailed ?? $student), 'Student retrieved.');
    }

    /** Shape the row for the API — internal ids never leave the server. */
    private function present(array $row): array
    {
        return array_filter([
            'uid'            => $row['uid'],
            'admission_no'   => $row['admission_no'],
            'roll_no'        => $row['roll_no'] ?? null,
            'first_name'     => $row['first_name'] ?? null,
            'last_name'      => $row['last_name'] ?? null,
            'email'          => $row['email'] ?? null,
            'class'          => $row['class_name'] ?? null,
            'section'        => $row['section_name'] ?? null,
            'stream'         => $row['stream_name'] ?? null,
            'status'         => $row['status'],
            'admission_date' => $row['admission_date'] ?? null,
        ], static fn($value): bool => $value !== null);
    }
}
