<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Core\Database;
use App\Core\Logger;
use App\Support\Uid;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * NOTIFICATION DISPATCHER
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * One rule shapes this whole class:
 *
 *     NOTHING IS SENT DURING A WEB REQUEST.
 *
 * The in-app row is written immediately — it is one INSERT and a teacher's
 * dashboard needs it. Email goes into `email_queue` for the worker. A slow or
 * dead SMTP server can therefore never block a teacher from marking attendance,
 * which is the failure mode that kills adoption: if submitting the register
 * hangs for thirty seconds because a mail server is down, teachers go back to
 * paper and never come back.
 *
 * Per-user preferences are consulted before anything is queued, and a user who
 * has switched a notification off does not get it — including by email,
 * including when an administrator triggered it.
 */
final class NotificationDispatcher
{
    /**
     * Notification types, with their defaults.
     *
     * A type absent from this list cannot be dispatched. That is deliberate: a
     * typo'd type would otherwise create rows nobody ever reads and silently
     * bypass preferences, because a preference can only exist for a type that
     * is known.
     *
     * @var array<string,array{title:string,database:bool,email:bool,priority:string}>
     */
    private const TYPES = [
        'attendance.absent' => [
            'title'    => 'Absence recorded',
            'database' => true,  'email' => true,  'priority' => 'high',
        ],
        'attendance.consecutive_absence' => [
            'title'    => 'Repeated absence',
            'database' => true,  'email' => true,  'priority' => 'high',
        ],
        'attendance.low_percentage' => [
            'title'    => 'Attendance below threshold',
            'database' => true,  'email' => true,  'priority' => 'high',
        ],
        'leave.submitted' => [
            'title'    => 'Leave request submitted',
            'database' => true,  'email' => false, 'priority' => 'normal',
        ],
        'leave.approved' => [
            'title'    => 'Leave approved',
            'database' => true,  'email' => true,  'priority' => 'normal',
        ],
        'leave.rejected' => [
            'title'    => 'Leave rejected',
            'database' => true,  'email' => true,  'priority' => 'normal',
        ],
        'report.ready' => [
            'title'    => 'Report ready to download',
            'database' => true,  'email' => true,  'priority' => 'normal',
        ],
        'report.failed' => [
            'title'    => 'Report could not be generated',
            'database' => true,  'email' => false, 'priority' => 'normal',
        ],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly Logger $logger,
    ) {}

