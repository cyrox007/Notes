<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use Core\DatabaseManager;
use DomainException;
use InvalidArgumentException;

/**
 * Одноразовое разрешение на подтверждение действия.
 * Токен хранится только в виде SHA-256 и никогда не используется в GET для изменения данных.
 */
final class NotificationActionTokenStore
{
    public const TTL_SECONDS = 900;
    public const TASK_ACTIONS = 'task_actions';
    public const BOARD_ACCEPT = 'accept_board_task';

    public function __construct(private ?DatabaseManager $db = null)
    {
        $this->db ??= DatabaseManager::getInstance();
    }

    public function issue(int $userId, int $notificationId, string $action, ?int $expectedVersion = null): string
    {
        self::validateIdentity($userId, $notificationId, $action);
        if (in_array($action, [self::TASK_ACTIONS, self::BOARD_ACCEPT], true) && $expectedVersion === null) {
            throw new InvalidArgumentException('Для внешних действий требуется версия задачи');
        }
        $exists = $this->db->fetchValue(
            'SELECT id FROM notifications WHERE id = :notification AND recipient_user_id = :user LIMIT 1',
            [':notification' => $notificationId, ':user' => $userId]
        );
        if ($exists === null) {
            throw new DomainException('Уведомление недоступно', 404);
        }
        $token = bin2hex(random_bytes(32));
        $this->db->execute(
            'INSERT INTO notification_action_tokens
             (token_hash, user_id, notification_id, action_name, expires_at, created_at)
             VALUES (:hash, :user, :notification, :action, :expires, UTC_TIMESTAMP())',
            [
                ':hash' => self::tokenHash($token, $expectedVersion),
                ':user' => $userId,
                ':notification' => $notificationId,
                ':action' => $action,
                ':expires' => gmdate('Y-m-d H:i:s', time() + self::TTL_SECONDS),
            ]
        );
        return $token;
    }

    /** Выдача внешней ссылки только для актуальной личной задачи. */
    public function issueForTask(int $userId, int $notificationId, string $uid): ?string
    {
        $root = dirname(__DIR__, 3);
        require_once $root . '/app/services/PermissionService.php';
        require_once $root . '/modules/tasks/services/TaskNotificationActionService.php';
        try {
            $version = (new \App\Services\Tasks\TaskNotificationActionService($this->db))
                ->personalVersionForDelivery($userId, $notificationId, $uid);
        } catch (DomainException) {
            return null;
        }
        return $version === null ? null : $this->issue($userId, $notificationId, self::TASK_ACTIONS, $version);
    }

    /** Командная область выдаётся только после проверки штатным сервисом Tasks. */
    public function issueForBoardTask(int $userId, int $notificationId): ?string
    {
        $root = dirname(__DIR__, 3);
        require_once $root . '/core/MutationCommandStore.php';
        require_once $root . '/app/services/PermissionService.php';
        require_once $root . '/modules/tasks/services/TaskBoardAcceptanceService.php';
        require_once $root . '/modules/tasks/services/TaskNotificationActionService.php';
        try {
            $version = (new \App\Services\Tasks\TaskNotificationActionService($this->db))
                ->boardVersion($userId, $notificationId);
        } catch (DomainException) {
            return null;
        }
        return $version === null ? null : $this->issue($userId, $notificationId, self::BOARD_ACCEPT, $version);
    }

    public function inspect(int $userId, string $token, string $action, ?int $expectedVersion = null): ?int
    {
        self::validateToken($userId, $token, $action);
        $row = $this->db->fetchOne(
            'SELECT notification_id FROM notification_action_tokens
             WHERE token_hash = :hash AND user_id = :user AND action_name = :action
               AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP()
             LIMIT 1',
            [':hash' => self::tokenHash($token, $expectedVersion), ':user' => $userId, ':action' => $action]
        );
        return $row === null ? null : (int) $row['notification_id'];
    }

    public function consume(int $userId, int $notificationId, string $token, string $action, ?int $expectedVersion = null): bool
    {
        self::validateIdentity($userId, $notificationId, $action);
        self::validateToken($userId, $token, $action);
        // Одно атомарное изменение: два конкурентных запроса не смогут
        // одновременно получить право выполнить одну команду.
        $updated = $this->db->execute(
            'UPDATE notification_action_tokens
             SET consumed_at = UTC_TIMESTAMP()
             WHERE token_hash = :hash AND user_id = :user
               AND notification_id = :notification AND action_name = :action
               AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            [
                ':hash' => self::tokenHash($token, $expectedVersion),
                ':user' => $userId,
                ':notification' => $notificationId,
                ':action' => $action,
            ]
        );
        return (int) $updated === 1;
    }

    /**
     * Удаляет ограниченный пакет только истёкших токенов.
     * Лимит явно проверен перед включением в SQL; пользовательский ввод
     * не участвует в формировании выражения запроса.
     */
    public function purgeExpired(int $limit = 100): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('Размер очистки токенов должен быть от 1 до 1000');
        }

        return (int) $this->db->execute(
            'DELETE FROM notification_action_tokens
             WHERE expires_at <= UTC_TIMESTAMP()
             LIMIT ' . $limit
        );
    }

    /** Версия входит в хеш; старый токен без версии не подходит внешнему маршруту. */
    private static function tokenHash(string $token, ?int $expectedVersion): string
    {
        if ($expectedVersion === null) {
            return hash('sha256', $token);
        }
        if ($expectedVersion < 1) {
            throw new InvalidArgumentException('Недопустимая версия задачи');
        }
        return hash('sha256', 'task-version:' . $expectedVersion . ':' . $token);
    }

    private static function validateIdentity(int $userId, int $notificationId, string $action): void
    {
        if ($userId < 1 || $notificationId < 1 || !in_array($action, ['complete_task', self::TASK_ACTIONS, self::BOARD_ACCEPT], true)) {
            throw new InvalidArgumentException('Недопустимое действие уведомления');
        }
    }

    private static function validateToken(int $userId, string $token, string $action): void
    {
        if ($userId < 1 || !in_array($action, ['complete_task', self::TASK_ACTIONS, self::BOARD_ACCEPT], true)
            || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            throw new InvalidArgumentException('Недействительный формат подтверждения');
        }
    }
}
