<?php

declare(strict_types=1);

namespace Modules\Tasks;

use Core\DatabaseManager;
use App\Services\RolePolicyService;
use App\Services\PermissionService;
use Core\MutationCommandStore;
use Core\WorkspaceSearchDraftStorage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Создание личной задачи — одна транзакция с платформенным журналом команд.
 */
final class TaskApiCreateService
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly MutationCommandStore $commands = new MutationCommandStore()
    ) {
    }

    /** @return array<string,mixed> */
    public function create(int $owner, string $commandId, array $input): array
    {
        return $this->createAttempt($owner, $commandId, $input, true);
    }

    /** Проверка без записи пригодна и для прогнозирования в READ ONLY. */
    public function canCreateForAutomation(int $owner): bool
    {
        if (!$this->db->inTransaction()) {
            throw new RuntimeException('Создание задачи автоматизацией требует общую транзакцию');
        }
        (new PermissionService($this->db))->requirePermission($owner, 'tasks.use');
        return $this->hasCapacity($owner);
    }

    public function createForAutomation(int $owner, string $commandId, array $input): ?string
    {
        // Отказываем по квоте до получения квитанции, не оставляя частичных записей.
        if (!$this->canCreateForAutomation($owner)) return 'target_quota_exceeded';
        $this->createAttempt($owner, $commandId, $input, false);
        return null;
    }

    private function hasCapacity(int $owner): bool
    {
        $limit = (int) (new RolePolicyService($this->db))->effectiveValue($owner, 'tasks', 'max_personal_tasks');
        if ($limit <= 0) return true;
        $count = (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM tasks WHERE user_id=:owner AND is_deleted=0',
            [':owner' => $owner]
        );
        return $count < $limit;
    }

    private function createAttempt(int $owner, string $commandId, array $input, bool $ownsTransaction): array
    {
        if ($owner <= 0) {
            throw new InvalidArgumentException('Некорректный пользователь');
        }
        $allowed = ['title', 'description', 'priority', 'due_date'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw new InvalidArgumentException('Запрос содержит недопустимые поля');
        }
        $title = $input['title'] ?? null;
        if (!is_string($title) || ($title = trim($title)) === '' || mb_strlen($title) > 255) {
            throw new InvalidArgumentException('Название задачи должно содержать от 1 до 255 символов');
        }
        $description = $input['description'] ?? '';
        if (!is_string($description) || mb_strlen($description) > 10000) {
            throw new InvalidArgumentException('Некорректное описание');
        }
        $priority = $input['priority'] ?? 'medium';
        if (!is_string($priority) || !in_array($priority, ['low','medium','high','urgent'], true)) {
            throw new InvalidArgumentException('Некорректный приоритет');
        }
        $due = $input['due_date'] ?? null;
        if ($due !== null && (!is_string($due) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $due) !== 1)) {
            throw new InvalidArgumentException('Некорректный срок');
        }

        $payload = compact('title', 'description', 'priority', 'due');
        $fingerprint = $this->commands->requestHash($payload);
        if ($ownsTransaction === $this->db->inTransaction()) {
            throw new RuntimeException('Некорректная транзакционная граница создания задачи');
        }
        if ($ownsTransaction) $this->db->beginTransaction();
        try {
            // Барьер владельца берётся до квитанции и блокировки исходной задачи.
            WorkspaceSearchDraftStorage::lockState($this->db, $owner, 'tasks');
            $receipt = $this->commands->acquire(
                $this->db, ($ownsTransaction ? 'user:' : 'automation:user:') . $owner, $commandId, 'tasks',
                $ownsTransaction ? 'task.api.create' : 'task.automation.create', 'task', 'new', $fingerprint
            );
            if (!$receipt['owner']) {
                $answer = $this->commands->storedResponse($receipt['record']);
                $task = $this->db->fetchOne(
                    'SELECT id FROM tasks WHERE uid=:uid AND user_id=:owner
                     AND is_deleted=0 AND archived_at IS NULL LIMIT 1 FOR UPDATE',
                    [':uid' => (string) ($answer['task_uid'] ?? ''), ':owner' => $owner]
                );
                if (!$task) {
                    throw new \DomainException('Задача не найдена или недоступна', 404);
                }
                if ($ownsTransaction) $this->db->endTransaction();
                return $answer;
            }
            if ($ownsTransaction && !$this->hasCapacity($owner)) {
                throw new \DomainException('Достигнут лимит личных задач', 403);
            }
            $uid = bin2hex(random_bytes(16));
            $now = gmdate('Y-m-d H:i:s');
            $this->db->execute(
                'INSERT INTO tasks (uid,user_id,title,description,status,priority,due_date,
                    is_deleted,created_at,updated_at)
                 VALUES (:uid,:owner,:title,:description,:status,:priority,:due,
                    0,:created,:updated)',
                [
                    ':uid' => $uid, ':owner' => $owner, ':title' => $title,
                    ':description' => trim($description), ':status' => 'pending',
                    ':priority' => $priority, ':due' => $due,
                    ':created' => $now, ':updated' => $now,
                ]
            );
            WorkspaceSearchDraftStorage::advanceRevision($this->db, $owner, 'tasks');
            $answer = ['success' => true, 'task_uid' => $uid, 'version' => 1, 'replayed' => false];
            $this->commands->complete(
                $this->db, (int) $receipt['record']['id'], $receipt['token'],
                MutationCommandStore::STATUS_APPLIED, $answer, 1
            );
            if ($ownsTransaction) $this->db->endTransaction();
            return $answer;
        } catch (Throwable $error) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->endTransaction(false);
            }
            throw $error;
        }
    }
}
