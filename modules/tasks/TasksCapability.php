<?php

declare(strict_types=1);

namespace Modules\Tasks;

require_once dirname(__DIR__, 2) . '/core/PersonalTaskAutomationProvider.php';
require_once dirname(__DIR__, 2) . '/core/SharedTaskAutomationProvider.php';

use App\Services\PermissionService;
use App\Services\RolePolicyService;
use Core\DatabaseManager;
use Core\ORM;
use Core\WorkspaceSearchDraftStorage;
use Core\AccountDeactivationGuard;
use Core\ProfileContentProvider;
use Core\WorkspaceTaskCreator;
use Core\PersonalTaskAutomationProvider;
use Core\SharedTaskAutomationProvider;
use App\Services\TaskBoardService;
use App\Services\Tasks\TaskVersionMutationService;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

final class TasksCapability implements ProfileContentProvider, WorkspaceTaskCreator, AccountDeactivationGuard, PersonalTaskAutomationProvider, SharedTaskAutomationProvider
{
    public function __construct(private ?DatabaseManager $database = null)
    {
    }

    /**
     * Проверка принадлежности общих досок остаётся внутри Tasks.
     * Core и Admin не должны обращаться к таблицам модуля напрямую.
     *
     * @return array{code:string,message:string}|null
     */
    public function accountDeactivationBlocker(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $ownedBoardName = (new TasksAccountOwnership($this->db()))
            ->ownedSharedBoardName($userId);
        if ($ownedBoardName === null) {
            return null;
        }

        return [
            'code' => 'task_board_owner_transfer_required',
            'message' => 'Перед деактивацией или удалением аккаунта передайте владение доской задач «'
                . $ownedBoardName . '» или удалите её.',
        ];
    }

    public function moduleId(): string
    {
        return 'tasks';
    }

