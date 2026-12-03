<?php
declare(strict_types=1);
namespace Modules\Workspaces;

use App\Services\AccountStateTransaction;
use App\Services\PermissionService;
use App\Services\RolePolicyService;
use Core\DatabaseManager;
use Core\MutationCommandStore;
use Core\WorkspaceAccessProvider;
use DomainException;
use InvalidArgumentException;
use Throwable;

/** Все изменения состава сериализуются строкой пространства, квитанция — в той же транзакции. */
final class WorkspaceService implements WorkspaceAccessProvider
{
    public function __construct(private ?DatabaseManager $db = null, private ?\Core\ModuleCapabilityRegistry $capabilities = null) {}
    private function db(): DatabaseManager { return $this->db ??= DatabaseManager::getInstance(); }

    public function requireWorkspaceAccess(int $actorId, string $uid, bool $write = false): array
    {
        $access = $this->requireCurrentMembership($actorId, $uid);
        if ($write && $access['role'] === 'viewer') throw new DomainException('Изменение пространства недоступно', 403);
        if ($write && $access['state'] !== 'active') throw new DomainException('Пространство доступно только для чтения', 409);
        return $access;
    }

    /** Для владельца корзина возвращает только сведения, необходимые для восстановления. */
    public function showWorkspace(int $actorId, string $uid): array
    {
        $access = $this->requireCurrentMembership($actorId, $uid, true);
        if ($access['state'] === 'deleted') {
            unset($access['name']);
        }
        return $access;
    }

    private function requireCurrentMembership(int $actorId, string $uid, bool $allowDeletedOwner = false): array
    {
        $this->validateUid($uid);
        (new PermissionService($this->db()))->requirePermission($actorId, 'workspaces.use');
        $row = $this->db()->fetchOne('SELECT w.uid,w.name,w.version,w.owner_user_id,w.lifecycle_state,m.role
            FROM project_workspaces w LEFT JOIN project_workspace_members m
            ON m.workspace_uid=w.uid AND m.user_id=:actor WHERE w.uid=:uid',
            [':actor' => $actorId, ':uid' => $uid]);
        if (!$row || ((int) $row['owner_user_id'] !== $actorId && $row['role'] === null)) {
            throw new DomainException('Пространство не найдено или недоступно', 404);
        }
        $role = (int) $row['owner_user_id'] === $actorId ? 'owner' : (string) $row['role'];
        $state = (string) $row['lifecycle_state'];
        if ($state === 'deleted' && (!$allowDeletedOwner || $role !== 'owner')) {
            throw new DomainException('Пространство не найдено или недоступно', 404);
        }
        return ['uid' => $uid, 'name' => (string) $row['name'], 'version' => (int) $row['version'],
            'role' => $role, 'state' => $state];
    }

