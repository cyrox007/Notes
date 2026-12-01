<?php

declare(strict_types=1);

namespace App\Services\Notifications;

require_once dirname(__DIR__, 3) . '/core/DatabaseManager.php';
require_once __DIR__ . '/NotificationRecipientResolver.php';
require_once dirname(__DIR__) . '/PermissionService.php';

use App\Services\PermissionService;
use Core\DatabaseManager;

final class DatabaseNotificationRecipientResolver implements NotificationRecipientResolver
{
    public function __construct(private ?DatabaseManager $db = null)
    {
        $this->db ??= DatabaseManager::getInstance();
    }

    public function eligibleUserIds(array $requestedUserIds): array
    {
        $requested = $this->normalize($requestedUserIds);
        if ($requested === []) {
            return [];
        }

        [$placeholders, $params] = $this->placeholders($requested, 'recipient');
        $rows = $this->db->fetchAll(
            'SELECT id
             FROM users
             WHERE id IN (' . implode(', ', $placeholders) . ')
               AND is_active = 1
               AND account_status = \'active\'
               AND deletion_requested_at IS NULL
               AND anonymized_at IS NULL',
            $params
        );

        $eligible = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $eligible[$id] = true;
            }
        }

        return array_values(array_filter(
            $requested,
            static fn (int $userId): bool => isset($eligible[$userId])
        ));
    }

    /**
     * Повторная проверка перед отправкой: захват задания не сохраняет право.
     * Для известных предметных событий читаются только признаки доступности,
     * без загрузки содержимого задачи, события или сообщения.
     */
    public function canDeliver(array $job): bool
    {
        $userId = (int) ($job['recipient_user_id'] ?? 0);
        if ($userId < 1 || $this->eligibleUserIds([$userId]) === []) {
            return false;
        }
        $source = (string) ($job['source_name'] ?? '');
        $permission = match ($source) {
            'tasks' => 'tasks.use',
            'calendar' => 'calendar.use',
            'messenger' => 'messenger.use',
            'core' => 'admin.settings.manage',
            default => null,
        };
        if ($permission !== null && !(new PermissionService($this->db))->hasPermission($userId, $permission)) {
            return false;
        }
        $event = (string) ($job['event_name'] ?? '');
        $payload = json_decode((string) ($job['payload_json'] ?? ''), true);
        $payload = is_array($payload) ? $payload : [];
        $uid = $payload['task_uid'] ?? null;
        switch ($event) {
            case 'tasks.reminder_due':
                $reminderId = $payload['reminder_id'] ?? null;
                $scheduled = $payload['reminder_time'] ?? null;
                if ($source !== 'tasks' || !is_string($uid) || $uid === ''
                    || !is_int($reminderId) || $reminderId < 1 || !is_string($scheduled)) return false;
                return $this->db->fetchValue(
                    "SELECT 1 FROM task_reminders r JOIN tasks t ON t.id=r.task_id
                     WHERE r.id=:reminder AND r.reminder_time=:scheduled AND r.is_sent=1
                       AND t.uid=:uid AND t.user_id=:user AND t.is_deleted=0
                       AND t.archived_at IS NULL AND t.status NOT IN ('completed','cancelled') LIMIT 1",
                    [':reminder' => $reminderId, ':scheduled' => $scheduled, ':uid' => $uid, ':user' => $userId]
                ) !== null;
            case 'tasks.overdue_repeat':
                if ($source !== 'tasks' || !is_string($uid) || $uid === '') return false;
                return $this->db->fetchValue(
                    'SELECT 1 FROM tasks WHERE uid=:uid AND user_id=:user
                     AND is_deleted=0 AND archived_at IS NULL LIMIT 1',
                    [':uid' => $uid, ':user' => $userId]
                ) !== null;
            case 'tasks.board_assigned':
            case 'tasks.board_overdue_repeat':
                if ($source !== 'tasks' || !is_string($uid) || $uid === '') return false;
                return $this->db->fetchValue(
                    "SELECT 1 FROM task_board_items i
                     JOIN task_boards b ON b.id=i.board_id
                     JOIN task_board_assignees a ON a.task_id=i.id AND a.user_id=:assignee
                     LEFT JOIN task_board_members m ON m.board_id=b.id AND m.user_id=:member
                     WHERE i.uid=:uid AND i.is_deleted=0 AND i.archived_at IS NULL
                       AND b.is_archived=0
                       AND (b.owner_user_id=:owner OR m.user_id IS NOT NULL OR b.audience='all_active')
                     LIMIT 1",
                    [':uid' => $uid, ':assignee' => $userId, ':member' => $userId, ':owner' => $userId]
                ) !== null;
            case 'calendar.reminder_due':
                $uid = $payload['event_uid'] ?? null;
                if ($source !== 'calendar' || !is_string($uid) || $uid === '') return false;
                return $this->db->fetchValue(
                    "SELECT 1 FROM calendar_events WHERE uid=:uid AND owner_user_id=:user
                     AND status='active' LIMIT 1",
                    [':uid' => $uid, ':user' => $userId]
                ) !== null;
            case 'messenger.message_received':
                $dialog = $payload['dialog_uid'] ?? null;
                $message = $payload['message_uid'] ?? null;
                if ($source !== 'messenger' || !is_string($dialog) || !is_string($message)
                    || $dialog === '' || $message === '') return false;
                return $this->db->fetchValue(
                    'SELECT 1 FROM dialogs d
                     JOIN user_to_dialogs m ON m.dialog_id=d.id AND m.user_id=:member AND m.is_deleted=0
                     JOIN messages msg ON msg.dialog_id=d.id AND msg.uid=:message AND msg.is_deleted=0
                     WHERE d.uid=:dialog AND NOT EXISTS (
                         SELECT 1 FROM message_user_deletions x WHERE x.message_id=msg.id AND x.user_id=:viewer
                     ) LIMIT 1',
                    [':dialog' => $dialog, ':message' => $message, ':member' => $userId, ':viewer' => $userId]
                ) !== null;
            default:
                return true;
        }
    }

    /**
     * @param list<int> $userIds
     * @return array{0:list<string>,1:array<string,int>}
     */
    private function placeholders(array $userIds, string $prefix): array
    {
        $placeholders = [];
        $params = [];

        foreach ($userIds as $index => $userId) {
            $name = ':' . $prefix . '_' . $index;
            $placeholders[] = $name;
            $params[$name] = $userId;
        }

        return [$placeholders, $params];
    }

    /**
     * @param list<int> $userIds
     * @return list<int>
     */
    private function normalize(array $userIds): array
    {
        $normalized = [];
        foreach ($userIds as $userId) {
            $userId = (int) $userId;
            if ($userId > 0) {
                $normalized[$userId] = $userId;
            }
        }

        return array_values($normalized);
    }
}