    /** @return list<array<string,mixed>> */
    public function ownerProfileItems(int $userId, int $limit): array
    {
        $limit = max(1, min(50, $limit));
        return $this->db()->fetchAll(
            'SELECT uid, title, status, priority, due_date, is_profile_public, updated_at
             FROM tasks
             WHERE user_id = :user_id AND is_deleted = 0
             ORDER BY updated_at DESC
             LIMIT ' . $limit,
            [':user_id' => $userId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function publicProfileItems(int $userId, int $limit): array
    {
        if (!(new PermissionService($this->db()))->hasPermission($userId, 'tasks.use')) {
            return [];
        }
        $limit = max(1, min(50, $limit));
        return $this->db()->fetchAll(
            'SELECT uid, title, status, priority, due_date, updated_at
             FROM tasks
             WHERE user_id = :user_id AND is_deleted = 0 AND is_profile_public = 1
             ORDER BY updated_at DESC
             LIMIT ' . $limit,
            [':user_id' => $userId]
        );
    }

    public function setProfileVisibility(int $userId, string $uid, bool $isPublic): void
    {
        $uid = trim($uid);
        if ($userId <= 0 || $uid === '' || strlen($uid) > 64) {
            throw new InvalidArgumentException('Некорректный объект публикации');
        }

        // Отзыв публикации допустим даже после отзыва права tasks.use.
        if ($isPublic && !(new PermissionService($this->db()))->hasPermission($userId, 'tasks.use')) {
            throw new InvalidArgumentException('Публикация задач недоступна');
        }

        $id = $this->db()->fetchValue(
            'SELECT id FROM tasks WHERE uid = :uid AND user_id = :user_id AND is_deleted = 0 LIMIT 1',
            [':uid' => $uid, ':user_id' => $userId]
        );
        if ($id === null) {
            throw new InvalidArgumentException('Объект не найден или недоступен');
        }

        $this->db()->execute(
            'UPDATE tasks SET is_profile_public = :is_public WHERE id = :id AND user_id = :user_id AND is_deleted = 0',
            [':is_public' => $isPublic ? 1 : 0, ':id' => (int) $id, ':user_id' => $userId]
        );
    }

    /** @return array<string,mixed>|null */
    public function resolvePublishedTask(int $viewerId, string $uid): ?array
    {
        $db = $this->db();
        $permissions = new PermissionService($db);
        if (!$permissions->hasPermission($viewerId, 'tasks.use')) {
            return null;
        }
        $task = $db->fetchOne(
            'SELECT t.id,t.user_id,t.title,t.description,t.status,t.priority,t.due_date,u.username AS owner
             FROM tasks t INNER JOIN users u ON u.id=t.user_id
             WHERE t.uid=:uid AND t.is_deleted=0 AND t.is_profile_public=1 LIMIT 1',
            [':uid' => $uid]
        );
        if (!$task || !$permissions->hasPermission((int) $task['user_id'], 'tasks.use')) {
            return null;
        }
        $task['subtasks'] = $db->fetchAll(
            'SELECT title,is_completed FROM subtasks WHERE task_id=:id ORDER BY sort_order,id',
            [':id' => (int) $task['id']]
        );
        return $task;
    }

    /** @return array<string,mixed> */
    public function profileMetrics(int $userId): array
    {
        $row = $this->db()->fetchOne(
            "SELECT
                COUNT(*) AS tasks_count,
                SUM(CASE WHEN archived_at IS NULL AND status IN ('pending','studying','in_progress','review') THEN 1 ELSE 0 END) AS open_tasks_count
             FROM tasks
             WHERE user_id = :user_id AND is_deleted = 0",
            [':user_id' => $userId]
        ) ?: [];

        return [
            'tasks_count' => max(0, (int) ($row['tasks_count'] ?? 0)),
            'open_tasks_count' => max(0, (int) ($row['open_tasks_count'] ?? 0)),
        ];
    }

    /** @return array{uid:string,title:string,priority:string,due_date:?string} */
    public function createWorkspaceTask(
        int $userId,
        string $title,
        string $description,
        string $priority = 'medium',
        ?string $dueDate = null
    ): array {
        if ($userId <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }

        $db = $this->db();
        (new PermissionService($db))->requirePermission($userId, 'tasks.use');

        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        if ($title === '' || mb_strlen($title) > 255) {
            throw new InvalidArgumentException('Название задачи должно содержать от 1 до 255 символов');
        }

        $description = trim($description);
        if (mb_strlen($description) > 10000) {
            throw new InvalidArgumentException('Описание задачи слишком длинное');
        }

        $priority = strtolower(trim($priority));
        if (!in_array($priority, ['low', 'medium', 'high', 'urgent'], true)) {
            throw new InvalidArgumentException('Некорректный приоритет задачи');
        }

        $normalizedDueDate = null;
        $dueDate = trim((string) $dueDate);
        if ($dueDate !== '') {
            foreach (['Y-m-d\\TH:i', 'Y-m-d\\TH:i:s', 'Y-m-d H:i:s'] as $format) {
                $date = DateTimeImmutable::createFromFormat($format, $dueDate);
                if ($date instanceof DateTimeImmutable && $date->format($format) === $dueDate) {
                    $normalizedDueDate = $date->format('Y-m-d H:i:s');
                    break;
                }
            }
            if ($normalizedDueDate === null) {
                throw new InvalidArgumentException('Некорректная дата выполнения');
            }
        }

        $ownsTransaction = !$db->inTransaction();
        if ($ownsTransaction && !$db->beginTransaction()) {
            throw new RuntimeException('Не удалось начать создание задачи');
        }
        try {
            // Внешний владелец транзакции отвечает за её фиксацию или откат.
            WorkspaceSearchDraftStorage::lockState($db, $userId, 'tasks', requireIndexAccess: true);
            $limit = (int) (new RolePolicyService($db))->effectiveValue($userId, 'tasks', 'max_personal_tasks');
            if ($limit > 0) {
                $count = (int) $db->fetchValue(
                    'SELECT COUNT(*) FROM tasks WHERE user_id = :user_id AND is_deleted = 0',
                    [':user_id' => $userId]
                );
                if ($count >= $limit) {
                    throw new DomainException('Достигнут лимит личных задач для вашей роли', 403);
                }
            }

            $uid = bin2hex(random_bytes(16));
            $now = date('Y-m-d H:i:s');
            if (ORM::insertRow($db, 'tasks', [
                'uid' => $uid,
                'user_id' => $userId,
                'title' => $title,
                'description' => $description === '' ? null : $description,
                'status' => 'pending',
                'priority' => $priority,
                'due_date' => $normalizedDueDate,
                'completed_at' => null,
                'is_deleted' => 0,
                'deleted_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]) !== 1) {
                throw new RuntimeException('Не удалось создать задачу');
            }
            WorkspaceSearchDraftStorage::advanceRevision($db, $userId, 'tasks');
            if ($ownsTransaction) {
                $db->endTransaction();
            }

            return [
                'uid' => $uid,
                'title' => $title,
                'priority' => $priority,
                'due_date' => $normalizedDueDate,
            ];
        } finally {
            if ($ownsTransaction) {
                $db->endTransaction(false);
            }
        }
    }

    public function assertAutomationTarget(DatabaseManager $db, int $actor, string $uid, int $version, bool $lock = true): void
    {
        (new TaskVersionMutationService($db))->assertAutomationTarget($actor, $uid, $version, $lock);
    }

    public function completeAutomationTarget(DatabaseManager $db, int $actor, string $uid, int $version, string $commandId): ?string
    {
        return (new TaskVersionMutationService($db))->completeAutomation($actor, $uid, $version, $commandId);
    }

    public function assertCompletionSource(DatabaseManager $db, int $actor, string $uid): void
    {
        (new TaskVersionMutationService($db))->assertCompletionSource($actor, $uid);
    }

    public function canCreateAutomationTask(DatabaseManager $db, int $actor): bool
    {
        return (new TaskApiCreateService($db))->canCreateForAutomation($actor);
    }

    public function createAutomationTask(DatabaseManager $db, int $actor, array $template, string $commandId): ?string
    {
        return (new TaskApiCreateService($db))->createForAutomation($actor, $commandId, $template);
    }

    public function assertBoardNotificationTarget(DatabaseManager $db, int $actor, string $uid, int $recipient, bool $lock = true): void
    {
        (new TaskBoardService($db))->automationNotificationTarget($actor, $uid, $recipient, $lock);
    }

    public function notifyBoardMember(DatabaseManager $db, int $actor, string $uid, int $recipient, string $commandId): ?string
    {
        return (new TaskBoardService($db))->notifyAutomationMember($actor, $uid, $recipient, $commandId);
    }

    public function automationTasks(DatabaseManager $db, int $actor, string $query, int $offset, ?string $uid = null): array
    {
        (new PermissionService($db))->requirePermission($actor,'tasks.use');
        $rows = \Core\ORM::fromTable($db,'tasks','t','t.uid','t.title','t.version','t.status')
            ->where('t.user_id','=',$actor)->where('t.is_deleted','=',0)->where('t.archived_at','IS',null);
        if ($uid !== null) $rows->where('t.uid','=',$uid);
        if ($query !== '') $rows->whereContainsLiteral('t.title',$query);
        return $rows->orderBy('t.id','DESC')->offset($offset)->limit(51)->rows();
    }

    public function automationSharedTasks(DatabaseManager $db, int $actor, string $query, int $offset): array
    {
        return (new TaskBoardService($db))->automationSharedTasks($actor,$query,$offset);
    }

    public function automationRecipients(DatabaseManager $db, int $actor, string $task, string $query, int $offset): array
    {
        return (new TaskBoardService($db))->automationRecipients($actor,$task,$query,$offset);
    }

    private function db(): DatabaseManager
    {
        return $this->database ??= DatabaseManager::getInstance();
    }
}
