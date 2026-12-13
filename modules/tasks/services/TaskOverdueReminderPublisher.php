<?php

declare(strict_types=1);

namespace Modules\Tasks;

require_once __DIR__ . '/TaskReminderRepeatPolicy.php';

use App\Services\Notifications\NotificationEvent;
use App\Services\PermissionService;
use App\Services\Notifications\NotificationService;
use Core\DatabaseManager;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Публикует запланированные напоминания и повторяет напоминание о незавершённой просроченной личной задаче
 * не чаще одного раза за календарный день пользователя.
 * Внешний канал выбирает единая платформа уведомлений.
 */
final class TaskOverdueReminderPublisher
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly NotificationService $notifications
    ) {
    }

    /** @return array{users:int,published:int} */
    public function run(?DateTimeImmutable $instant = null, int $pageSize = 100): array
    {
        if ($pageSize < 1 || $pageSize > 500) {
            throw new InvalidArgumentException('Размер страницы должен быть в пределах 1–500');
        }

        $instant = ($instant ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'));
        require_once dirname(__DIR__, 3) . '/app/services/PermissionService.php';
        $permissions = new PermissionService($this->db);
        $cursor = 0;
        $users = 0;
        $published = $this->publishScheduled($instant, $pageSize);
        while (true) {
            $recipients = $this->db->fetchAll(
                "SELECT p.user_id,p.timezone,
                        COALESCE(s.repeat_interval_days,s.enabled) AS repeat_interval_days
                 FROM task_user_preferences p
                 JOIN task_morning_digest_settings s ON s.user_id=p.user_id
                 JOIN users u ON u.id=p.user_id
                 WHERE p.user_id>:cursor AND COALESCE(s.repeat_interval_days,s.enabled)>0
                   AND u.is_active=1 AND u.account_status='active'
                   AND u.deletion_requested_at IS NULL AND u.anonymized_at IS NULL
                 ORDER BY p.user_id LIMIT " . $pageSize,
                [':cursor' => $cursor]
            );
            if ($recipients === []) {
                break;
            }
            foreach ($recipients as $recipient) {
                $cursor = (int) $recipient['user_id'];
                try {
                    $local = $instant->setTimezone(new DateTimeZone((string) $recipient['timezone']));
                } catch (\Throwable) {
                    continue;
                }
                // Повтор выполняется в 09:00 по местному времени, после утренней сводки.
                if ((int) $local->format('H') !== 9) {
                    continue;
                }
                $interval = (int) $recipient['repeat_interval_days'];
                if (!in_array($interval, [1, 3, 7], true) || !$permissions->hasPermission($cursor, 'tasks.use')) {
                    continue;
                }
                ++$users;
                $date = $local->format('Y-m-d');
                $this->publishForUser($cursor, $date, $instant, $pageSize, $interval, $published);
            }
        }
        return ['users' => $users, 'published' => $published];
    }

    /** Запланированные напоминания не зависят от окна повторов просрочки. */
    private function publishScheduled(DateTimeImmutable $instant, int $pageSize): int
    {
        // Старые DATETIME Tasks хранят календарное время установки, не UTC.
        $now = $instant->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        $cursor = 0;
        $published = 0;
        $eligible = " FROM task_reminders r JOIN tasks t ON t.id=r.task_id
            JOIN users u ON u.id=t.user_id
            WHERE r.is_sent=0 AND r.reminder_time<=:now
              AND t.is_deleted=0 AND t.archived_at IS NULL
              AND t.status NOT IN ('completed','cancelled')
              AND u.is_active=1 AND u.account_status='active'
              AND u.deletion_requested_at IS NULL AND u.anonymized_at IS NULL";
        while (true) {
            $rows = $this->db->fetchAll('SELECT r.id' . $eligible . ' AND r.id>:cursor ORDER BY r.id LIMIT ' . $pageSize,
                [':now' => $now, ':cursor' => $cursor]);
            if ($rows === []) {
                return $published;
            }
            foreach ($rows as $row) {
                $cursor = (int) $row['id'];
                if ($this->publishScheduledRow($cursor, $eligible, $now, $instant)) {
                    ++$published;
                }
            }
        }
    }

    private function publishScheduledRow(int $id, string $eligible, string $now, DateTimeImmutable $instant): bool
    {
        require_once dirname(__DIR__, 3) . '/app/services/PermissionService.php';
        $this->db->beginTransaction();
        try {
            // Повторная выборка под блокировкой исключает конкурирующую публикацию
            // или уведомление по уже изменённому напоминанию.
            $row = $this->db->fetchOne(
                'SELECT r.reminder_time,t.uid,t.user_id' . $eligible . ' AND r.id=:id FOR UPDATE',
                [':now' => $now, ':id' => $id]);
            if ($row === null || !(new PermissionService($this->db))->hasPermission((int) $row['user_id'], 'tasks.use')) {
                $this->db->endTransaction(true);
                return false;
            }
            $uid = (string) $row['uid'];
            $scheduled = (string) $row['reminder_time'];
            $result = $this->notifications->publish(new NotificationEvent(
                name: 'tasks.reminder_due',
                version: 1,
                idempotencyKey: 'tasks:reminder:' . $uid . ':' . $id . ':' . $scheduled,
                source: 'tasks',
                category: 'tasks.reminders',
                importance: NotificationEvent::IMPORTANCE_NORMAL,
                title: 'Напоминание о задаче',
                body: 'Наступило запланированное время напоминания. Откройте задачу в Notes.',
                recipientUserIds: [(int) $row['user_id']],
                payload: ['task_uid' => $uid, 'reminder_id' => $id, 'reminder_time' => $scheduled],
                targetPath: '/tasks?task=' . rawurlencode($uid),
                occurredAt: $instant
            ));
            $published = $result['notification_ids'] !== [];
            if ($published) {
                // is_sent означает публикацию в центре, а не подтверждение внешнего шлюза.
                $this->db->execute('UPDATE task_reminders SET is_sent=1,sent_at=:now WHERE id=:id AND is_sent=0',
                    [':now' => $now, ':id' => $id]);
            }
            $this->db->endTransaction(true);
            return $published;
        } catch (Throwable $error) {
            $this->db->endTransaction(false);
            throw $error;
        }
    }

    private function publishForUser(
        int $userId,
        string $date,
        DateTimeImmutable $instant,
        int $pageSize,
        int $intervalDays,
        int &$published
    ): void {
        $taskId = 0;
        while (true) {
            $tasks = $this->db->fetchAll(
                "SELECT id,uid,due_date
                 FROM tasks
                 WHERE user_id=:user AND id>:after_id AND is_deleted=0
                   AND archived_at IS NULL AND due_date IS NOT NULL
                   AND due_date < :today AND status NOT IN ('completed','cancelled')
                 ORDER BY id LIMIT " . $pageSize,
                [':user' => $userId, ':after_id' => $taskId, ':today' => $date . ' 00:00:00']
            );
            if ($tasks === []) {
                return;
            }
            foreach ($tasks as $task) {
                $taskId = (int) $task['id'];
                $uid = (string) $task['uid'];
                if (!TaskReminderRepeatPolicy::due((string) $task['due_date'], $date, $intervalDays)) {
                    continue;
                }
                // Содержимое задачи не отправляется наружу, только ссылка и общий текст.
                $this->notifications->publish(new NotificationEvent(
                    name: 'tasks.overdue_repeat',
                    version: 1,
                    idempotencyKey: 'tasks:overdue:' . $userId . ':' . $uid . ':' . $date,
                    source: 'tasks',
                    category: 'tasks.reminders',
                    importance: NotificationEvent::IMPORTANCE_NORMAL,
                    title: 'Просроченная задача',
                    body: 'В вашем списке остаётся незавершённая просроченная задача.',
                    recipientUserIds: [$userId],
                    payload: ['task_uid' => $uid, 'date' => $date],
                    targetPath: '/tasks',
                    occurredAt: $instant
                ));
                ++$published;
            }
            // Неполная страница завершает текущий проход; новые задачи увидит следующий цикл.
            if (count($tasks) < $pageSize) {
                return;
            }
        }
    }
}
