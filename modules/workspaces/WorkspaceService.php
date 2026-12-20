<?php
declare(strict_types=1);
namespace Modules\Workspaces;

use App\Services\AccountStateTransaction;
use App\Services\Notifications\DatabaseNotificationStore;
use App\Services\Notifications\NotificationEvent;
use App\Services\Notifications\NotificationService;
use App\Services\PermissionService;
use App\Services\RolePolicyService;
use Core\DatabaseManager;
use Core\MutationCommandStore;
use Core\ORM;
use Core\RouteTemplate;
use Core\WorkspaceAccessProvider;
use Core\WorkspaceSearchProvider;
use DomainException;
use InvalidArgumentException;
use Throwable;

/** Все изменения состава сериализуются строкой пространства, квитанция — в той же транзакции. */
final class WorkspaceService implements WorkspaceAccessProvider, WorkspaceSearchProvider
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

    public function searchCandidateIds(int $actor, string $query, int $limit): array
    {
        $query = trim($query);
        if ($query === '' || !mb_check_encoding($query, 'UTF-8')
            || mb_strlen($query, 'UTF-8') > self::MAX_QUERY_LENGTH
            || preg_match('/[\x00-\x1f\x7f]/', $query) === 1
            || $limit < 1 || $limit > self::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Некорректный запрос поиска пространств');
        }
        return array_column($this->activeSearchScope($actor, 'w.uid')
            ->whereContainsLiteral('w.name', $query)
            ->orderBy('w.uid', 'DESC')->limit($limit)->rows(), 'uid');
    }

    public function resolveSearchResults(int $actor, array $uids, ?string $searchQuery = null): array
    {
        if (!array_is_list($uids) || count($uids) > self::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Некорректный пакет поиска пространств');
        }
        $query = $this->activeSearchScope($actor, 'w.uid', 'w.name');
        if ($searchQuery !== null) $query->whereContainsLiteral('w.name', $searchQuery);
        if ($uids === []) return [];
        foreach ($uids as $uid) {
            if (!is_string($uid)) throw new InvalidArgumentException('Некорректный идентификатор пространства');
            $this->validateUid($uid);
        }
        $rows = $query->whereGroup(static function (ORM $matches) use ($uids): void {
            foreach (array_unique($uids) as $uid) $matches->whereOR('w.uid', '=', $uid);
        })->limit(self::MAX_CANDIDATES)->rows();
        $result = [];
        foreach ($rows as $row) {
            $uid = $row['uid'];
            $result[$uid] = ['uid' => $uid, 'title' => $row['name'],
                'href' => RouteTemplate::normalize('/workspaces') . '?workspace=' . rawurlencode($uid)];
        }
        return $result;
    }

    private function activeSearchScope(int $actor, string ...$columns): ORM
    {
        (new PermissionService($this->db()))->requirePermission($actor, 'workspaces.use');
        // Как в requireCurrentMembership: владелец или текущее членство; поиск только active.
        return ORM::fromTable($this->db(), 'project_workspaces', 'w', ...$columns)
            ->where('w.lifecycle_state', '=', 'active')
            ->whereGroup(static function (ORM $access) use ($actor): void {
                $access->where('w.owner_user_id', '=', $actor)
                    ->whereExists('project_workspace_members', 'm', static function (ORM $membership) use ($actor): void {
                        $membership->whereColumn('m.workspace_uid', '=', 'w.uid')->where('m.user_id', '=', $actor);
                    }, or: true);
            });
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
                    $db->execute('DELETE FROM project_workspace_task_watchers WHERE workspace_uid=:uid AND user_id=:target',
                        [':uid' => $uid, ':target' => $targetId]);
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
                if ($operation === 'delete') {
                    $db->execute('DELETE FROM project_workspace_task_watchers WHERE workspace_uid=:uid', [':uid' => $uid]);
                }
                if (in_array($operation, ['archive', 'delete'], true)) {
                    $db->execute("UPDATE project_workspace_invitations SET state='revoked'
                        WHERE workspace_uid=:uid AND state='pending' AND expires_at>UTC_TIMESTAMP()", [':uid' => $uid]);
                }
                ++$version;
                if ($operation === 'archive' || $operation === 'restore_archive') {
                    $this->publishArchiveChange($uid, $version, $state === 'archived');
                }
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

    /** Вызывается под той же блокировкой пространства, что и отзыв членства. */
    private function publishArchiveChange(string $uid, int $version, bool $archived): void
    {
        $db = $this->db();
        $permissions = new PermissionService($db);
        $recipients = [];
        foreach (ORM::fromTable($db, 'project_workspace_members', 'member', 'member.user_id')
            ->where('member.workspace_uid', '=', $uid)->rows() as $row) {
            $userId = (int) $row['user_id'];
            if ($permissions->hasPermission($userId, 'workspaces.use')) {
                $recipients[] = $userId;
            }
        }
        if ($recipients === []) {
            return;
        }

        // Имя пространства и данные его ресурсов не копируются в уведомление.
        // Переход по ссылке повторно проверяет текущий доступ к пространству.
        (new NotificationService(new DatabaseNotificationStore($db)))->publish(new NotificationEvent(
            name: $archived ? 'workspaces.archived' : 'workspaces.restored',
            version: 1,
            idempotencyKey: 'workspaces:archive-state:' . $uid . ':' . $version,
            source: 'workspaces',
            category: 'workspaces.lifecycle',
            importance: NotificationEvent::IMPORTANCE_LOW,
            title: $archived ? 'Рабочее пространство архивировано' : 'Рабочее пространство возвращено из архива',
            body: 'Откройте рабочее пространство, чтобы посмотреть его текущее состояние.',
            recipientUserIds: $recipients,
            targetPath: '/workspaces/?workspace=' . $uid,
        ));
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

    /** @return list<array<string,mixed>> */
    public function resourceLinks(int $actorId, string $uid, int $page = 1): array
    {
        return $this->resourceLinkPage($actorId, $uid, $page)['items'];
    }

    /** Страница только из видимых целей: скрытые ссылки не влияют на наличие продолжения. */
    public function resourceLinkPage(int $actorId, string $uid, int $page = 1): array
    {
        $this->requireWorkspaceAccess($actorId, $uid);
        if ($page < 1 || $page > 10000) throw new InvalidArgumentException('Некорректная страница');
        $size = 50;
        $skip = ($page - 1) * $size;
        $items = [];
        $last = null;
        while (true) {
            $params = [':uid' => $uid];
            $after = '';
            if ($last !== null) {
                $after = ' AND (resource_type>:type_after OR (resource_type=:same_type AND resource_uid>:uid_after))';
                $params += [':type_after' => $last['resource_type'], ':same_type' => $last['resource_type'],
                    ':uid_after' => $last['resource_uid']];
            }
            $rows = $this->db()->fetchAll('SELECT resource_type,resource_uid FROM project_workspace_links
                WHERE workspace_uid=:uid' . $after . ' ORDER BY resource_type,resource_uid LIMIT 50', $params);
            $groups = [];
            foreach ($rows as $row) {
                $groups[$row['resource_type']][] = $row['resource_uid'];
            }
            $resolved = [];
            foreach ($groups as $type => $uids) {
                try {
                    $resolved[$type] = $this->resourceProvider($type)->resolveCalendarLinkTargets($actorId, $uids);
                } catch (DomainException) { /* Недоступный модуль и цели не раскрываются. */ }
            }
            foreach ($rows as $row) {
                $type = $row['resource_type'];
                $target = $resolved[$type][$row['resource_uid']] ?? null;
                if ($target === null || !$this->isSafeResourceHref($target['href'])) continue;
                if ($skip > 0) { --$skip; continue; }
                // Сохраняем ключ уже записанной связи для снятия старых ссылок
                // и строим ссылки фокусировки только из разрешённой цели источника.
                $target['href'] = match ($type) {
                    'task' => $target['href'] . '?task=' . rawurlencode($target['uid']),
                    'event' => $target['href'] . '?event=' . rawurlencode($target['uid']),
                    default => $target['href'],
                };
                $target['uid'] = $row['resource_uid'];
                $items[] = ['type' => $type, ...$target];
                if (count($items) > $size) break 2;
            }
            if (count($rows) < $size) break;
            $last = $rows[array_key_last($rows)];
        }
        $access = $this->requireWorkspaceAccess($actorId, $uid);
        return ['items' => array_slice($items, 0, $size), 'page' => $page, 'has_more' => count($items) > $size,
            'can_change' => $access['state'] === 'active' && $access['role'] !== 'viewer', 'version' => $access['version']];
    }

    private function isSafeResourceHref(string $href): bool
    {
        return str_starts_with($href, '/') && !str_starts_with($href, '//')
            && !str_contains($href, '\\') && !preg_match('/[\x00-\x20\x7F]/', $href);
    }

    public function changeResourceLink(int $actorId, string $uid, string $type, string $resourceUid, bool $attach, int $expectedVersion, string $commandId): array
    {
        $this->validateUid($uid);
        if ($resourceUid === '' || strlen($resourceUid) > 64 || preg_match('/[\x00-\x1F\x7F]/', $resourceUid)
            || ($type === 'visual_board' && preg_match('/^[a-f0-9]{32}$/D', $resourceUid) !== 1)
            || $expectedVersion < 1) throw new InvalidArgumentException('Некорректная связь');
        $capability = $this->resourceCapabilityName($type);
        $db = $this->db();
        $commands = new MutationCommandStore();
        $hash = $commands->requestHash(['type' => $type, 'uid' => $resourceUid, 'attach' => $attach, 'version' => $expectedVersion]);
        $db->beginTransaction();
        try {
            $db->fetchOne('SELECT uid FROM project_workspaces WHERE uid=:uid FOR UPDATE', [':uid' => $uid]);
            $access = $this->requireWorkspaceAccess($actorId, $uid, true);
            // Снятие недоступной ссылки допустимо, чтобы отозванный ресурс не застревал в проекте.
            if ($attach) {
                $target = $this->requireResourceCapability($capability)->resolveCalendarLinkTarget($actorId, $resourceUid);
                if ($target['uid'] !== $resourceUid || ($type === 'event' && $resourceUid !== strtolower($resourceUid))
                    || !$this->isSafeResourceHref($target['href'])) {
                    throw new InvalidArgumentException('Требуется точный UID доступного ресурса');
                }
            }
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

    /** Роли конкретной привязанной задачи, а не права или членство. */
    public function sharedTaskRoles(int $actorId, string $uid, string $taskUid): array
    {
        $this->requireWorkspaceAccess($actorId, $uid);
        $this->requireSharedTaskLink($uid, $taskUid);
        $provider = $this->resourceProvider('shared_task');
        $provider->resolveCalendarLinkTarget($actorId, $taskUid);
        $stored = $this->db()->fetchAll("SELECT user_id FROM project_workspace_task_watchers
            WHERE workspace_uid=:uid AND resource_type='shared_task' AND resource_uid=:task ORDER BY user_id",
            [':uid' => $uid, ':task' => $taskUid]);

        $watchers = [];
        foreach ($stored as $row) {
            $watcher = (int) $row['user_id'];
            try {
                $this->requireWorkspaceAccess($watcher, $uid);
                $provider->resolveCalendarLinkTarget($watcher, $taskUid);
                $watchers[] = $watcher;
            } catch (DomainException $error) {
                if (!in_array($error->getCode(), [403, 404], true)) throw $error;
            }
        }

        $access = $this->requireWorkspaceAccess($actorId, $uid);
        $this->requireSharedTaskLink($uid, $taskUid);
        $roles = $this->sharedTaskRoleData($actorId, $taskUid);
        return [
            'task_uid' => $taskUid, 'creator_id' => $roles['creator_id'], 'assignee_ids' => $roles['assignee_ids'],
            'watcher_ids' => $watchers, 'version' => $access['version'],
            'can_edit_watchers' => $roles['can_edit'] && $access['state'] === 'active' && $access['role'] !== 'viewer',
        ];
    }

    public function changeSharedTaskWatcher(int $actorId, string $uid, string $taskUid, int $targetId,
        bool $watch, int $expectedVersion, string $commandId): array
    {
        $this->validateUid($uid);
        if ($targetId < 1 || $expectedVersion < 1) throw new InvalidArgumentException('Некорректный наблюдатель или версия');
        $db = $this->db();
        $commands = new MutationCommandStore();
        $hash = $commands->requestHash(['task_uid' => $taskUid, 'target' => $targetId, 'watch' => $watch, 'version' => $expectedVersion]);
        $db->beginTransaction();
        try {
            $db->fetchOne('SELECT uid FROM project_workspaces WHERE uid=:uid FOR UPDATE', [':uid' => $uid]);
            $access = $this->requireWorkspaceAccess($actorId, $uid, true);
            $this->requireSharedTaskLink($uid, $taskUid);
            $provider = $this->resourceProvider('shared_task');
            if (!$this->sharedTaskRoleData($actorId, $taskUid)['can_edit']) {
                throw new DomainException('Изменение наблюдателей недоступно', 403);
            }
            if ($watch) {
                $this->requireWorkspaceAccess($targetId, $uid);
                $provider->resolveCalendarLinkTarget($targetId, $taskUid);
            }
            $receipt = $commands->acquire($db, 'user:' . $actorId, $commandId, 'workspaces',
                'workspace.shared_task_watcher', 'workspace', $uid, $hash);
            if (!$receipt['owner']) {
                $result = $commands->storedResponse($receipt['record']);
            } elseif ($expectedVersion !== $access['version']) {
                $result = ['success' => false, 'error' => 'version_conflict', 'current_version' => $access['version']];
                $commands->complete($db, (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_CONFLICT, $result, $access['version']);
            } else {
                $params = [':uid' => $uid, ':task' => $taskUid, ':target' => $targetId];
                if ($watch) {
                    $db->execute("INSERT INTO project_workspace_task_watchers (workspace_uid,resource_type,resource_uid,user_id)
                        VALUES (:uid,'shared_task',:task,:target) ON DUPLICATE KEY UPDATE user_id=user_id", $params);
                } else {
                    $db->execute("DELETE FROM project_workspace_task_watchers
                        WHERE workspace_uid=:uid AND resource_type='shared_task' AND resource_uid=:task AND user_id=:target", $params);
                }
                $db->execute('UPDATE project_workspaces SET version=version+1 WHERE uid=:uid', [':uid' => $uid]);
                $version = $access['version'] + 1;
                $result = ['success' => true, 'uid' => $uid, 'version' => $version];
                $commands->complete($db, (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_APPLIED, $result, $version);
            }
            $db->endTransaction();
            return $result;
        } catch (Throwable $e) { $db->endTransaction(false); throw $e; }
    }

    private function requireSharedTaskLink(string $uid, string $taskUid): void
    {
        $this->validateUid($taskUid);
        $link = ORM::fromTable($this->db(), 'project_workspace_links', 'link', 'link.resource_uid')
            ->where('link.workspace_uid', '=', $uid)
            ->where('link.resource_type', '=', 'shared_task')
            ->where('link.resource_uid', '=', $taskUid)
            ->firstRow();
        if ($link === null) {
            throw new DomainException('Связанная задача не найдена или недоступна', 404);
        }
    }

    private function sharedTaskRoleData(int $actorId, string $taskUid): array
    {
        $data = $this->requireResourceCapability('workspace.tasks.shared-task-roles')
            ->resolveCalendarLinkTarget($actorId, $taskUid)['work_roles'] ?? null;
        if ($data === null) throw new DomainException('Роли связанной задачи недоступны', 404);
        return $data;
    }

    private function resourceProvider(string $type): \Core\WorkspaceCalendarLinkTargetProvider
    {
        return $this->requireResourceCapability($this->resourceCapabilityName($type));
    }

    private function resourceCapabilityName(string $type): string
    {
        return match ($type) {
            'task' => 'workspace.tasks.calendar-links', 'note' => 'workspace.notes.calendar-links',
            'shared_task' => 'workspace.tasks.shared-task-links',
            'task_board' => 'workspace.tasks.shared-board-links',
            'visual_board' => 'workspace.boards.resource-links',
            'file' => 'workspace.files.resource-links', 'event' => 'workspace.calendar.calendar-links',
            default => throw new InvalidArgumentException('Тип ресурса пока не поддерживается'),
        };
    }

    private function requireResourceCapability(string $name): \Core\WorkspaceCalendarLinkTargetProvider
    {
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
