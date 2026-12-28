<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\Paginator;

/**
 * Students. Tenant scoping is inherited from BaseRepository and cannot be
 * bypassed; the additions here are RECORD-LEVEL scoping for faculty, parents
 * and students.
 */
final class StudentRepository extends BaseRepository
{
    protected string $table = 'students';

    protected array $filterable = [
        'class_id', 'section_id', 'stream_id', 'academic_year_id', 'status', 'user_id',
    ];

    protected array $sortable = ['created_at', 'admission_no', 'roll_no', 'admission_date'];

    protected array $searchable = ['admission_no'];

    protected array $fillable = [
        'uid', 'user_id', 'admission_no', 'roll_no', 'academic_year_id', 'class_id',
        'section_id', 'stream_id', 'admission_date', 'date_of_birth', 'gender',
        'blood_group', 'category', 'nationality', 'address_line1', 'address_line2',
        'city', 'state', 'postal_code', 'previous_school', 'status',
    ];

    /**
     * List students, narrowed by the caller's record-level scope.
     *
     * @param array{type:string,ids?:int[]} $scope From AuthorizationService
     */
    public function paginateInScope(array $scope, array $filters = [], int $page = 1,
                                    ?int $perPage = null, ?string $sort = null,
                                    ?string $search = null): Paginator
    {
        switch ($scope['type']) {
            case 'all':
                break;   // tenant scope alone

            case 'sections':
                // Intersect with any section filter the client asked for, so a
                // teacher cannot widen their view by passing section_id.
                $filters['section_id'] = isset($filters['section_id'])
                    ? array_values(array_intersect((array) $filters['section_id'], $scope['ids']))
                    : $scope['ids'];
                break;

            case 'students':
                $filters['id'] = $scope['ids'];
                break;

            default:
                // FAIL CLOSED. An unrecognised scope returns an empty page, not
                // the whole school.
                return new Paginator([], 0, $page, $perPage ?? $this->perPage);
        }

        // An intersection that came out empty means "allowed nothing", which
        // BaseRepository renders as `1 = 0`. Making it explicit here so the
        // intent is not mistaken for a missing filter.
        if (isset($filters['section_id']) && $filters['section_id'] === []) {
            return new Paginator([], 0, $page, $perPage ?? $this->perPage);
        }

        return $this->paginate($filters, $page, $perPage, $sort, $search);
    }

    /** A student with their class, section and stream names resolved. */
    public function findDetailed(string $uid): ?array
    {
        $rows = $this->rawScoped(
            'SELECT s.*, u.first_name, u.last_name, u.email,
                    c.name AS class_name, sec.name AS section_name, st.name AS stream_name
               FROM students s
               JOIN users u    ON u.id = s.user_id AND u.tenant_id = s.tenant_id
               JOIN classes c  ON c.id = s.class_id AND c.tenant_id = s.tenant_id
               JOIN sections sec ON sec.id = s.section_id AND sec.tenant_id = s.tenant_id
          LEFT JOIN streams st  ON st.id = s.stream_id AND st.tenant_id = s.tenant_id
              WHERE s.tenant_id = :tenant_id AND s.uid = :uid AND s.deleted_at IS NULL
              LIMIT 1',
            [':uid' => $uid]
        );

        return $rows[0] ?? null;
    }
}
