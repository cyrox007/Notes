<?php

declare(strict_types=1);

namespace App\Services\Files;

use DomainException;
use InvalidArgumentException;
use PDO;
use Core\DatabaseManager;

/**
 * Централизованная проверка прав файловых пространств.
 * Ни путь на диске, ни скрытая кнопка интерфейса не дают права доступа.
 */
final class FileSpaceAccessService
{
    public const array PERMISSIONS = [
        'view', 'list', 'download', 'upload', 'create_folder',
        'rename_own', 'rename_others', 'delete_own', 'delete_others',
        'move_own', 'move_others', 'replace_own', 'replace_others',
        'share', 'history', 'restore', 'manage_acl',
    ];

    private readonly DatabaseManager $db;

    public function __construct(PDO|DatabaseManager $connection)
    {
        $this->db = $connection instanceof DatabaseManager
            ? $connection : DatabaseManager::forConnection($connection);
    }

    /** @return array<string,mixed> */
    public function space(string $uid = 'global'): array
    {
        $space = $this->db->fetchOne(
            'SELECT id,uid,space_type,owner_user_id,name,version,is_archived
             FROM file_spaces WHERE uid=:uid LIMIT 1',
            [':uid' => $uid]
        );
        if (!is_array($space) || (int) $space['is_archived'] !== 0) {
            throw new DomainException('Файловое пространство недоступно', 404);
        }
        return $space;
    }

