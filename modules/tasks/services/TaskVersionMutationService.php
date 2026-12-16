<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use Core\MutationCommandStore;
use Core\ModuleRuntimeLoader;
use App\Services\AutomationRuleService;
use App\Services\Notifications\DatabaseNotificationStore;
use App\Services\Notifications\NotificationEvent;
use App\Services\Notifications\NotificationService;
use App\Services\PermissionService;
use DomainException;
use InvalidArgumentException;
use PDO;
use Core\DatabaseManager;
use Core\WorkspaceSearchDraftStorage;
use RuntimeException;
use Throwable;

/**
 * Атомарно изменяет личную задачу по ожидаемой версии.
 *
 * Один command_id можно безопасно повторять после потерянного ответа. Повтор с
 * другим payload отклоняется. Устаревшая expected_version возвращает явный
 * конфликт и никогда не перезаписывает более новую задачу.
 */
final class TaskVersionMutationService
{
    /** @var list<string> */
    private const array MUTABLE_COLUMNS = [
        'title',
        'description',
        'status',
        'priority',
        'due_date',
        'completed_at',
        'archived_at',
        'is_deleted',
        'deleted_at',
    ];

    private readonly DatabaseManager $db;

    public function __construct(
        PDO|DatabaseManager $connection,
        private readonly MutationCommandStore $commands = new MutationCommandStore()
    ) {
        $this->db = $connection instanceof DatabaseManager
            ? $connection : DatabaseManager::forConnection($connection);
    }

    /**
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    public function mutateOwned(
        int $userId,
        string $taskUid,
        int $expectedVersion,
        string $commandId,
        string $action,
        array $changes
    ): array {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Некорректный пользователь изменяющей команды');
        }
        if (preg_match('/^[a-f0-9]{32}$/D', $taskUid) !== 1) {
            throw new InvalidArgumentException('Некорректный UID задачи');
        }
        if ($expectedVersion < 1) {
            throw new InvalidArgumentException('expected_version должен быть положительным числом');
        }
        if ($changes === []) {
            throw new InvalidArgumentException('Изменяющая команда не содержит изменений');
        }

        $normalized = $this->normalizeChanges($changes);
        $requestHash = $this->commands->requestHash([
            'expected_version' => $expectedVersion,
            'changes' => $normalized,
        ]);

        if ($this->db->inTransaction()) {
            throw new RuntimeException('TaskVersionMutationService требует самостоятельную транзакцию');
        }

        return $this->db->retryRolledBackWrite(fn (): array => $this->mutateOwnedAttempt(
            $userId, $taskUid, $expectedVersion, $commandId, $action, $normalized, $requestHash
        ));
    }

    /** Минимальный допущенный снимок; вызывается только внутри OfflineAccess. */
    public function offlineSnapshot(int $actor, string $uid): array
    {
        if (!$this->db->inTransaction()) throw new RuntimeException('Автономная запись требует транзакцию');
        $task = $this->lockTask($actor, $uid, true, true);
        if ($task === null || $task['uid'] !== $uid || (int) $task['is_deleted'] !== 0
            || $task['archived_at'] !== null || (int) $task['is_profile_public'] !== 0
            || !in_array($task['status'], ['pending', 'studying', 'in_progress', 'review', 'completed'], true)) {
            throw new DomainException('Запись недоступна для автономного редактирования', 404);
        }
        return ['version' => (int) $task['version'], 'title' => (string) $task['title'],
            'description' => $task['description'], 'priority' => (string) $task['priority'],
            'due_date' => $task['due_date'], 'status' => (string) $task['status']];
    }

