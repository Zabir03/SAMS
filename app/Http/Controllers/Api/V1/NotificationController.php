<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Exceptions\NotFoundException;
use App\Services\Notification\NotificationDispatcher;
use App\Services\Tenant\TenantContext;
use App\Support\ApiResponse;

/**
 * The notification bell.
 *
 * Every query here is scoped to `user_id = the authenticated user` in addition
 * to the tenant. A notification is the most personal row in the system — it can
 * name a specific child on a specific day — so "same school" is not a
 * sufficient condition to read one.
 */
final class NotificationController
{
    public function __construct(
        private readonly Database $db,
        private readonly TenantContext $tenant,
    ) {}

    public function index(Request $request): Response
    {
        $unreadOnly = $request->query('unread') === '1';
        $limit      = min(100, max(1, (int) ($request->query('limit') ?? 30)));

        $sql = 'SELECT uid, type, title, body, priority, action_url, data, read_at, created_at
                  FROM notifications
                 WHERE tenant_id = :tenant_id AND user_id = :user_id
                   AND (expires_at IS NULL OR expires_at > NOW())';

        if ($unreadOnly) {
            $sql .= ' AND read_at IS NULL';
        }

        $sql .= ' ORDER BY created_at DESC LIMIT ' . $limit;

        $stmt = $this->db->read()->prepare($sql);
        $stmt->execute([
            ':tenant_id' => $this->tenant->id(),
            ':user_id'   => $this->tenant->userId(),
        ]);

        $rows = array_map(static function (array $row): array {
            $row['data'] = $row['data'] === null ? null : json_decode((string) $row['data'], true);
            $row['read'] = $row['read_at'] !== null;

            return $row;
        }, $stmt->fetchAll());

        return ApiResponse::success($rows, 'Notifications loaded.');
    }

    /** Drives the badge — kept as a single indexed COUNT, called often. */
    public function unreadCount(Request $request): Response
    {
        $stmt = $this->db->read()->prepare(
            'SELECT COUNT(*) FROM notifications
              WHERE tenant_id = :tenant_id AND user_id = :user_id AND read_at IS NULL
                AND (expires_at IS NULL OR expires_at > NOW())'
        );

        $stmt->execute([
            ':tenant_id' => $this->tenant->id(),
            ':user_id'   => $this->tenant->userId(),
        ]);

        return ApiResponse::success(['unread' => (int) $stmt->fetchColumn()], 'Unread count loaded.');
    }

    public function markRead(Request $request): Response
    {
        $stmt = $this->db->write()->prepare(
            'UPDATE notifications SET read_at = NOW()
              WHERE tenant_id = :tenant_id AND user_id = :user_id
                AND uid = :uid AND read_at IS NULL'
        );

        $stmt->execute([
            ':tenant_id' => $this->tenant->id(),
            ':user_id'   => $this->tenant->userId(),
            ':uid'       => (string) $request->route('uid'),
        ]);

        // Zero rows means it is not yours, or already read. Both are 404 rather
        // than an error — marking something read twice is not a failure worth
        // reporting, and distinguishing "not yours" would leak its existence.
        if ($stmt->rowCount() === 0) {
            $exists = $this->db->read()->prepare(
                'SELECT 1 FROM notifications
                  WHERE tenant_id = :tenant_id AND user_id = :user_id AND uid = :uid LIMIT 1'
            );

            $exists->execute([
                ':tenant_id' => $this->tenant->id(),
                ':user_id'   => $this->tenant->userId(),
                ':uid'       => (string) $request->route('uid'),
            ]);

            if ($exists->fetchColumn() === false) {
                throw new NotFoundException('Resource not found.');
            }
        }

        return ApiResponse::success(null, 'Notification marked as read.');
    }

    public function markAllRead(Request $request): Response
    {
        $stmt = $this->db->write()->prepare(
            'UPDATE notifications SET read_at = NOW()
              WHERE tenant_id = :tenant_id AND user_id = :user_id AND read_at IS NULL'
        );

        $stmt->execute([
            ':tenant_id' => $this->tenant->id(),
            ':user_id'   => $this->tenant->userId(),
        ]);

        return ApiResponse::success(['marked' => $stmt->rowCount()], 'All notifications marked as read.');
    }

    public function preferences(Request $request): Response
    {
        $stmt = $this->db->read()->prepare(
            'SELECT type, via_database, via_email, via_sms, digest
               FROM notification_preferences
              WHERE tenant_id = :tenant_id AND user_id = :user_id'
        );

        $stmt->execute([
            ':tenant_id' => $this->tenant->id(),
            ':user_id'   => $this->tenant->userId(),
        ]);

        return ApiResponse::success($stmt->fetchAll(), 'Preferences loaded.');
    }

    /**
     * Update one preference.
     *
     * A user can silence any notification type for themselves, including
     * absence alerts. That is their decision to make about their own inbox —
     * the in-app record still exists on the dashboard either way, so silencing
     * email does not destroy the audit trail of what was sent.
     */
    public function updatePreference(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'type'         => 'required|string|max:80',
            'via_database' => 'nullable|bool',
            'via_email'    => 'nullable|bool',
            'digest'       => 'nullable|string|in:instant,daily,weekly,off',
        ])->validate();

        if (!NotificationDispatcher::isKnownType($data['type'])) {
            throw new NotFoundException('Unknown notification type.');
        }

        $this->db->write()->prepare(
            'INSERT INTO notification_preferences
                (tenant_id, user_id, type, via_database, via_email, digest)
             VALUES (:tenant_id, :user_id, :type, :via_database, :via_email, :digest)
             ON DUPLICATE KEY UPDATE
                via_database = VALUES(via_database),
                via_email    = VALUES(via_email),
                digest       = VALUES(digest)'
        )->execute([
            ':tenant_id'    => $this->tenant->id(),
            ':user_id'      => $this->tenant->userId(),
            ':type'         => $data['type'],
            ':via_database' => isset($data['via_database']) ? (int) (bool) $data['via_database'] : 1,
            ':via_email'    => isset($data['via_email']) ? (int) (bool) $data['via_email'] : 1,
            ':digest'       => $data['digest'] ?? 'instant',
        ]);

        return ApiResponse::success(null, 'Preference saved.');
    }
}
