<?php

declare(strict_types=1);

namespace App\Services;

use Core\DatabaseManager;
use Core\ModuleRegistry;
use DomainException;
use InvalidArgumentException;
use Throwable;

final class RoleManagementService
{
    private const SYSTEM_ROLES = ['superadmin', 'admin', 'user'];
    private const MODULE_LABELS = [
        'admin' => 'Администрирование',
        'files' => 'Файлы',
        'messenger' => 'Мессенджер',
        'notes' => 'Блокнот',
        'tasks' => 'Задачи',
        'profile' => 'Профиль',
    ];

    private PermissionService $permissions;
    private RolePolicyService $policies;

    public function __construct(
        private ?DatabaseManager $db = null,
        ?PermissionService $permissions = null,
        ?RolePolicyService $policies = null
    ) {
        $this->db ??= DatabaseManager::getInstance();
        $this->permissions = $permissions ?? new PermissionService($this->db);
        $this->policies = $policies ?? new RolePolicyService($this->db, $this->permissions);
    }

    /** @return array{roles:list<array<string,mixed>>,permissions:list<array<string,mixed>>,users:list<array<string,mixed>>,policy_definitions:array<string,array<string,array<string,mixed>>>} */
    public function snapshot(int $actorId): array
    {
        $this->requireRoleManager($actorId);

        $activeModules = array_fill_keys($this->activeModuleIds(), true);
        $permissionRows = array_values(array_filter(
            $this->db->fetchAll(
                'SELECT id,code,module_id,description FROM permissions ORDER BY module_id ASC,code ASC'
            ),
            static fn (array $permission): bool => isset($activeModules[(string) ($permission['module_id'] ?? '')])
        ));
        $rolePermissionRows = $this->db->fetchAll(
            'SELECT rp.role_id,p.code FROM role_permissions rp '
            . 'JOIN permissions p ON p.id = rp.permission_id ORDER BY rp.role_id,p.code'
        );
        $permissionCodesByRole = [];
        foreach ($rolePermissionRows as $row) {
            $permissionCodesByRole[(int) $row['role_id']][] = (string) $row['code'];
        }

        $roleRows = $this->db->fetchAll(
            'SELECT id,code,name,description,is_system,created_at,updated_at FROM roles '
            . "ORDER BY FIELD(code,'superadmin','admin','user') DESC,is_system DESC,name ASC,id ASC"
        );
        $roles = [];
        $roleChoices = [];
        foreach ($roleRows as $role) {
            $roleId = (int) $role['id'];
            $roleCode = (string) $role['code'];
            $grantedCodes = $permissionCodesByRole[$roleId] ?? [];
            $explicitPolicies = $this->policies->rolePolicies($roleId);

            $permissionItems = [];
            foreach ($permissionRows as $permission) {
                $code = (string) $permission['code'];
                $permissionItems[] = [
                    'code' => $code,
                    'module_id' => (string) $permission['module_id'],
                    'module_label' => self::MODULE_LABELS[(string) $permission['module_id']] ?? (string) $permission['module_id'],
                    'description' => (string) ($permission['description'] ?? ''),
                    'granted' => in_array($code, $grantedCodes, true),
                    'locked' => $code === 'admin.roles.manage' || $roleCode === 'superadmin',
                ];
            }

            $policySections = [];
            foreach (RolePolicyService::definitions() as $module => $definitions) {
                if (!isset($activeModules[$module])) {
                    continue;
                }
                $items = [];
                foreach ($definitions as $key => $definition) {
                    $isExplicit = array_key_exists($key, $explicitPolicies[$module] ?? []);
                    $value = $isExplicit ? $explicitPolicies[$module][$key] : null;
                    $items[] = [
                        'key' => $key,
                        'label' => (string) $definition['label'],
                        'type' => (string) $definition['type'],
                        'help' => (string) ($definition['help'] ?? ''),
                        'unit' => (string) ($definition['unit'] ?? ''),
                        'is_explicit' => $isExplicit,
                        'value' => match ((string) $definition['type']) {
                            'bool' => $isExplicit ? ($value ? '1' : '0') : '__inherit__',
                            'string_list' => $isExplicit && is_array($value) ? implode(', ', $value) : '',
                            default => $isExplicit ? (string) $value : '',
                        },
                    ];
                }
                $policySections[] = [
                    'module_id' => $module,
                    'module_label' => self::MODULE_LABELS[$module] ?? $module,
                    'items' => $items,
                ];
            }

            $roles[] = [
                'id' => $roleId,
                'code' => $roleCode,
                'name' => (string) $role['name'],
                'description' => (string) ($role['description'] ?? ''),
                'is_system' => (int) $role['is_system'] === 1,
                'is_superadmin' => $roleCode === 'superadmin',
                'permission_items' => $permissionItems,
                'policy_sections' => $policySections,
                'assigned_users' => (int) $this->db->fetchValue(
                    'SELECT COUNT(*) FROM user_roles WHERE role_id = :role_id',
                    [':role_id' => $roleId]
                ),
            ];
            $roleChoices[] = [
                'id' => $roleId,
                'code' => $roleCode,
                'name' => (string) $role['name'],
            ];
        }

        $assignmentRows = $this->db->fetchAll(
            'SELECT ur.user_id,ur.role_id FROM user_roles ur ORDER BY ur.user_id,ur.role_id'
        );
        $assignments = [];
        foreach ($assignmentRows as $row) {
            $assignments[(int) $row['user_id']][] = (int) $row['role_id'];
        }

        $users = $this->db->fetchAll(
            'SELECT id,username,email,firstname,lastname,is_active,account_status FROM users ORDER BY username ASC,id ASC'
        );
        foreach ($users as &$user) {
            $userId = (int) $user['id'];
            $assigned = $assignments[$userId] ?? [];
            $user['role_ids'] = $assigned;
            $user['is_self'] = $userId === $actorId;
            $user['status_label'] = ((int) $user['is_active'] !== 1 || (string) $user['account_status'] === 'inactive')
                ? 'Деактивирован'
                : ((string) $user['account_status'] === 'blocked' ? 'Заблокирован' : 'Активен');
            $user['role_choices'] = array_map(
                static fn (array $choice): array => $choice + ['checked' => in_array($choice['id'], $assigned, true)],
                $roleChoices
            );
        }
        unset($user);

        return [
            'roles' => $roles,
            'permissions' => $permissionRows,
            'users' => $users,
            'policy_definitions' => array_intersect_key(RolePolicyService::definitions(), $activeModules),
        ];
    }

