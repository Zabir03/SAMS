<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\Leave\LeaveService;
use App\Services\Tenant\TenantContext;
use App\Support\ApiResponse;

/**
 * Leave requests.
 *
 * Note what the apply endpoint does NOT accept: an applicant id. Who the leave
 * is for is derived from the authenticated user, with `student_uid` permitted
 * only for a parent applying for a linked child — and that link is verified.
 */
final class LeaveController
{
    public function __construct(
        private readonly LeaveService $leave,
        private readonly TenantContext $tenant,
        private readonly Database $db,
    ) {}

    public function apply(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'from_date'   => 'required|date_format:Y-m-d',
            'to_date'     => 'required|date_format:Y-m-d',
            'reason'      => 'required|string|min:5|max:1000',
            'leave_type'  => 'nullable|string|in:sick,casual,emergency,planned,medical,maternity,bereavement,other',
            'student_uid' => 'nullable|string|uid',
        ])->validate();

        return ApiResponse::created(
            $this->leave->apply(
                $data['from_date'],
                $data['to_date'],
                $data['reason'],
                $data['leave_type'] ?? 'casual',
                $data['student_uid'] ?? null,
            ),
            'Leave request submitted.'
        );
    }

    public function approve(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'note' => 'nullable|string|max:500',
        ])->validate();

        return ApiResponse::success(
            $this->leave->approve((string) $request->route('uid'), $data['note'] ?? null),
            'Leave approved. Attendance has been updated for the approved dates.'
        );
    }

    public function reject(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'note' => 'required|string|min:3|max:500',
        ])->validate();

        return ApiResponse::success(
            $this->leave->reject((string) $request->route('uid'), $data['note']),
            'Leave request rejected.'
        );
    }

    public function cancel(Request $request): Response
    {
        return ApiResponse::success(
            $this->leave->cancel((string) $request->route('uid')),
            'Leave request cancelled.'
        );
    }

    /**
     * List leave requests, scoped to what the caller may see.
     *
     * An approver sees the school's requests; everyone else sees only their own
     * submissions. The scope is decided here from permissions, never from a
     * client-supplied filter.
     */
    public function index(Request $request): Response
    {
        $canSeeAll = $this->tenant->can('leave.view') || $this->tenant->can('leave.approve');

        $sql = "SELECT lr.uid, lr.applicant_type, lr.leave_type, lr.from_date, lr.to_date,
                       lr.total_days, lr.reason, lr.status, lr.decision_note, lr.created_at,
                       CONCAT(u.first_name, ' ', COALESCE(u.last_name, '')) AS submitted_by
                  FROM leave_requests lr
                  JOIN users u ON u.id = lr.submitted_by AND u.tenant_id = lr.tenant_id
                 WHERE lr.tenant_id = :tenant_id";

        $bindings = [':tenant_id' => $this->tenant->id()];

        if (!$canSeeAll) {
            $sql .= ' AND lr.submitted_by = :user_id';
            $bindings[':user_id'] = $this->tenant->userId();
        }

        if ($request->query('status') !== null) {
            $sql .= ' AND lr.status = :status';
            $bindings[':status'] = (string) $request->query('status');
        }

        $sql .= ' ORDER BY lr.created_at DESC LIMIT 200';

        $stmt = $this->db->read()->prepare($sql);
        $stmt->execute($bindings);

        return ApiResponse::success($stmt->fetchAll(), 'Leave requests loaded.');
    }
}
