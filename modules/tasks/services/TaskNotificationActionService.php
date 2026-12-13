<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Services\PermissionService;
use App\Services\TaskBoardService;
use Core\DatabaseManager;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use Modules\Tasks\TaskBoardAcceptanceService;

/**
 * Действия по собственным уведомлениям; личные и командные задачи разделены.
 * Повторы безопасно обрабатываются штатным хранилищем изменяющих команд Tasks.
 */
final class TaskNotificationActionService
{
    public function __construct(private ?DatabaseManager $db = null)
    {
        $this->db ??= DatabaseManager::getInstance();
    }

    /** @return array<string,mixed> */
    public function complete(int $userId, int $notificationId, ?int $expectedVersion = null): array
    {
        $task = $this->loadTask($userId, $notificationId);
        $uid = (string) $task['uid'];
        $version = (int) $task['version'];
        if ($expectedVersion !== null && $version !== $expectedVersion) {
            throw new DomainException('Задача изменилась. Откройте актуальное уведомление', 409);
        }
        if ($task['status'] === 'completed') {
            return ['success' => true, 'already_completed' => true, 'task_uid' => $uid];
        }

        $commandId = 'notification-task-complete-' . $notificationId;
        if ($expectedVersion !== null) {
            $commandId .= '-v' . $expectedVersion;
        }
        return (new TaskVersionMutationService($this->db))->mutateOwned(
            $userId,
            $uid,
            $expectedVersion ?? $version,
            $commandId,
            'task.status',
            ['status' => 'completed', 'completed_at' => date('Y-m-d H:i:s')]
        );
    }

    /** @return array<string,mixed> */
    public function postpone(int $userId, int $notificationId, int $expectedVersion, string $dueDate): array
    {
        $task = $this->loadTask($userId, $notificationId);
        if ((int) $task['version'] !== $expectedVersion) {
            throw new DomainException('Задача изменилась. Откройте актуальное уведомление', 409);
        }
        if (in_array($task['status'], ['completed', 'cancelled'], true)) {
            throw new DomainException('Завершённую или отменённую задачу нельзя отложить', 409);
        }
        self::validatePostponeDate($dueDate);
        if ($task['due_date'] !== null && $dueDate <= $task['due_date']) {
            throw new InvalidArgumentException('Новый срок должен быть позже текущего');
        }

        return (new TaskVersionMutationService($this->db))->mutateOwned(
            $userId,
            (string) $task['uid'],
            $expectedVersion,
            'notification-task-postpone-' . $notificationId . '-v' . $expectedVersion,
            'task.update',
            ['due_date' => $dueDate]
        );
    }

