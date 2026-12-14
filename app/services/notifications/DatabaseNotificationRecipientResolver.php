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
    public function canDeliver(array $job, bool $lockCalendar = false): bool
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
            case 'tasks.board_completed':
                $version = $payload['task_version'] ?? null;
                $completedAt = $payload['completed_at'] ?? null;
                if ($source !== 'tasks' || (int) ($job['event_version'] ?? 0) !== 1
                    || !is_string($uid) || preg_match('/^[a-f0-9]{32}$/D', $uid) !== 1
                    || !is_int($version) || $version < 1 || !is_string($completedAt)) return false;
                return $this->db->fetchValue(
                    "SELECT 1 FROM task_board_items i JOIN task_boards b ON b.id=i.board_id
                     WHERE i.uid=:uid AND b.owner_user_id=:user AND b.is_archived=0
                       AND i.is_deleted=0 AND i.archived_at IS NULL AND i.status='completed'
                       AND i.version>=:version AND i.completed_at=:completed LIMIT 1" . ($lockCalendar ? ' FOR UPDATE' : ''),
                    [':uid' => $uid, ':user' => $userId, ':version' => $version, ':completed' => $completedAt]
                ) !== null;
            case 'tasks.board_completion_notice':
                if ($source !== 'tasks' || !is_string($uid) || preg_match('/^[a-f0-9]{32}$/D', $uid) !== 1) return false;
                return $this->db->fetchValue(
                    "SELECT 1 FROM task_board_items i JOIN task_boards b ON b.id=i.board_id
                     JOIN task_board_members m ON m.board_id=b.id AND m.user_id=:user
                     WHERE i.uid=:uid AND i.is_deleted=0 AND i.archived_at IS NULL AND b.is_archived=0 LIMIT 1",
                    [':uid' => $uid, ':user' => $userId]
                ) !== null;
            case 'tasks.personal_completed':
                $version = $payload['task_version'] ?? null;
                $completedAt = $payload['completed_at'] ?? null;
                if ($source !== 'tasks' || (int) ($job['event_version'] ?? 0) !== 1
                    || !is_string($uid) || preg_match('/^[a-f0-9]{32}$/D', $uid) !== 1
                    || !is_int($version) || $version < 1 || !is_string($completedAt)) return false;
                return $this->db->fetchValue(
                    "SELECT 1 FROM tasks WHERE uid=:uid AND user_id=:user
                       AND is_deleted=0 AND archived_at IS NULL AND status='completed'
                       AND version>=:version AND completed_at=:completed LIMIT 1" . ($lockCalendar ? ' FOR UPDATE' : ''),
                    [':uid' => $uid, ':user' => $userId, ':version' => $version, ':completed' => $completedAt]
                ) !== null;
            case 'tasks.morning_digest':
                // Согласие на сводку независимо от подписки на канал и интервала повторов.
                return $source === 'tasks' && $this->db->fetchValue(
                    'SELECT 1 FROM task_morning_digest_settings WHERE user_id=:user AND enabled=1 LIMIT 1',
                    [':user' => $userId]
                ) !== null;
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
                $today = self::overdueDayStart($payload['date'] ?? null);
                if ($source !== 'tasks' || !is_string($uid) || $uid === '' || $today === null) return false;
                // Сравниваем с местным календарным днём публикации, а не с часовым поясом worker.
                return $this->db->fetchValue(
                    "SELECT 1 FROM tasks WHERE uid=:uid AND user_id=:user
                     AND is_deleted=0 AND archived_at IS NULL
                     AND status NOT IN ('completed','cancelled') AND due_date < :today LIMIT 1",
                    [':uid' => $uid, ':user' => $userId, ':today' => $today]
                ) !== null;
            case 'tasks.board_assigned':
            case 'tasks.board_overdue_repeat':
                if ($source !== 'tasks' || !is_string($uid) || $uid === '') return false;
                $params = [':uid' => $uid, ':assignee' => $userId, ':member' => $userId, ':owner' => $userId];
                $sql = "SELECT 1 FROM task_board_items i
                     JOIN task_boards b ON b.id=i.board_id
                     JOIN task_board_assignees a ON a.task_id=i.id AND a.user_id=:assignee
                     LEFT JOIN task_board_members m ON m.board_id=b.id AND m.user_id=:member
                     WHERE i.uid=:uid AND i.is_deleted=0 AND i.archived_at IS NULL
                       AND b.is_archived=0
                       AND (b.owner_user_id=:owner OR m.user_id IS NOT NULL OR b.audience='all_active')";
                // Назначение не зависит от срока. Только повтор просрочки требует актуального срока и статуса.
                if ($event === 'tasks.board_overdue_repeat') {
                    $today = self::overdueDayStart($payload['date'] ?? null);
                    if ($today === null) return false;
                    $sql .= " AND i.status NOT IN ('completed','cancelled') AND i.due_date < :today";
                    $params[':today'] = $today;
                }
                return $this->db->fetchValue($sql . ' LIMIT 1', $params) !== null;
            case 'calendar.reminder_due':
                return $source === 'calendar' && $this->calendarReminderIsCurrent($userId, $payload, (int) ($job['event_version'] ?? 1), $lockCalendar);
            case 'messenger.message_received':
                $dialog = $payload['dialog_uid'] ?? null;
                $message = $payload['message_uid'] ?? null;
                if ($source !== 'messenger' || !is_string($dialog) || !is_string($message)
                    || $dialog === '' || $message === '') return false;
                return $this->db->fetchValue(
                    'SELECT 1 FROM dialogs d
                     JOIN user_to_dialogs m ON m.dialog_id=d.id AND m.user_id=:member AND m.is_deleted=0
                     JOIN messages msg ON msg.dialog_id=d.id AND msg.uid=:message AND msg.is_deleted=0
                     WHERE d.uid=:dialog
                       AND (m.muted_until IS NULL OR m.muted_until<=UTC_TIMESTAMP())
                       AND NOT EXISTS (
                         SELECT 1 FROM message_user_deletions x WHERE x.message_id=msg.id AND x.user_id=:viewer
                     ) LIMIT 1',
                    [':dialog' => $dialog, ':message' => $message, ':member' => $userId, ':viewer' => $userId]
                ) !== null;
            default:
                return true;
        }
    }

    /** Начало местного календарного дня, сохранённого при публикации просрочки. */
    private static function overdueDayStart(mixed $date): ?string
    {
        if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) return null;
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
        return $day !== false && $day->format('Y-m-d') === $date ? $date . ' 00:00:00' : null;
    }

    /** Проверяет конкретный экземпляр и действующий набор смещений, в том числе старые события v1. */
    private function calendarReminderIsCurrent(int $userId, array $payload, int $version, bool $lock = false): bool
    {
        $uid = $payload['event_uid'] ?? null;
        $occurrence = $payload['occurrence_start_utc'] ?? null;
        $offset = $payload['offset_seconds'] ?? null;
        $reminderId = $payload['reminder_id'] ?? null;
        if (!is_string($uid) || $uid === '' || !is_string($occurrence)
            || !is_int($offset) || $offset < 0 || $offset > 2592000
            || !in_array($version, [1, 2], true)
            || ($version === 2 && (!is_int($reminderId) || $reminderId < 1))) {
            return false;
        }
        $utc = new \DateTimeZone('UTC');
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $occurrence, $utc);
        if ($start === false || $start->format('Y-m-d\\TH:i:s\\Z') !== $occurrence) {
            return false;
        }
        $params = [':uid' => $uid, ':user' => $userId, ':occurrence' => $start->format('Y-m-d H:i:s'), ':offset' => $offset,
            ':remind_at' => $start->modify('-' . $offset . ' seconds')->format('Y-m-d H:i:s')];
        $sql = "SELECT e.starts_at_utc,e.timezone,e.recurrence_rule FROM calendar_events e
                JOIN calendar_reminders r ON r.event_id=e.id
                JOIN calendar_event_reminder_offsets o ON o.event_id=e.id AND o.offset_seconds=r.offset_seconds
                WHERE e.uid=:uid AND e.owner_user_id=:user AND e.status='active'
                  AND r.state='published' AND r.occurrence_start_utc=:occurrence
                  AND r.offset_seconds=:offset AND r.remind_at_utc=:remind_at";
        if ($version === 2) {
            $sql .= ' AND r.id=:reminder';
            $params[':reminder'] = $reminderId;
        } else {
            // Старое задание не должно ожить после удаления и повторного добавления той же записи.
            $sql .= " AND NOT EXISTS (SELECT 1 FROM notification_events n
                WHERE n.event_name='calendar.reminder_due' AND n.idempotency_key=CONCAT(:legacy_key, ':r', r.id))";
            $params[':legacy_key'] = 'calendar.reminder:' . $uid . ':' . $start->format('Ymd\\THis\\Z') . ':' . $offset;
        }
        if ($lock && !$this->db->inTransaction()) {
            throw new \LogicException('Проверка источника автоматизации требует транзакцию');
        }
        $row = $this->db->fetchOne($sql . ' LIMIT 1' . ($lock ? ' LOCK IN SHARE MODE' : ''), $params);
        if ($row === null || ($payload['timezone'] ?? null) !== $row['timezone']) {
            return false;
        }
        require_once dirname(__DIR__, 3) . '/modules/calendar/services/CalendarRecurrence.php';
        try {
            return (new \Modules\Calendar\Services\CalendarRecurrence())->occurrences(
                new \DateTimeImmutable((string) $row['starts_at_utc'], $utc),
                (string) $row['timezone'], $row['recurrence_rule'], $start, $start, 1
            ) !== [];
        } catch (\InvalidArgumentException) {
            return false;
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