    public function mutateOffline(int $actor, string $uid, int $version, string $commandId, array $changes): array
    {
        // Барьер должен предшествовать первому блокирующему чтению задачи.
        if (self::touchesSearchSource($changes)) {
            WorkspaceSearchDraftStorage::lockState($this->db, $actor, 'tasks');
        }
        $this->offlineSnapshot($actor, $uid);
        $normalized = $this->normalizeChanges(self::normalizeApiChanges($changes));
        $hash = $this->commands->requestHash(['expected_version' => $version, 'changes' => $normalized]);
        $result = $this->mutateOwnedAttempt($actor, $uid, $version, $commandId,
            'task.offline.update', $normalized, $hash, false);
        return ['success' => $result['success'] === true,
            'code' => $result['success'] === true ? 'applied' : 'version_conflict',
            'applied_version' => $result['success'] === true ? $result['version'] : null,
            'current' => $this->offlineSnapshot($actor, $uid)];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public static function normalizeApiChanges(array $input): array
    {
        $allowed = ['title', 'description', 'priority', 'due_date', 'status'];
        if ($input === [] || array_diff(array_keys($input), $allowed) !== []) {
            throw new InvalidArgumentException('Недопустимые изменяемые поля');
        }
        $changes = [];
        foreach ($input as $key => $value) {
            if ($key === 'title' && (!is_string($value) || trim($value) === '' || mb_strlen($value) > 255)) {
                throw new InvalidArgumentException('Некорректное название');
            }
            if ($key === 'description' && ($value !== null && (!is_string($value) || mb_strlen($value) > 10000))) {
                throw new InvalidArgumentException('Некорректное описание');
            }
            if ($key === 'status' && !in_array($value, ['pending', 'studying', 'in_progress', 'review', 'completed'], true)) {
                throw new InvalidArgumentException('Некорректное состояние задачи');
            }
            if ($key === 'priority' && !in_array($value, ['low', 'medium', 'high', 'urgent'], true)) {
                throw new InvalidArgumentException('Некорректный приоритет');
            }
            if ($key === 'due_date' && $value !== null
                && (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) !== 1)) {
                throw new InvalidArgumentException('Некорректный срок');
            }
            $changes[$key] = $key === 'title' ? trim($value) : $value;
        }
        return $changes;
    }

    /** Источник будущего завершения должен быть личным и доступным. */
    public function assertCompletionSource(int $actor, string $uid): void
    {
        if (!$this->db->inTransaction()) {
            throw new RuntimeException('Источник автоматизации требует общую транзакцию');
        }
        (new PermissionService($this->db))->requirePermission($actor, 'tasks.use');
        $task = $this->lockTask($actor, $uid);
        if ($task === null || (int) $task['is_deleted'] !== 0 || $task['archived_at'] !== null) {
            throw new DomainException('Личный источник не найден или недоступен', 404);
        }
    }

    /** Проверка явной цели при сохранении; та же блокировка используется при выполнении. */
    public function assertAutomationTarget(int $actor, string $uid, int $version, bool $lock = true): void
    {
        $target = $this->automationTarget($actor, $uid, $version, $lock);
        if ($target === null) {
            throw new DomainException('Личная активная задача не найдена или недоступна', 404);
        }
        if ((int) $target['version'] !== $version) {
            throw new DomainException('Версия задачи изменилась', 409);
        }
    }

    /** Только предметное изменение в уже открытой защищённой транзакции. */
    public function completeAutomation(int $actor, string $uid, int $version, string $commandId): ?string
    {
        $target = $this->automationTarget($actor, $uid, $version);
        if ($target === null) return 'target_unavailable';
        if ((int) $target['version'] !== $version) return 'version_conflict';
        $changes = ['status' => 'completed'];
        $hash = $this->commands->requestHash(['expected_version' => $version, 'changes' => $changes]);
        $result = $this->mutateOwnedAttempt($actor, $uid, $version, $commandId,
            'task.automation.complete', $changes, $hash, false);
        return $result['success'] === true ? null : 'version_conflict';
    }

    private function automationTarget(int $actor, string $uid, int $version, bool $lock = true): ?array
    {
        if (!$this->db->inTransaction()) {
            throw new RuntimeException('Цель автоматизации требует общую транзакцию');
        }
        if ($actor < 1 || $version < 1 || preg_match('/^[a-f0-9]{32}$/D', $uid) !== 1) {
            throw new InvalidArgumentException('Некорректная цель автоматизации');
        }
        (new PermissionService($this->db))->requirePermission($actor, 'tasks.use');
        $task = $this->lockTask($actor, $uid, $lock);
        if ($task === null || (int) $task['is_deleted'] !== 0 || $task['archived_at'] !== null
            || !in_array($task['status'], ['pending', 'studying', 'in_progress', 'review'], true)) {
            return null;
        }
        return $task;
    }