    /** DATETIME задачи использует календарное время установки, как обычная форма Tasks. */
    public static function validatePostponeDate(string $dueDate): void
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $dueDate);
        if (!$date instanceof DateTimeImmutable || $date->format('Y-m-d H:i:s') !== $dueDate
            || $date <= new DateTimeImmutable('now')) {
            throw new InvalidArgumentException('Укажите корректный срок в будущем');
        }
    }

    public function currentVersion(int $userId, int $notificationId): int
    {
        return (int) $this->loadTask($userId, $notificationId)['version'];
    }

    /** Выдача ссылки использует те же права и источник, что и подтверждение. */
    public function personalVersionForDelivery(int $userId, int $notificationId, string $uid): ?int
    {
        $task = $this->loadTask($userId, $notificationId);
        $version = (int) $task['version'];
        if ($task['uid'] !== $uid || $version < 1
            || in_array($task['status'], ['completed', 'cancelled'], true)) {
            return null;
        }
        return $version;
    }

    public const BOARD_EVENT = 'tasks.board_overdue_repeat';

    public static function isBoardEvent(string $eventName): bool
    {
        return in_array($eventName, [self::BOARD_EVENT, 'tasks.board_assigned'], true);
    }

    /** @return array{route:string,query:array<string,string>} */
    public function openTarget(int $userId, int $notificationId): array
    {
        $notice = $this->loadNotice($userId, $notificationId);
        $uid = self::taskUidFromEvent($notice);
        if ($uid === null) {
            throw new DomainException('Задача недоступна', 404);
        }
        if (self::isBoardEvent((string) ($notice['event_name'] ?? ''))) {
            $task = (new TaskBoardService($this->db))->taskForUser($userId, $uid);
            return ['route' => 'task_boards', 'query' => ['board' => (string) $task['board_uid'], 'task' => $uid]];
        }
        $this->loadPersonalTask($userId, $notice, true);
        return ['route' => 'tasks', 'query' => ['task' => $uid]];
    }

    public function boardVersion(int $userId, int $notificationId): ?int
    {
        $notice = $this->loadNotice($userId, $notificationId);
        if (($notice['source_name'] ?? null) !== 'tasks' || !self::isBoardEvent((string) ($notice['event_name'] ?? ''))) {
            return null;
        }
        $uid = self::taskUidFromEvent($notice);
        if ($uid === null) {
            throw new DomainException('Для этого уведомления нет действия по задаче', 422);
        }
        return (new TaskBoardAcceptanceService($this->db))->availableVersion($userId, $uid);
    }

    /** @return array<string,mixed> */
    public function acceptBoardTask(int $userId, int $notificationId, int $expectedVersion): array
    {
        $notice = $this->loadNotice($userId, $notificationId);
        $uid = self::taskUidFromEvent($notice);
        if (!self::isBoardEvent((string) ($notice['event_name'] ?? '')) || $uid === null) {
            throw new DomainException('Для этого уведомления нет командного действия', 422);
        }
        return (new TaskBoardAcceptanceService($this->db))->accept(
            $userId, $uid, $expectedVersion,
            'notification-board-accept-' . $notificationId . '-v' . $expectedVersion
        );
    }

    /** @return array<string,mixed> */
    private function loadNotice(int $userId, int $notificationId): array
    {
        if ($userId < 1 || $notificationId < 1) {
            throw new InvalidArgumentException('Недопустимый пользователь или уведомление');
        }

        (new PermissionService($this->db))->requirePermission($userId, 'tasks.use');

        $notice = $this->db->fetchOne(
            'SELECT e.source_name, e.event_name, e.payload_json
             FROM notifications n
             JOIN notification_events e ON e.id = n.event_id
             WHERE n.id = :notification AND n.recipient_user_id = :user
             LIMIT 1',
            [':notification' => $notificationId, ':user' => $userId]
        );
        if ($notice === null) {
            throw new DomainException('Уведомление недоступно', 404);
        }

        return $notice;
    }

    /** @return array<string,mixed> */
    private function loadTask(int $userId, int $notificationId): array
    {
        return $this->loadPersonalTask($userId, $this->loadNotice($userId, $notificationId));
    }

    /** @param array<string,mixed> $notice @return array<string,mixed> */
    private function loadPersonalTask(int $userId, array $notice, bool $allowArchived = false): array
    {
        $uid = self::taskUidFromEvent($notice);
        if ($uid === null || self::isBoardEvent((string) ($notice['event_name'] ?? ''))) {
            throw new DomainException('Для этого уведомления нет действия по личной задаче', 422);
        }

        $task = $this->db->fetchOne(
            'SELECT uid, version, status, archived_at, due_date
             FROM tasks
             WHERE uid = :uid AND user_id = :user AND is_deleted = 0
             LIMIT 1',
            [':uid' => $uid, ':user' => $userId]
        );
        if ($task === null) {
            throw new DomainException('Задача больше не доступна', 404);
        }
        if (!$allowArchived && $task['archived_at'] !== null) {
            throw new DomainException('Архивную задачу нельзя изменить из уведомления', 409);
        }
        return $task;
    }

    /** @param array<string,mixed> $event */
    public static function taskUidFromEvent(array $event): ?string
    {
        if (($event['source_name'] ?? null) !== 'tasks'
            || !is_string($event['event_name'] ?? null)
            || !str_starts_with($event['event_name'], 'tasks.')) {
            return null;
        }

        $payload = json_decode((string) ($event['payload_json'] ?? ''), true);
        if (!is_array($payload) || array_is_list($payload)) {
            return null;
        }

        $uid = $payload['task_uid'] ?? null;
        return is_string($uid) && preg_match('/^[a-f0-9]{32}$/D', $uid) === 1 ? $uid : null;
    }
}