    public function createRole(int $actorId, string $code, string $name, string $description): int
    {
        $this->requireRoleManager($actorId);
        $code = strtolower(trim($code));
        $name = trim($name);
        $description = trim($description);

        if (preg_match('/^[a-z][a-z0-9_.-]{1,63}$/', $code) !== 1) {
            throw new InvalidArgumentException('Код роли: 2–64 символа, латиница, цифры, точка, _ и -', 422);
        }
        if (in_array($code, self::SYSTEM_ROLES, true)) {
            throw new DomainException('Системный код роли зарезервирован', 409);
        }
        $this->validateRoleText($name, $description);
        if ($this->db->fetchValue('SELECT 1 FROM roles WHERE code = :code LIMIT 1', [':code' => $code]) !== null) {
            throw new DomainException('Роль с таким кодом уже существует', 409);
        }

        $this->db->execute(
            'INSERT INTO roles (code,name,description,is_system) VALUES (:code,:name,:description,0)',
            [':code' => $code, ':name' => $name, ':description' => $description !== '' ? $description : null]
        );
        return (int) $this->db->lastInsertId();
    }

    /** @param list<string> $permissionCodes */
    public function updateRole(
        int $actorId,
        int $roleId,
        string $name,
        string $description,
        array $permissionCodes
    ): void {
        $this->requireRoleManager($actorId);
        $role = $this->role($roleId);
        $roleCode = (string) $role['code'];
        if ($roleCode === 'superadmin') {
            throw new DomainException('Системная роль superadmin имеет полный доступ и не редактируется', 409);
        }

        $name = trim($name);
        $description = trim($description);
        $this->validateRoleText($name, $description);
        $permissionCodes = $this->validatePermissionCodes($permissionCodes);
        if (in_array('admin.roles.manage', $permissionCodes, true)) {
            throw new DomainException('Право admin.roles.manage закреплено только за системным superadmin', 403);
        }

        $this->db->beginTransaction();
        try {
            if ((int) $role['is_system'] !== 1) {
                $this->db->execute(
                    'UPDATE roles SET name = :name,description = :description WHERE id = :id',
                    [':name' => $name, ':description' => $description !== '' ? $description : null, ':id' => $roleId]
                );
            }

            $preservedPermissionCodes = $this->inactivePermissionCodesForRole($roleId);
            $this->db->execute('DELETE FROM role_permissions WHERE role_id = :role_id', [':role_id' => $roleId]);
            foreach (array_values(array_unique(array_merge($preservedPermissionCodes, $permissionCodes))) as $code) {
                $this->db->execute(
                    'INSERT INTO role_permissions (role_id,permission_id) '
                    . 'SELECT :role_id,id FROM permissions WHERE code = :code',
                    [':role_id' => $roleId, ':code' => $code]
                );
            }
            $this->db->endTransaction(true);
        } catch (Throwable $e) {
            $this->db->endTransaction(false);
            throw $e;
        }
    }