    private function mutateOwnedAttempt(
        int $userId,
        string $taskUid,
        int $expectedVersion,
        string $commandId,
        string $action,
        array $normalized,
        string $requestHash,
        bool $ownsTransaction = true
    ): array {
        if ($ownsTransaction) $this->db->beginTransaction();
        try {
            $touchesSearch = self::touchesSearchSource($normalized);
            if ($touchesSearch) {
                // Не создаём ревизию для повтора, конфликта или неизменной задачи.
                WorkspaceSearchDraftStorage::lockState($this->db, $userId, 'tasks');
            }
            $receipt = $this->commands->acquire(
                $this->db,
                ($ownsTransaction || $action === 'task.offline.update' ? 'user:' : 'automation:user:') . $userId,
                $commandId,
                'tasks',
                $action,
                'task',
                $taskUid,
                $requestHash
            );

            // Квитанция повтора не является разрешением на чтение чужой задачи.
            $task = $this->lockTask($userId, $taskUid);
            if ($task === null) {
                throw new RuntimeException('Задача не найдена или недоступна');
            }
            if ($action === 'task.api.update'
                && ((int) ($task['is_deleted'] ?? 0) !== 0 || $task['archived_at'] !== null)) {
                throw new RuntimeException('Задача не найдена или недоступна');
            }
            if (!$receipt['owner']) {
                $response = $this->commands->storedResponse($receipt['record']);
                if ($ownsTransaction) $this->db->endTransaction();
                return $response;
            }

            $currentVersion = (int) ($task['version'] ?? 1);
            if ($currentVersion !== $expectedVersion) {
                $response = [
                    'success' => false,
                    'error' => 'version_conflict',
                    'message' => 'Задача уже была изменена в другой вкладке или другим запросом',
                    'task_uid' => $taskUid,
                    'expected_version' => $expectedVersion,
                    'current_version' => $currentVersion,
                    'current' => $this->publicTask($task),
                ];
                $this->commands->complete(
                    $this->db,
                    (int) $receipt['record']['id'],
                    $receipt['token'],
                    MutationCommandStore::STATUS_CONFLICT,
                    $response,
                    $currentVersion
                );
                if ($ownsTransaction) $this->db->endTransaction();
                return $response;
            }

            $now = date('Y-m-d H:i:s');
            // Внешний API не принимает completed_at от клиента. Время завершения
            // вычисляется внутри той же блокировки строки, что и смена статуса.
            if (in_array($action, ['task.api.update', 'task.offline.update', 'task.automation.complete'], true) && array_key_exists('status', $normalized)) {
                $newStatus = (string) $normalized['status'];
                $normalized['completed_at'] = $newStatus === 'completed'
                    ? (($task['status'] ?? '') === 'completed' ? $task['completed_at'] : $now)
                    : null;
            }
            $set = [];
            $params = [
                ':id' => (int) $task['id'],
                ':user_id' => $userId,
                ':expected_version' => $expectedVersion,
                ':updated_at' => $now,
            ];
            foreach ($normalized as $column => $value) {
                $placeholder = ':change_' . $column;
                $set[] = '`' . $column . '` = ' . $placeholder;
                $params[$placeholder] = $value;
            }
            $set[] = '`version` = `version` + 1';
            $set[] = '`updated_at` = :updated_at';

            $statement = $this->db->prepare(
                'UPDATE tasks SET ' . implode(', ', $set)
                . ' WHERE id=:id AND user_id=:user_id AND version=:expected_version'
            );
            $statement->execute($params);
            if ($statement->rowCount() !== 1) {
                throw new RuntimeException('Версионное изменение задачи не было применено атомарно');
            }

            $current = $this->lockTask($userId, $taskUid);
            if ($current === null) {
                throw new RuntimeException('Задача исчезла после изменяющей команды');
            }
            $resultVersion = (int) $current['version'];
            if ($touchesSearch && self::searchSourceTitle($task) !== self::searchSourceTitle($current)) {
                WorkspaceSearchDraftStorage::advanceRevision($this->db, $userId, 'tasks');
            }
            $this->publishCompletion($userId, $task, $current);
            $response = [
                'success' => true,
                'task_uid' => $taskUid,
                'version' => $resultVersion,
                'current' => $this->publicTask($current),
                'replayed' => false,
            ];

            $this->commands->complete(
                $this->db,
                (int) $receipt['record']['id'],
                $receipt['token'],
                MutationCommandStore::STATUS_APPLIED,
                $response,
                $resultVersion
            );
            if ($ownsTransaction) $this->db->endTransaction();
            return $response;
        } catch (Throwable $exception) {
            // После дедлока MySQL мог уже откатить транзакцию. Сбрасываем
            // также локальное состояние менеджера перед безопасным повтором.
            if ($ownsTransaction) $this->db->endTransaction(false);
            throw $exception;
        }
    }