    /**
     * Общий порядок блокировок для изменяющих команд: пространство → узел.
     * Вложенная операция удерживает разделяемую блокировку пространства,
     * не сериализуя независимые каталоги; корневые/перемещающие команды
     * используют эксклюзивную блокировку.
     */
    public function lockSpaceVersion(int $spaceId, bool $exclusive): int
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('Блокировка пространства требует транзакцию');
        }
        $version = $this->db->fetchValue(
            'SELECT version FROM file_spaces WHERE id=:id AND is_archived=0 '
            . ($exclusive ? 'FOR UPDATE' : 'LOCK IN SHARE MODE'),
            [':id' => $spaceId]
        );
        if ($version === null) {
            throw new DomainException('Файловое пространство недоступно', 404);
        }
        return (int) $version;
    }

    /** @return array<string,mixed> */
    public function node(int $spaceId, int $nodeId, bool $includeDeleted = false): array
    {
        $node = $this->db->fetchOne(
            'SELECT id,uid,space_id,parent_id,node_type,name,created_by,
                    inherit_acl,version,is_deleted
             FROM file_space_nodes
             WHERE space_id=:space_id AND id=:id AND ' . ($includeDeleted ? '1=1' : 'is_deleted=0') . ' LIMIT 1',
            [':space_id' => $spaceId, ':id' => $nodeId]
        );
        if (!is_array($node)) {
            throw new DomainException('Папка или файл недоступны', 404);
        }
        return $node;
    }

    /** @return array<string,mixed> */
    public function actor(int $userId): array
    {
        if ($userId < 1) {
            throw new DomainException('Требуется авторизация', 401);
        }
        $user = $this->db->fetchOne(
            "SELECT id FROM users WHERE id=:id
             AND is_active=1 AND account_status='active' LIMIT 1",
            [':id' => $userId]
        );
        if (!is_array($user)) {
            throw new DomainException('Учётная запись недоступна', 403);
        }
        $memberships = $this->db->fetchAll(
            'SELECT r.id,r.code FROM roles r
             JOIN user_roles ur ON ur.role_id=r.id
             WHERE ur.user_id=:id',
            [':id' => $userId]
        );
        $groups = array_map('intval', array_column($this->db->fetchAll(
            'SELECT group_id FROM file_access_group_members WHERE user_id=:id',
            [':id' => $userId]
        ), 'group_id'));
        $ids = array_map('intval', array_column($memberships, 'id'));
        $codes = array_column($memberships, 'code');
        return [
            'id' => $userId,
            'roles' => $ids,
            'groups' => $groups,
            // Только действующие назначения ролей. Исторический users.role
            // не возвращает отозванные административные полномочия.
            'is_admin' => in_array('admin', $codes, true)
                || in_array('superadmin', $codes, true),
        ];
    }

    /**
     * @param array<string,mixed>|null $target
     * @return array{allowed:bool,source:string}
     */
    public function decision(int $userId, string $spaceUid, ?int $nodeId, string $permission, bool $includeDeletedTarget = false): array
    {
        return $this->decisions(
            $userId, $spaceUid, $nodeId, [$permission], $includeDeletedTarget
        )[$permission];
    }

    /**
     * Проверяет несколько прав в рамках одной операции без повторных чтений
     * пользователя, предков и одинаковых правил. Данные не кешируются между
     * вызовами: изменение ACL вступает в силу для следующей операции.
     *
     * @param list<string> $permissions
     * @return array<string,array{allowed:bool,source:string,subject?:string}>
     */
    public function decisions(
        int $userId, string $spaceUid, ?int $nodeId, array $permissions,
        bool $includeDeletedTarget = false
    ): array {
        $permissions = array_values(array_unique($permissions));
        foreach ($permissions as $permission) {
            if (!in_array($permission, self::PERMISSIONS, true)) {
                throw new InvalidArgumentException('Неизвестное файловое право');
            }
        }
        if ($permissions === []) {
            return [];
        }

        $actor = $this->actor($userId);
        $space = $this->space($spaceUid);
        if ($space['space_type'] === 'personal') {
            $allowed = (int) $space['owner_user_id'] === $userId;
            return array_fill_keys($permissions, [
                'allowed' => $allowed, 'source' => 'personal_owner',
            ]);
        }

        // Цепочка проверяется и для администратора: удалённые предки
        // не должны становиться доступными через прямой маршрут.
        $chain = $this->chain((int) $space['id'], $nodeId, $includeDeletedTarget);
        $rules = $actor['is_admin'] ? [] : $this->loadRules(
            (int) $space['id'], array_values(array_unique(array_column($chain, 'key'))), $permissions, $actor
        );
        return $this->resolveChainPermissions($actor, $chain, $permissions, $rules);
    }

    /**
     * Версии доступных для восстановления родительских папок корзины.
     * Читаем членство и правила один раз; предков — пакетами по глубине.
     * @param list<int|null> $parentIds
     * @return array<string,int> Ключи root / node:ID.
     */
    public function restoreContainerVersions(int $userId, array $parentIds): array
    {
        if ($parentIds === []) {
            return [];
        }
        if (count($parentIds) > 300) {
            throw new InvalidArgumentException('Превышен размер пакета корзины');
        }
        $actor = $this->actor($userId);
        $space = $this->space('global');
        $spaceId = (int) $space['id'];
        $nodes = $this->loadActiveAncestors($spaceId, $parentIds);
        $chains = [];
        $versions = [];
        $scopes = [];
        foreach ($parentIds as $parent) {
            $key = $parent === null ? 'root' : 'node:' . $parent;
            if (isset($chains[$key]) || ($parent !== null && ($nodes[$parent]['node_type'] ?? '') !== 'folder')) {
                continue;
            }
            try {
                $chain = $this->chain($spaceId, $parent, false, $nodes);
            } catch (DomainException) {
                continue;
            }
            $chains[$key] = $chain;
            $versions[$key] = (int) ($parent === null ? $space['version'] : $nodes[$parent]['version']);
            foreach ($chain as $scope) {
                $scopes[$scope['key']] = true;
            }
        }
        if ($chains === []) {
            return [];
        }
        if ($space['space_type'] === 'personal') {
            return (int) $space['owner_user_id'] === $userId ? $versions : [];
        }
        $permissions = ['view', 'restore'];
        $rules = $actor['is_admin'] ? [] : $this->loadRules($spaceId, array_keys($scopes), $permissions, $actor);
        $allowed = [];
        foreach ($chains as $key => $chain) {
            $rights = $this->resolveChainPermissions($actor, $chain, $permissions, $rules);
            if ($rights['view']['allowed'] && $rights['restore']['allowed']) {
                $allowed[$key] = $versions[$key];
            }
        }
        return $allowed;
    }

    /** @param list<int|null> $parentIds @return array<int,array<string,mixed>> */
    private function loadActiveAncestors(int $spaceId, array $parentIds): array
    {
        $frontier = array_fill_keys(array_filter($parentIds, static fn (?int $id): bool => $id !== null), true);
        $seen = [];
        $nodes = [];
        for ($depth = 0; $depth < 64 && $frontier !== []; ++$depth) {
            $ids = array_keys(array_diff_key($frontier, $seen));
            if ($ids === []) {
                break;
            }
            $seen += array_fill_keys($ids, true);
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $rows = $this->db->fetchAll(
                'SELECT id,parent_id,node_type,created_by,inherit_acl,version
                 FROM file_space_nodes WHERE space_id=? AND is_deleted=0 AND id IN (' . $marks . ')',
                [$spaceId, ...$ids]
            );
            $frontier = [];
            foreach ($rows as $node) {
                $nodes[(int) $node['id']] = $node;
                if ($node['parent_id'] !== null && !isset($seen[(int) $node['parent_id']])) {
                    $frontier[(int) $node['parent_id']] = true;
                }
            }
        }
        return $nodes;
    }

    private function loadRules(int $spaceId, array $scopes, array $permissions, array $actor): array
    {
        $rights = array_values(array_unique([...$permissions, 'view']));
        $scopeMarks = implode(',', array_fill(0, count($scopes), '?'));
        $rightMarks = implode(',', array_fill(0, count($rights), '?'));
        // Неприменимые к текущему субъекту правила не передаются в PHP.
        // Автор проверяется по конкретному узлу; сохраняем allow/deny и наследование.
        $params = [$spaceId, ...$scopes, ...$rights, $actor['id']];
        $subjects = ["subject_type IN ('everyone','author')", "(subject_type='user' AND subject_id=?)"];
        foreach (['role'=>'roles', 'group'=>'groups'] as $type => $key) {
            if ($actor[$key] !== []) {
                $subjects[] = "(subject_type='" . $type . "' AND subject_id IN ("
                    . implode(',', array_fill(0, count($actor[$key]), '?')) . '))';
                array_push($params, ...$actor[$key]);
            }
        }
        $rows = $this->db->fetchAll(
            'SELECT scope_key,permission_key,subject_type,subject_id,effect
             FROM file_space_acl WHERE space_id=?
               AND scope_key IN (' . $scopeMarks . ')
               AND permission_key IN (' . $rightMarks . ')
               AND (' . implode(' OR ', $subjects) . ')',
            $params
        );
        $rules = [];
        foreach ($rows as $rule) {
            $rules[$rule['scope_key']][$rule['permission_key']][] = $rule;
        }
        return $rules;
    }

    /** Единое разрешение прав для одиночной и пакетной цепочки предков. */
    private function resolveChainPermissions(array $actor, array $chain, array $permissions, array $rules): array
    {
        if ($actor['is_admin']) {
            return array_fill_keys($permissions, [
                'allowed' => true, 'source' => 'administrator',
                'subject' => 'administrator',
            ]);
        }
        $ancestors = array_slice($chain, 1);
        foreach ($ancestors as $index => $_scope) {
            $visible = $this->resolveLoaded(
                $actor, array_slice($ancestors, $index), 'view', $rules
            );
            if (!$visible['allowed']) {
                return array_fill_keys($permissions, [
                    'allowed' => false, 'source' => 'ancestor',
                    'subject' => 'closed_ancestor',
                ]);
            }
        }
        $result = [];
        foreach ($permissions as $permission) {
            $result[$permission] = $this->resolveLoaded($actor, $chain, $permission, $rules);
        }
        return $result;
    }

    /**
     * Пакетная проверка прав для дочерних объектов одного каталога.
     * Членство пользователя и набор правил считываются один раз на пачку.
     * Не хранит права между запросами или операциями изменения ACL.
     *
     * @param list<array<string,mixed>> $items
     * @param list<string> $permissions
     * @return array<int,array<string,array{allowed:bool,source:string,subject:string}>>
     */
    public function childrenRights(
        int $userId, ?int $parentId, array $items, array $permissions
    ): array {
        // Обе проверки используют один свежий набор данных субъекта, пространства
        // и цепочки в рамках этой пачки; следующая пачка читает их заново.
        $actor = $this->actor($userId);
        $space = $this->space('global');
        $personal = $space['space_type'] === 'personal';
        if ($personal && (int) $space['owner_user_id'] !== $userId) {
            throw new DomainException('Объект не найден или недоступен', 404);
        }
        $parentChain = $this->chain((int) $space['id'], $parentId);
        if (!$personal) {
            $required = ['view', 'list'];
            $parentRules = $actor['is_admin'] ? [] : $this->loadRules(
                (int) $space['id'], array_column($parentChain, 'key'), $required, $actor
            );
            $parentRights = $this->resolveChainPermissions($actor, $parentChain, $required, $parentRules);
            if (!$parentRights['view']['allowed'] || !$parentRights['list']['allowed']) {
                throw new DomainException('Объект не найден или недоступен', 404);
            }
        }
        $permissions = array_values(array_unique($permissions));
        foreach ($permissions as $permission) {
            if (!in_array($permission, self::PERMISSIONS, true)) {
                throw new InvalidArgumentException('Неизвестное файловое право');
            }
        }
        if (count($items) > 100 || count($permissions) > count(self::PERMISSIONS)) {
            throw new InvalidArgumentException('Превышен допустимый размер проверки файловых прав');
        }
        if ($items === []) {
            return [];
        }

        $result = [];

        if ($actor['is_admin']) {
            foreach ($items as $item) {
                $id = (int) $item['id'];
                foreach ($permissions as $permission) {
                    $result[$id][$permission] = [
                        'allowed' => true, 'source' => 'administrator',
                        'subject' => 'administrator',
                    ];
                }
            }
            return $result;
        }

        $scopes = array_column($parentChain, 'key');
        foreach ($items as $item) {
            $scopes[] = 'node:' . (int) $item['id'];
        }
        $scopes = array_values(array_unique($scopes));
        $rules = $this->loadRules((int) $space['id'], $scopes, $permissions, $actor);

        foreach ($items as $item) {
            $id = (int) $item['id'];
            $chain = [[
                'key' => 'node:' . $id,
                'parent' => $parentId,
                'author' => $item['created_by'] === null ? null : (int) $item['created_by'],
                'inherit' => (int) $item['inherit_acl'] === 1,
            ], ...$parentChain];
            foreach ($permissions as $permission) {
                $result[$id][$permission] = $this->resolveLoaded(
                    $actor, $chain, $permission, $rules
                );
            }
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $actor
     * @param list<array{key:string,parent:?int,author:?int,inherit:bool}> $chain
     * @param array<string,array<string,list<array<string,mixed>>>> $rules
     * @return array{allowed:bool,source:string,subject:string}
     */
    private function resolveLoaded(
        array $actor, array $chain, string $permission, array $rules
    ): array {
        foreach ($chain as $scope) {
            $allowedBy = null;
            foreach ($rules[$scope['key']][$permission] ?? [] as $rule) {
                if (!$this->matches($actor, $scope['author'], $rule)) {
                    continue;
                }
                $subject = (string) $rule['subject_type'];
                if (in_array($subject, ['role', 'group', 'user'], true)) {
                    $subject .= ':' . (int) $rule['subject_id'];
                }
                if ($rule['effect'] === 'deny') {
                    return ['allowed' => false, 'source' => $scope['key'], 'subject' => $subject];
                }
                $allowedBy = $subject;
            }
            if ($allowedBy !== null) {
                return ['allowed' => true, 'source' => $scope['key'], 'subject' => $allowedBy];
            }
            if (!$scope['inherit']) {
                return [
                    'allowed' => false, 'source' => $scope['key'],
                    'subject' => 'inheritance_off',
                ];
            }
        }
        return ['allowed' => false, 'source' => 'default_deny', 'subject' => 'none'];
    }

    /** @return list<array{permission:string,allowed:bool,source:string,subject:string}> */
    public function explain(int $actorId, int $targetUserId, ?int $folderId = null): array
    {
        if (!$this->decision($actorId, 'global', $folderId, 'manage_acl')['allowed']) {
            throw new DomainException('Только управляющий правами может просматривать диагностику', 403);
        }
        $results = [];
        $decisions = $this->decisions($targetUserId, 'global', $folderId, self::PERMISSIONS);
        foreach (self::PERMISSIONS as $permission) {
            $decision = $decisions[$permission];
            $results[] = [
                'permission' => $permission,
                'allowed' => $decision['allowed'],
                'source' => $decision['source'],
                'subject' => $decision['subject'] ?? '',
            ];
        }
        return $results;
    }

    public function require(int $userId, string $spaceUid, ?int $nodeId, string $permission, bool $includeDeletedTarget = false): void
    {
        $result = $this->decision($userId, $spaceUid, $nodeId, $permission, $includeDeletedTarget);
        if (!$result['allowed']) {
            throw new DomainException('Объект не найден или недоступен', 404);
        }
    }

    /**
     * Корень всегда завершающий. Предел глубины не допускает циклических ссылок.
     * @return list<array{key:string,parent:?int,author:?int,inherit:bool}>
     */
    private function chain(int $spaceId, ?int $nodeId, bool $includeDeletedTarget = false, ?array $loaded = null): array
    {
        $chain = [];
        $seen = [];
        $cursor = $nodeId;
        while ($cursor !== null) {
            if (isset($seen[$cursor]) || count($chain) >= 64) {
                throw new DomainException('Небезопасная структура каталогов', 409);
            }
            $seen[$cursor] = true;
            $node = $loaded === null
                ? $this->node($spaceId, $cursor, $includeDeletedTarget && $cursor === $nodeId)
                : ($loaded[$cursor] ?? throw new DomainException('Папка или файл недоступны', 404));
            $chain[] = [
                'key' => 'node:' . $cursor,
                'parent' => $node['parent_id'] === null ? null : (int) $node['parent_id'],
                'author' => $node['created_by'] === null ? null : (int) $node['created_by'],
                'inherit' => (int) $node['inherit_acl'] === 1,
            ];
            $cursor = $node['parent_id'] === null ? null : (int) $node['parent_id'];
        }
        $chain[] = ['key' => 'space', 'parent' => null, 'author' => null, 'inherit' => true];
        return $chain;
    }

    /** @param array<string,mixed> $actor @param array<string,mixed> $rule */
    private function matches(array $actor, ?int $author, array $rule): bool
    {
        $id = (int) $rule['subject_id'];
        return match ($rule['subject_type']) {
            'everyone' => true,
            'user' => $id === $actor['id'],
            'role' => in_array($id, $actor['roles'], true),
            'group' => in_array($id, $actor['groups'], true),
            'author' => $author !== null && $author === $actor['id'],
            default => false,
        };
    }
}