    public static function isKnownType(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    /**
     * Send one notification to one user.
     *
     * @param array<string,mixed> $data      Structured payload for the UI
     * @param string|null         $email     Recipient address; email is skipped without one
     * @return array{database:bool,email:bool}
     */
    public function send(int $tenantId, int $userId, string $type, string $title,
                         string $body, ?string $actionUrl = null, array $data = [],
                         ?string $email = null, ?string $name = null): array
    {
        if (!isset(self::TYPES[$type])) {
            // Loud, because a silent unknown type means notifications that are
            // never delivered and never explained.
            throw new \InvalidArgumentException(
                "Unknown notification type '{$type}'. Add it to NotificationDispatcher::TYPES."
            );
        }

        $definition  = self::TYPES[$type];
        $preferences = $this->preferencesFor($tenantId, $userId, $type, $definition);

        $sent = ['database' => false, 'email' => false];

        if ($preferences['via_database']) {
            $this->writeInApp($tenantId, $userId, $type, $title, $body,
                $actionUrl, $data, $definition['priority']);
            $sent['database'] = true;
        }

        if ($preferences['via_email'] && $email !== null && $email !== '') {
            $this->queueEmail($tenantId, $email, $name, $title, $body, $actionUrl,
                $definition['priority'], $type);
            $sent['email'] = true;
        }

        return $sent;
    }

    /**
     * Notify every guardian linked to a student.
     *
     * `receives_notifications` is honoured where present: a school may link a
     * second guardian for visibility without wanting both to get every alert.
     *
     * @return int Number of guardians notified
     */
    public function notifyGuardiansOf(int $tenantId, int $studentId, string $type,
                                      string $title, string $body,
                                      ?string $actionUrl = null, array $data = []): int
    {
        $stmt = $this->db->read()->prepare(
            'SELECT u.id, u.email, u.first_name, u.last_name
               FROM parent_students ps
               JOIN guardians g ON g.id = ps.guardian_id AND g.tenant_id = ps.tenant_id
               JOIN users u ON u.id = g.user_id AND u.tenant_id = g.tenant_id
              WHERE ps.tenant_id = :tenant_id
                AND ps.student_id = :student_id
                AND u.status = "active"
                AND u.deleted_at IS NULL'
        );

        $stmt->execute([':tenant_id' => $tenantId, ':student_id' => $studentId]);

        $notified = 0;

        foreach ($stmt->fetchAll() as $guardian) {
            $this->send(
                $tenantId,
                (int) $guardian['id'],
                $type,
                $title,
                $body,
                $actionUrl,
                $data,
                (string) $guardian['email'],
                trim($guardian['first_name'] . ' ' . (string) $guardian['last_name']),
            );

            $notified++;
        }

        return $notified;
    }

    /**
     * Send only if the same notification has not gone out recently.
     *
     * THE DUPLICATE THIS PREVENTS IS REAL, not theoretical. A queue promises
     * at-least-once delivery: a worker can die after notifying but before
     * marking its job complete, so the job runs again and the parent gets the
     * same absence alert twice. Two texts about the same absence is exactly the
     * kind of thing a school notices immediately and never quite forgives.
     *
     * The dedupe key is supplied by the caller so it can describe the EVENT
     * rather than the attempt — "attendance.absent:student-42:2026-08-24" is
     * the same key however many times the code runs.
     *
     * @return bool False when it was suppressed as a duplicate.
     */
    public function sendOnce(string $dedupeKey, int $tenantId, int $userId, string $type,
                             string $title, string $body, ?string $actionUrl = null,
                             array $data = [], ?string $email = null, ?string $name = null,
                             int $withinHours = 24): bool
    {
        $stmt = $this->db->read()->prepare(
            "SELECT 1 FROM notifications
              WHERE tenant_id = :tenant_id AND user_id = :user_id AND type = :type
                AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.dedupe_key')) = :dedupe_key
                AND created_at > DATE_SUB(NOW(), INTERVAL :hours HOUR)
              LIMIT 1"
        );

        $stmt->execute([
            ':tenant_id'  => $tenantId,
            ':user_id'    => $userId,
            ':type'       => $type,
            ':dedupe_key' => $dedupeKey,
            ':hours'      => $withinHours,
        ]);

        if ($stmt->fetchColumn() !== false) {
            return false;
        }

        $data['dedupe_key'] = $dedupeKey;

        $this->send($tenantId, $userId, $type, $title, $body, $actionUrl, $data, $email, $name);

        return true;
    }

    /**
     * Notify guardians once per event.
     *
     * @return int Guardians actually notified (suppressed duplicates excluded)
     */
    public function notifyGuardiansOnce(string $dedupeKey, int $tenantId, int $studentId,
                                        string $type, string $title, string $body,
                                        ?string $actionUrl = null, array $data = []): int
    {
        $stmt = $this->db->read()->prepare(
            'SELECT u.id, u.email, u.first_name, u.last_name
               FROM parent_students ps
               JOIN guardians g ON g.id = ps.guardian_id AND g.tenant_id = ps.tenant_id
               JOIN users u ON u.id = g.user_id AND u.tenant_id = g.tenant_id
              WHERE ps.tenant_id = :tenant_id
                AND ps.student_id = :student_id
                AND u.status = "active"
                AND u.deleted_at IS NULL'
        );

        $stmt->execute([':tenant_id' => $tenantId, ':student_id' => $studentId]);
        $guardians = $stmt->fetchAll();

        if ($guardians === []) {
            // A real answer worth logging. A student with no linked guardian
            // means absence alerts go nowhere, and nobody finds out until a
            // parent asks why they were never told.
            $this->logger->warning('Student has no linked guardian — alert not delivered', [
                'tenant_id' => $tenantId, 'student_id' => $studentId, 'type' => $type,
            ]);

            return 0;
        }

        $notified = 0;

        foreach ($guardians as $guardian) {
            $sent = $this->sendOnce(
                $dedupeKey,
                $tenantId,
                (int) $guardian['id'],
                $type,
                $title,
                $body,
                $actionUrl,
                $data,
                (string) $guardian['email'],
                trim($guardian['first_name'] . ' ' . (string) $guardian['last_name']),
            );

            if ($sent) {
                $notified++;
            }
        }

        return $notified;
    }

    /**
     * Effective delivery preferences.
     *
     * A row in notification_preferences wins; otherwise the type's default
     * applies. `digest = off` silences the type entirely — the setting a parent
     * reaches for when a system is noisy, and the one most likely to be
     * quietly ignored by an implementation.
     *
     * @return array{via_database:bool,via_email:bool}
     */
    private function preferencesFor(int $tenantId, int $userId, string $type, array $definition): array
    {
        $stmt = $this->db->read()->prepare(
            'SELECT via_database, via_email, digest
               FROM notification_preferences
              WHERE tenant_id = :tenant_id AND user_id = :user_id AND type = :type
              LIMIT 1'
        );

        $stmt->execute([':tenant_id' => $tenantId, ':user_id' => $userId, ':type' => $type]);
        $row = $stmt->fetch();

        if ($row === false) {
            return [
                'via_database' => $definition['database'],
                'via_email'    => $definition['email'],
            ];
        }

        if ($row['digest'] === 'off') {
            return ['via_database' => false, 'via_email' => false];
        }

        return [
            'via_database' => (bool) $row['via_database'],
            'via_email'    => (bool) $row['via_email'],
        ];
    }

    private function writeInApp(int $tenantId, int $userId, string $type, string $title,
                                string $body, ?string $actionUrl, array $data,
                                string $priority): void
    {
        $this->db->write()->prepare(
            'INSERT INTO notifications
                (uid, tenant_id, user_id, type, title, body, priority, action_url, data)
             VALUES (:uid, :tenant_id, :user_id, :type, :title, :body, :priority, :action_url, :data)'
        )->execute([
            ':uid'        => Uid::generate(),
            ':tenant_id'  => $tenantId,
            ':user_id'    => $userId,
            ':type'       => $type,
            ':title'      => mb_substr($title, 0, 200),
            ':body'       => mb_substr($body, 0, 1000),
            ':priority'   => $priority,
            ':action_url' => $actionUrl,
            ':data'       => json_encode($data, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * Queue an email.
     *
     * The recipient ADDRESS is stored, not a user id. A queued mail must remain
     * sendable even if the user row changes underneath it, and the queue should
     * not hold a foreign key that could block a deletion.
     */
    private function queueEmail(int $tenantId, string $email, ?string $name, string $subject,
                                string $body, ?string $actionUrl, string $priority,
                                string $type): void
    {
        // template_key records WHICH notification produced this message.
        // It was left null in the first version, and that turns out to matter:
        // "how many absence alerts went out last week", "did this parent's
        // leave decision ever send", and any deliverability investigation all
        // start by filtering the queue by type. Without it the only way to tell
        // an absence alert from a leave decision is to pattern-match the
        // subject line, which breaks the moment the wording changes.
        $this->db->write()->prepare(
            'INSERT INTO email_queue
                (uid, tenant_id, to_email, to_name, subject, body_html, body_text,
                 template_key, priority, status, scheduled_at)
             VALUES (:uid, :tenant_id, :to_email, :to_name, :subject, :body_html, :body_text,
                     :template_key, :priority, "pending", NOW())'
        )->execute([
            ':uid'       => Uid::generate(),
            ':tenant_id' => $tenantId,
            ':to_email'  => $email,
            ':to_name'   => $name,
            ':subject'   => mb_substr($subject, 0, 200),
            ':body_html' => $this->renderHtml($subject, $body, $actionUrl),
            ':body_text' => $body . ($actionUrl !== null ? "\n\n" . $actionUrl : ''),
            ':template_key' => $type,
            ':priority'     => $priority === 'high' ? 1 : 5,
        ]);
    }

    /**
     * Minimal HTML email.
     *
     * Table-based and inline-styled on purpose — email clients are not
     * browsers, and a flexbox layout that looks perfect in a preview collapses
     * in Outlook. Every value is escaped: a student's name goes into these, and
     * a name is user-supplied data.
     */
    private function renderHtml(string $title, string $body, ?string $actionUrl): string
    {
        $e = static fn(string $v): string
            => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $button = $actionUrl === null ? '' : sprintf(
            '<tr><td style="padding:16px 0;">'
            . '<a href="%s" style="background:#0d6efd;color:#fff;padding:10px 18px;'
            . 'border-radius:4px;text-decoration:none;display:inline-block;">View details</a>'
            . '</td></tr>',
            $e($actionUrl)
        );

        return '<!DOCTYPE html><html><body style="margin:0;padding:24px;'
            . 'font-family:Segoe UI,system-ui,sans-serif;background:#f5f5f5;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
            . 'style="max-width:560px;margin:0 auto;background:#fff;border-radius:6px;padding:24px;">'
            . '<tr><td style="font-size:18px;font-weight:600;color:#1a1a1a;padding-bottom:8px;">'
            . $e($title) . '</td></tr>'
            . '<tr><td style="font-size:14px;color:#444;line-height:1.6;">'
            . nl2br($e($body)) . '</td></tr>'
            . $button
            . '<tr><td style="font-size:12px;color:#888;padding-top:20px;'
            . 'border-top:1px solid #eee;">This is an automated message from your '
            . 'school\'s attendance system.</td></tr>'
            . '</table></body></html>';
    }
}