    /** Событие и изменяющая команда фиксируются одной транзакцией. */
    private function publishCompletion(int $actor, array $before, array $after): void
    {
        if ($before['status'] === 'completed' || $after['status'] !== 'completed'
            || (int) $after['is_deleted'] !== 0 || $after['archived_at'] !== null
            || $after['completed_at'] === null) return;

        // Изолированный сервис без загруженной платформы не публикует события.
        if (!class_exists(ModuleRuntimeLoader::class) || !ModuleRuntimeLoader::isBooted()) return;
        $rules = new AutomationRuleService($this->db, ModuleRuntimeLoader::getInstance());
        $uid = (string) $after['uid'];
        if (!$rules->hasTaskCompletionRule($actor, $uid)) return;

        $version = (int) $after['version'];
        $event = new NotificationEvent(
            'tasks.personal_completed', 1, 'tasks.personal_completed:' . $uid . ':v' . $version,
            'tasks', 'tasks.automation', NotificationEvent::IMPORTANCE_LOW,
            'Личная задача завершена', 'Зарегистрировано завершение для правила автоматизации.', [$actor],
            ['task_uid' => $uid, 'task_version' => $version, 'completed_at' => (string) $after['completed_at']]
        );
        (new NotificationService(new DatabaseNotificationStore($this->db)))->publish($event);
    }

    private static function touchesSearchSource(array $changes): bool
    {
        return array_key_exists('title', $changes) || array_key_exists('archived_at', $changes)
            || array_key_exists('is_deleted', $changes);
    }

    private static function searchSourceTitle(array $task): ?string
    {
        return (int) $task['is_deleted'] === 0 && $task['archived_at'] === null
            && preg_match('/^[a-f0-9]{32}$/D', $task['uid']) === 1 ? (string) $task['title'] : null;
    }

    /** @param array<string,mixed> $changes @return array<string,mixed> */
    private function normalizeChanges(array $changes): array
    {
        $normalized = [];
        foreach ($changes as $column => $value) {
            if (!is_string($column) || !in_array($column, self::MUTABLE_COLUMNS, true)) {
                throw new InvalidArgumentException('Недопустимое поле изменяющей команды Tasks');
            }
            $normalized[$column] = $value;
        }
        ksort($normalized, SORT_STRING);
        return $normalized;
    }

    /** @return array<string,mixed>|null */
    private function lockTask(int $userId, string $taskUid, bool $lock = true, bool $offline = false): ?array
    {
        $statement = $this->db->prepare(
            'SELECT id,uid,user_id,title,description,status,priority,due_date,completed_at,
                    archived_at,is_deleted,deleted_at,version,created_at,updated_at'
             . ($offline ? ',is_profile_public' : '') . '
             FROM tasks
             WHERE uid=:uid AND user_id=:user_id
             LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $statement->execute([':uid' => $taskUid, ':user_id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $task @return array<string,mixed> */
    private function publicTask(array $task): array
    {
        return [
            'uid' => (string) $task['uid'],
            'title' => (string) $task['title'],
            'description' => $task['description'],
            'status' => (string) $task['status'],
            'priority' => (string) $task['priority'],
            'due_date' => $task['due_date'],
            'completed_at' => $task['completed_at'],
            'archived_at' => $task['archived_at'],
            'is_deleted' => (int) $task['is_deleted'],
            'deleted_at' => $task['deleted_at'],
            'version' => (int) $task['version'],
            'updated_at' => (string) $task['updated_at'],
        ];
    }
}