    public function deleteRole(int $actorId, int $roleId): void
    {
        $this->requireRoleManager($actorId);
        $role = $this->role($roleId);
        if ((int) $role['is_system'] === 1) {
            throw new DomainException('Системную роль удалить нельзя', 409);
        }
        $assigned = (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM user_roles WHERE role_id = :role_id',
            [':role_id' => $roleId]
        );
        if ($assigned > 0) {
            throw new DomainException('Сначала снимите роль со всех пользователей', 409);
        }
        $this->db->execute('DELETE FROM roles WHERE id = :id', [':id' => $roleId]);
    }

    /** @param list<int|string> $roleIds */
    public function assignRoles(int $actorId, int $targetUserId, array $roleIds): void
    {
        $this->requireRoleManager($actorId);
        if ($targetUserId <= 0) {
            throw new InvalidArgumentException('Не указан пользователь', 422);
        }
        if ($targetUserId === $actorId) {
            throw new DomainException('Собственные роли меняются только через процедуру передачи владельца установки', 409);
        }
        if ($this->db->fetchValue('SELECT 1 FROM users WHERE id = :id LIMIT 1', [':id' => $targetUserId]) === null) {
            throw new DomainException('Пользователь не найден', 404);
        }

        $normalizedIds = [];
        foreach ($roleIds as $roleId) {
            $id = (int) $roleId;
            if ($id > 0) {
                $normalizedIds[$id] = true;
            }
        }
        $normalizedIds = array_keys($normalizedIds);
        if ($normalizedIds === []) {
            throw new InvalidArgumentException('У пользователя должна остаться хотя бы одна роль', 422);
        }

        $placeholders = [];
        $params = [];
        foreach ($normalizedIds as $index => $id) {
            $placeholder = ':role_' . $index;
            $placeholders[] = $placeholder;
            $params[$placeholder] = $id;
        }
        $validRoles = $this->db->fetchAll(
            'SELECT id,code FROM roles WHERE id IN (' . implode(',', $placeholders) . ')',
            $params
        );
        if (count($validRoles) !== count($normalizedIds)) {
            throw new InvalidArgumentException('Одна из выбранных ролей не существует', 422);
        }

        $newCodes = [];
        foreach ($validRoles as $role) {
            $newCodes[(string) $role['code']] = true;
        }
        $hadSuperadmin = $this->permissions->hasRole($targetUserId, 'superadmin');
        if ($hadSuperadmin && !isset($newCodes['superadmin'])) {
            $otherActiveOwners = (int) $this->db->fetchValue(
                "SELECT COUNT(DISTINCT ur.user_id) FROM user_roles ur "
                . 'JOIN roles r ON r.id = ur.role_id JOIN users u ON u.id = ur.user_id '
                . "WHERE r.code = 'superadmin' AND u.is_active = 1 AND u.account_status = 'active' AND ur.user_id <> :target",
                [':target' => $targetUserId]
            );
            if ($otherActiveOwners < 1) {
                throw new DomainException('Нельзя удалить последнего активного суперадминистратора', 409);
            }
        }

        $this->db->beginTransaction();
        try {
            // Повтор после потери ответа не должен заново записывать те же назначения.
            if ($this->db->fetchValue('SELECT id FROM users WHERE id = :id FOR UPDATE', [':id' => $targetUserId]) === null) {
                throw new DomainException('Пользователь не найден', 404);
            }
            $currentIds = array_map('intval', array_column($this->db->fetchAll(
                'SELECT role_id FROM user_roles WHERE user_id = :user_id FOR UPDATE',
                [':user_id' => $targetUserId]
            ), 'role_id'));
            sort($currentIds, SORT_NUMERIC);
            sort($normalizedIds, SORT_NUMERIC);
            if ($currentIds === $normalizedIds) {
                $this->db->endTransaction(true);
                return;
            }
            $this->db->execute('DELETE FROM user_roles WHERE user_id = :user_id', [':user_id' => $targetUserId]);
            foreach ($normalizedIds as $roleId) {
                $this->db->execute(
                    'INSERT INTO user_roles (user_id,role_id,assigned_by) VALUES (:user_id,:role_id,:assigned_by)',
                    [':user_id' => $targetUserId, ':role_id' => $roleId, ':assigned_by' => $actorId]
                );
            }
            $this->db->endTransaction(true);
        } catch (Throwable $e) {
            $this->db->endTransaction(false);
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    private function role(int $roleId): array
    {
        if ($roleId <= 0) {
            throw new InvalidArgumentException('Не указана роль', 422);
        }
        $role = $this->db->fetchOne(
            'SELECT id,code,name,description,is_system FROM roles WHERE id = :id LIMIT 1',
            [':id' => $roleId]
        );
        if (!$role) {
            throw new DomainException('Роль не найдена', 404);
        }
        return $role;
    }

    private function validateRoleText(string $name, string $description): void
    {
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Название роли должно содержать от 1 до 120 символов', 422);
        }
        if (mb_strlen($description) > 255) {
            throw new InvalidArgumentException('Описание роли не должно превышать 255 символов', 422);
        }
    }

    /** @param list<string> $permissionCodes @return list<string> */
    private function validatePermissionCodes(array $permissionCodes): array
    {
        $normalized = [];
        foreach ($permissionCodes as $code) {
            $value = strtolower(trim((string) $code));
            if ($value !== '') {
                $normalized[$value] = true;
            }
        }
        $codes = array_keys($normalized);
        if ($codes === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($codes as $index => $code) {
            $placeholder = ':permission_' . $index;
            $placeholders[] = $placeholder;
            $params[$placeholder] = $code;
        }
        $existing = $this->db->fetchAll(
            'SELECT code,module_id FROM permissions WHERE code IN (' . implode(',', $placeholders) . ')',
            $params
        );
        if (count($existing) !== count($codes)) {
            throw new InvalidArgumentException('Одна из выбранных возможностей не существует', 422);
        }

        $activeModules = array_fill_keys($this->activeModuleIds(), true);
        foreach ($existing as $permission) {
            if (!isset($activeModules[(string) ($permission['module_id'] ?? '')])) {
                throw new InvalidArgumentException('Нельзя изменить разрешение отключённого модуля', 409);
            }
        }
        return $codes;
    }

    /** @return list<string> */
    private function activeModuleIds(): array
    {
        try {
            return ModuleRegistry::getInstance()->enabledComposition();
        } catch (\Throwable) {
            // Служебные и изолированные проверки могут вызывать сервис без
            // полного bootstrap. В обычном HTTP runtime реестр уже загружен.
            return array_keys(self::MODULE_LABELS);
        }
    }

    /** @return list<string> */
    private function inactivePermissionCodesForRole(int $roleId): array
    {
        $activeModules = array_fill_keys($this->activeModuleIds(), true);
        $rows = $this->db->fetchAll(
            'SELECT p.code,p.module_id FROM role_permissions rp '
            . 'JOIN permissions p ON p.id = rp.permission_id '
            . 'WHERE rp.role_id = :role_id ORDER BY p.code',
            [':role_id' => $roleId]
        );

        $codes = [];
        foreach ($rows as $row) {
            if (!isset($activeModules[(string) ($row['module_id'] ?? '')])) {
                $codes[] = (string) $row['code'];
            }
        }
        return $codes;
    }

    private function requireRoleManager(int $actorId): void
    {
        $this->permissions->requirePermission($actorId, 'admin.roles.manage');
        if (!$this->permissions->hasRole($actorId, 'superadmin')) {
            throw new DomainException('Управление ролями доступно только суперадминистратору', 403);
        }
    }
}