    /** Клиент задаёт UID, чтобы потерянный ответ создания можно было безопасно повторить. */
    public function create(int $actorId, string $uid, string $name, string $commandId): array
    {
        $this->validateUid($uid);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 160) throw new InvalidArgumentException('Название: от 1 до 160 символов');
        $db = $this->db();
        $commands = new MutationCommandStore();
        $hash = $commands->requestHash(['uid' => $uid, 'name' => $name]);
        $db->beginTransaction();
        try {
            (new AccountStateTransaction($db))->lockAccounts([$actorId], false);
            (new PermissionService($db))->requirePermission($actorId, 'workspaces.use');
            // Существующая строка сначала закрывает повтор для отозванного владельца.
            $existing = $db->fetchOne('SELECT owner_user_id,lifecycle_state FROM project_workspaces WHERE uid=:uid FOR UPDATE',
                [':uid' => $uid]);
            if ($existing && ((int) $existing['owner_user_id'] !== $actorId || $existing['lifecycle_state'] === 'deleted')) {
                throw new DomainException('Пространство недоступно', 404);
            }
            $receipt = $commands->acquire($db, 'user:' . $actorId, $commandId, 'workspaces', 'workspace.create', 'workspace', $uid, $hash);
            if (!$receipt['owner']) {
                $result = $commands->storedResponse($receipt['record']);
            } else {
                if ($existing) throw new DomainException('Идентификатор пространства занят', 409);
                $db->execute('INSERT INTO project_workspaces(uid,owner_user_id,name,version) VALUES(:uid,:owner,:name,1)',
                    [':uid' => $uid, ':owner' => $actorId, ':name' => $name]);
                $result = ['success' => true, 'uid' => $uid, 'version' => 1];
                $commands->complete($db, (int) $receipt['record']['id'], $receipt['token'], MutationCommandStore::STATUS_APPLIED, $result, 1);
            }
            $db->endTransaction();
            return $result;
        } catch (Throwable $e) { $db->endTransaction(false); throw $e; }
    }

    public function changeMember(int $actorId, string $uid, int $targetId, ?string $role, int $expectedVersion, string $commandId): array
    {
        $this->validateUid($uid);
        if ($targetId < 1 || $expectedVersion < 1 || !in_array($role, [null, 'manager', 'member', 'viewer'], true)) {
            throw new InvalidArgumentException('Некорректная команда членства');
        }
        $db = $this->db();
        $commands = new MutationCommandStore();
        $hash = $commands->requestHash(['target' => $targetId, 'role' => $role, 'expected_version' => $expectedVersion]);
        $db->beginTransaction();
        try {
            $workspace = $db->fetchOne('SELECT owner_user_id FROM project_workspaces WHERE uid=:uid FOR UPDATE', [':uid' => $uid]);
            $access = $this->requireCurrentMembership($actorId, $uid, true);
            if ($access['state'] === 'deleted' && $role !== null) {
                throw new DomainException('В удалённом пространстве можно только отозвать членство', 409);
            }
            $actual = $db->fetchValue('SELECT role FROM project_workspace_members WHERE workspace_uid=:uid AND user_id=:target',
                [':uid' => $uid, ':target' => $targetId]);
            if (!$workspace || $targetId === (int) $workspace['owner_user_id']) throw new DomainException('Нельзя изменить владельца командой членства', 403);
            $leaving = $targetId === $actorId && $role === null;
            if (!$leaving && ($access['role'] !== 'owner' && ($access['role'] !== 'manager' || $actual === 'manager' || $role === 'manager'))) {
                throw new DomainException('Управление этой ролью недоступно', 403);
            }
            $archivedRoleChange = $access['state'] !== 'active' && $role !== null;
            if ($archivedRoleChange) {
                $rank = ['viewer' => 1, 'member' => 2, 'manager' => 3];
                if ($actual === null || $rank[$role] > $rank[$actual]) {
                    throw new DomainException('В архиве можно только понизить роль или отозвать членство', 409);
                }
            }
            $receipt = $commands->acquire($db, 'user:' . $actorId, $commandId, 'workspaces', 'workspace.member', 'workspace', $uid, $hash);
            if (!$receipt['owner']) {
                $result = $commands->storedResponse($receipt['record']);
                if ($archivedRoleChange && ($result['state'] ?? null) !== 'archived') {
                    throw new DomainException('Квитанция не относится к понижению роли в архиве', 409);
                }
            } elseif ($archivedRoleChange && $actual === $role) {
                throw new DomainException('В архиве можно только понизить роль или отозвать членство', 409);
            } elseif ($expectedVersion !== $access['version']) {
                $result = ['success' => false, 'error' => 'version_conflict', 'current_version' => $access['version']];
                if ($archivedRoleChange) $result['state'] = 'archived';
                $commands->complete($db, (int) $receipt['record']['id'], $receipt['token'], MutationCommandStore::STATUS_CONFLICT, $result, $access['version']);
            } else {
                if ($role !== null) {
                    if ($access['state'] === 'active') {
                        (new PermissionService($db))->requirePermission($targetId, 'workspaces.use');
                    }
                    if ($actual === null) {
                        $this->assertMemberCapacity($actorId, $uid);
                    }
                    $db->execute('INSERT INTO project_workspace_members(workspace_uid,user_id,role) VALUES(:uid,:target,:role)
                        ON DUPLICATE KEY UPDATE role=VALUES(role)', [':uid' => $uid, ':target' => $targetId, ':role' => $role]);
                } else {
                    $db->execute('DELETE FROM project_workspace_members WHERE workspace_uid=:uid AND user_id=:target', [':uid' => $uid, ':target' => $targetId]);
                    $db->execute("UPDATE project_workspace_invitations SET state='revoked'
                        WHERE workspace_uid=:uid AND recipient_id=:target AND state='pending' AND expires_at>UTC_TIMESTAMP()",
                        [':uid' => $uid, ':target' => $targetId]);
                }
                if ($actual === 'manager' && $role !== 'manager') {
                    $db->execute("UPDATE project_workspace_invitations SET state='revoked'
                        WHERE workspace_uid=:uid AND inviter_id=:target AND state='pending' AND expires_at>UTC_TIMESTAMP()",
                        [':uid' => $uid, ':target' => $targetId]);
                }
                $db->execute('UPDATE project_workspaces SET version=version+1 WHERE uid=:uid', [':uid' => $uid]);
                $version = $access['version'] + 1;
                $result = ['success' => true, 'uid' => $uid, 'version' => $version];
                if ($archivedRoleChange) $result['state'] = 'archived';
                $commands->complete($db, (int) $receipt['record']['id'], $receipt['token'], MutationCommandStore::STATUS_APPLIED, $result, $version);
            }
            $db->endTransaction();
            return $result;
        } catch (Throwable $e) { $db->endTransaction(false); throw $e; }
    }

    public function transferOwnership(int $actorId, string $uid, int $targetId, int $expectedVersion, string $commandId): array
    {
        $this->validateUid($uid);
        if ($targetId < 1 || $targetId === $actorId || $expectedVersion < 1) {
            throw new InvalidArgumentException('Некорректная команда передачи владения');
        }

        $db = $this->db();
        $commands = new MutationCommandStore();
        $hash = $commands->requestHash(['target' => $targetId, 'expected_version' => $expectedVersion]);
        $db->beginTransaction();
        try {
            (new AccountStateTransaction($db))->lockAccounts([$actorId, $targetId], false);
            $workspace = $db->fetchOne('SELECT owner_user_id,version FROM project_workspaces WHERE uid=:uid FOR UPDATE',
                [':uid' => $uid]);
            $access = $this->requireWorkspaceAccess($actorId, $uid);
            // Проверяем текущее владение до квитанции: прежний владелец не получает повтор.
            if (!$workspace || $access['role'] !== 'owner' || (int) $workspace['owner_user_id'] !== $actorId) {
                throw new DomainException('Передать пространство может только его владелец', 403);
            }
            $receipt = $commands->acquire($db, 'user:' . $actorId, $commandId, 'workspaces',
                'workspace.transfer_ownership', 'workspace', $uid, $hash);
            $version = (int) $workspace['version'];
            if (!$receipt['owner']) {
                $result = $commands->storedResponse($receipt['record']);
            } elseif ($expectedVersion !== $version) {
                $result = ['success' => false, 'error' => 'version_conflict', 'current_version' => $version];
                $commands->complete($db, (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_CONFLICT, $result, $version);
            } else {
                $membership = $db->fetchOne('SELECT role FROM project_workspace_members
                    WHERE workspace_uid=:uid AND user_id=:target FOR UPDATE', [':uid' => $uid, ':target' => $targetId]);
                if (!$membership || !(new PermissionService($db))->hasPermission($targetId, 'workspaces.use')) {
                    throw new DomainException('Новый владелец должен быть активным участником с доступом к модулю', 403);
                }

                $db->execute('UPDATE project_workspaces SET owner_user_id=:target,version=version+1 WHERE uid=:uid',
                    [':uid' => $uid, ':target' => $targetId]);
                $db->execute('DELETE FROM project_workspace_members WHERE workspace_uid=:uid AND user_id=:target',
                    [':uid' => $uid, ':target' => $targetId]);
                $db->execute("INSERT INTO project_workspace_members(workspace_uid,user_id,role) VALUES(:uid,:actor,'manager')",
                    [':uid' => $uid, ':actor' => $actorId]);
                // Истёкшие предложения остаются истёкшими; все действующие закрываются независимо от автора.
                $db->execute("UPDATE project_workspace_invitations SET state='revoked'
                    WHERE workspace_uid=:uid AND state='pending' AND expires_at>UTC_TIMESTAMP()", [':uid' => $uid]);

                ++$version;
                $result = ['success' => true, 'uid' => $uid, 'version' => $version];
                $commands->complete($db, (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_APPLIED, $result, $version);
            }
            $db->endTransaction();
            return $result;
        } catch (Throwable $e) {
            $db->endTransaction(false);
            throw $e;
        }
    }

    public function changeArchiveState(int $actorId, string $uid, bool $archive, int $expectedVersion, string $commandId): array
    {
        return $this->changeLifecycle($actorId, $uid, $archive ? 'archive' : 'restore_archive', $expectedVersion, $commandId);
    }

    public function changeDeletionState(int $actorId, string $uid, bool $delete, int $expectedVersion, string $commandId): array
    {
        return $this->changeLifecycle($actorId, $uid, $delete ? 'delete' : 'restore_deleted', $expectedVersion, $commandId);
    }

    private function changeLifecycle(int $actorId, string $uid, string $operation, int $expectedVersion, string $commandId): array
    {
        $this->validateUid($uid);
        if ($expectedVersion < 1) {
            throw new InvalidArgumentException('Некорректная версия пространства');
        }

        $db = $this->db();
        $commands = new MutationCommandStore();
        [$from, $to] = match ($operation) {
            'archive' => [['active'], 'archived'],
            'restore_archive' => [['archived'], 'active'],
            'delete' => [['active', 'archived'], 'deleted'],
            'restore_deleted' => [['deleted'], null],
        };
        // Идентификатор действия и отпечатки уже выданных архивных квитанций не меняются.
        $action = 'workspace.' . $operation;
        $hash = $commands->requestHash(['state' => $to ?? 'restore_deleted', 'expected_version' => $expectedVersion]);
        $db->beginTransaction();
        try {
            $row = $db->fetchOne('SELECT pre_delete_state FROM project_workspaces WHERE uid=:uid FOR UPDATE', [':uid' => $uid]);
            $access = $this->requireCurrentMembership($actorId, $uid, in_array($operation, ['delete', 'restore_deleted'], true));
            if ($access['role'] !== 'owner') {
                throw new DomainException('Только владелец может изменить состояние пространства', 403);
            }
            $receipt = $commands->acquire($db, 'user:' . $actorId, $commandId, 'workspaces',
                $action, 'workspace', $uid, $hash);
            $version = $access['version'];
            if (!$receipt['owner']) {
                $result = $commands->storedResponse($receipt['record']);
            } elseif ($expectedVersion !== $version) {
                $result = ['success' => false, 'error' => 'version_conflict', 'current_version' => $version];
                $commands->complete($db, (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_CONFLICT, $result, $version);
            } else {
                $state = $to ?? ($row['pre_delete_state'] ?? null);
                if (!in_array($access['state'], $from, true) || !in_array($state, ['active', 'archived', 'deleted'], true)) {
                    throw new DomainException('Переход из текущего состояния невозможен', 409);
                }
                $db->execute('UPDATE project_workspaces
                    SET lifecycle_state=:state,pre_delete_state=:previous,version=version+1 WHERE uid=:uid',
                    [':uid' => $uid, ':state' => $state, ':previous' => $operation === 'delete' ? $access['state'] : null]);
                if (in_array($operation, ['archive', 'delete'], true)) {
                    $db->execute("UPDATE project_workspace_invitations SET state='revoked'
                        WHERE workspace_uid=:uid AND state='pending' AND expires_at>UTC_TIMESTAMP()", [':uid' => $uid]);
                }
                ++$version;
                $result = ['success' => true, 'uid' => $uid, 'state' => $state, 'version' => $version];
                $commands->complete($db, (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_APPLIED, $result, $version);
            }
            $db->endTransaction();
            return $result;
        } catch (Throwable $e) {
            $db->endTransaction(false);
            throw $e;
        }
    }

    /** Проверяется под общей блокировкой строки пространства. */
    public function assertMemberCapacity(int $actorId, string $uid): void
    {
        $db = $this->db();
        $count = (int) $db->fetchValue('SELECT COUNT(*) FROM project_workspace_members WHERE workspace_uid=:uid', [':uid' => $uid]);
        $limit = (int) (new RolePolicyService($db))->effectiveValue($actorId, 'workspaces', 'max_members');
        if ($count + 2 > min(1000, $limit > 0 ? $limit : 1000)) {
            throw new DomainException('Достигнут лимит участников', 403);
        }
    }

    /** Ограниченная страница: недоступные цели не возвращают даже UID или счётчик. */
    public function resourceLinks(int $actorId, string $uid, int $page = 1): array
    {
        $this->requireWorkspaceAccess($actorId, $uid);
        if ($page < 1 || $page > 10000) throw new InvalidArgumentException('Некорректная страница');
        $rows = $this->db()->fetchAll('SELECT resource_type,resource_uid FROM project_workspace_links
            WHERE workspace_uid=:uid ORDER BY resource_type,resource_uid LIMIT 50 OFFSET ' . (($page - 1) * 50), [':uid' => $uid]);
        $result = [];
        foreach ($rows as $row) {
            try {
                $target = $this->resourceProvider($row['resource_type'])->resolveCalendarLinkTarget($actorId, $row['resource_uid']);
                $result[] = ['type' => $row['resource_type'], ...$target];
            } catch (DomainException) { /* Отозванная цель не раскрывается. */ }
        }
        $this->requireWorkspaceAccess($actorId, $uid);
        return $result;
    }

    public function changeResourceLink(int $actorId, string $uid, string $type, string $resourceUid, bool $attach, int $expectedVersion, string $commandId): array
    {
        $this->validateUid($uid);
        if ($resourceUid === '' || strlen($resourceUid) > 64 || preg_match('/[\x00-\x1F\x7F]/', $resourceUid)
            || $expectedVersion < 1) throw new InvalidArgumentException('Некорректная связь');
        // Тип общей задачи сохраняет ссылку даже при временно выключенном Tasks:
        // владелец рабочего пространства всё равно может снять её по известному UID.
        $provider = $type === 'shared_task' ? null : $this->resourceProvider($type);
        $db = $this->db();
        $commands = new MutationCommandStore();
        $hash = $commands->requestHash(['type' => $type, 'uid' => $resourceUid, 'attach' => $attach, 'version' => $expectedVersion]);
        $db->beginTransaction();
        try {
            $db->fetchOne('SELECT uid FROM project_workspaces WHERE uid=:uid FOR UPDATE', [':uid' => $uid]);
            $access = $this->requireWorkspaceAccess($actorId, $uid, true);
            // Снятие недоступной ссылки допустимо, чтобы отозванный ресурс не застревал в проекте.
            if ($attach) ($provider ?? $this->resourceProvider($type))->resolveCalendarLinkTarget($actorId, $resourceUid);
            $receipt = $commands->acquire($db, 'user:' . $actorId, $commandId, 'workspaces', 'workspace.link', 'workspace', $uid, $hash);
            if (!$receipt['owner']) {
                $result = $commands->storedResponse($receipt['record']);
            } elseif ($access['version'] !== $expectedVersion) {
                $result = ['success' => false, 'error' => 'version_conflict', 'current_version' => $access['version']];
                $commands->complete($db,(int)$receipt['record']['id'],$receipt['token'],MutationCommandStore::STATUS_CONFLICT,$result,$access['version']);
            } else {
                if ($attach) {
                    $existing = $db->fetchValue('SELECT resource_uid FROM project_workspace_links WHERE workspace_uid=:uid AND resource_type=:type AND resource_uid=:target',
                        [':uid'=>$uid, ':type'=>$type, ':target'=>$resourceUid]);
                    if ($existing === null && (int)$db->fetchValue('SELECT COUNT(*) FROM project_workspace_links WHERE workspace_uid=:uid', [':uid'=>$uid]) >= 1000) {
                        throw new DomainException('Достигнут лимит связей пространства',403);
                    }
                    $db->execute('INSERT IGNORE INTO project_workspace_links(workspace_uid,resource_type,resource_uid) VALUES(:uid,:type,:target)',
                        [':uid' => $uid, ':type' => $type, ':target' => $resourceUid]);
                } else {
                    $db->execute('DELETE FROM project_workspace_links WHERE workspace_uid=:uid AND resource_type=:type AND resource_uid=:target',
                        [':uid' => $uid, ':type' => $type, ':target' => $resourceUid]);
                }
                $db->execute('UPDATE project_workspaces SET version=version+1 WHERE uid=:uid', [':uid' => $uid]);
                $version = $access['version'] + 1;
                $result = ['success' => true, 'uid' => $uid, 'version' => $version];
                $commands->complete($db,(int)$receipt['record']['id'],$receipt['token'],MutationCommandStore::STATUS_APPLIED,$result,$version);
            }
            $db->endTransaction();
            return $result;
        } catch (Throwable $e) { $db->endTransaction(false); throw $e; }
    }

    private function resourceProvider(string $type): \Core\WorkspaceCalendarLinkTargetProvider
    {
        $name = match ($type) {
            'task' => 'workspace.tasks.calendar-links', 'note' => 'workspace.notes.calendar-links',
            'shared_task' => 'workspace.tasks.shared-task-links',
            'file' => 'workspace.files.calendar-links', 'event' => 'workspace.calendar.calendar-links',
            default => throw new InvalidArgumentException('Тип ресурса пока не поддерживается'),
        };
        $registry = $this->capabilities;
        if ($registry === null && \Core\ModuleRuntimeLoader::isBooted()) $registry = \Core\ModuleRuntimeLoader::getInstance()->capabilities();
        if ($registry === null || !$registry->has($name)) throw new DomainException('Модуль ресурса недоступен', 404);
        return $registry->require($name, \Core\WorkspaceCalendarLinkTargetProvider::class);
    }

    private function validateUid(string $uid): void
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $uid) !== 1) throw new InvalidArgumentException('Некорректный идентификатор пространства');
    }
}
