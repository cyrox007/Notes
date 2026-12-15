<?php

declare(strict_types=1);

namespace App\Services;

use Core\DatabaseManager;
use DomainException;
use InvalidArgumentException;

/**
 * Central RBAC read boundary.
 *
 * Resource ownership remains a module responsibility. A global permission such
 * as notes.use never authorizes access to another user's note by itself.
 */
final class PermissionService
{
    public function __construct(private ?DatabaseManager $db = null)
    {
        $this->db ??= DatabaseManager::getInstance();
    }

    /**
     * Удерживает текущие назначения и выдачи прав до конца изменяющей транзакции.
     * Вызывать после блокировки аккаунта, до первого обычного чтения RBAC.
     * Если передано обязательное право, проверить его текущими блокирующими
     * чтениями, независимо от ранее открытого снимка вызывающей транзакции.
     */
    public function lockGrantsForUser(int $userId, ?string $requiredPermission = null): void
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('Блокировка полномочий требует активную транзакцию');
        }
        if ($requiredPermission !== null) {
            if ($userId <= 0) {
                throw new DomainException('Требуется авторизация', 401);
            }
            $requiredPermission = $this->normalizePermissionCode($requiredPermission);
            if ($this->db->fetchValue(
                "SELECT id FROM users WHERE id=:user AND is_active=1 AND account_status='active' LOCK IN SHARE MODE",
                [':user' => $userId]
            ) === null) {
                throw new DomainException('Недостаточно прав для операции', 403);
            }
        }
        $columns = $requiredPermission === null ? 'r.id' : "r.id,(r.code = 'superadmin') AS is_superadmin";
        $roles = $this->db->fetchAll('SELECT ' . $columns . ' FROM user_roles ur JOIN roles r ON r.id=ur.role_id
            WHERE ur.user_id=:user ORDER BY r.id LOCK IN SHARE MODE', [':user' => $userId]);
        $granted = [];
        $superadmin = false;
        foreach ($roles as $role) {
            // updateRole удаляет прежние выдачи даже для системных ролей:
            // разделяемый замок этих строк не позволяет отозвать их до COMMIT.
            $permissions = $this->db->fetchAll('SELECT permission_id FROM role_permissions WHERE role_id=:role
                ORDER BY permission_id LOCK IN SHARE MODE', [':role' => $role['id']]);
            if ($requiredPermission === null) continue;
            $superadmin = $superadmin || (int) $role['is_superadmin'] === 1;
            foreach ($permissions as $permission) {
                $granted[(string) $permission['permission_id']] = true;
            }
        }
        if ($requiredPermission === null) return;

        // Только текущие блокирующие чтения: обычный SELECT в REPEATABLE READ
        // может вернуть право из снимка, сделанного до его отзыва.
        $permissionId = $this->db->fetchValue('SELECT id FROM permissions WHERE code=:code LOCK IN SHARE MODE',
            [':code' => $requiredPermission]);
        if ($permissionId === null || (!$superadmin && !isset($granted[(string) $permissionId]))) {
            throw new DomainException('Недостаточно прав для операции', 403);
        }
    }

    public function hasPermission(int $userId, string $permissionCode): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $permissionCode = $this->normalizePermissionCode($permissionCode);

        // Require an active account and a registered permission in the same read.
        $allowed = $this->db->fetchValue(
            'SELECT 1 FROM users u JOIN permissions p ON p.code = :permission '
            . "WHERE u.id = :user_id AND u.is_active = 1 AND u.account_status = 'active' "
            . 'AND (EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id '
            . "WHERE ur.user_id = u.id AND r.code = 'superadmin') "
            . 'OR EXISTS (SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id = ur.role_id '
            . 'WHERE ur.user_id = u.id AND rp.permission_id = p.id)) LIMIT 1',
            [':user_id' => $userId, ':permission' => $permissionCode]
        );

        return $allowed !== null;
    }

    public function requirePermission(int $userId, string $permissionCode): void
    {
        if ($userId <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }
        if (!$this->hasPermission($userId, $permissionCode)) {
            throw new DomainException('Недостаточно прав для операции', 403);
        }
    }

    public function hasRole(int $userId, string $roleCode): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $roleCode = $this->normalizeRoleCode($roleCode);

        return $this->db->fetchValue(
            'SELECT 1 FROM user_roles ur '
            . 'JOIN roles r ON r.id = ur.role_id '
            . 'WHERE ur.user_id = :user_id AND r.code = :role LIMIT 1',
            [':user_id' => $userId, ':role' => $roleCode]
        ) !== null;
    }

    /** @return list<string> */
    public function roleCodesForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT r.code FROM user_roles ur '
            . 'JOIN roles r ON r.id = ur.role_id '
            . 'WHERE ur.user_id = :user_id ORDER BY r.code ASC',
            [':user_id' => $userId]
        );
        return array_values(array_map(static fn (array $row): string => (string) $row['code'], $rows));
    }

    /** @return list<string> */
    public function permissionsForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $account = $this->db->fetchOne(
            'SELECT is_active,account_status FROM users WHERE id = :id LIMIT 1',
            [':id' => $userId]
        );
        if (
            !$account
            || (int) $account['is_active'] !== 1
            || (string) $account['account_status'] !== 'active'
        ) {
            return [];
        }

        if ($this->hasRole($userId, 'superadmin')) {
            $rows = $this->db->fetchAll('SELECT code FROM permissions ORDER BY code ASC');
        } else {
            $rows = $this->db->fetchAll(
                'SELECT DISTINCT p.code '
                . 'FROM user_roles ur '
                . 'JOIN role_permissions rp ON rp.role_id = ur.role_id '
                . 'JOIN permissions p ON p.id = rp.permission_id '
                . 'WHERE ur.user_id = :user_id ORDER BY p.code ASC',
                [':user_id' => $userId]
            );
        }

        return array_values(array_map(static fn (array $row): string => (string) $row['code'], $rows));
    }

    private function normalizePermissionCode(string $code): string
    {
        $code = strtolower(trim($code));
        if (preg_match('/^[a-z][a-z0-9_-]{1,63}\.[a-z][a-z0-9_.-]{0,95}$/', $code) !== 1) {
            throw new InvalidArgumentException('Invalid permission code');
        }
        return $code;
    }

    private function normalizeRoleCode(string $code): string
    {
        $code = strtolower(trim($code));
        if (preg_match('/^[a-z][a-z0-9_.-]{1,63}$/', $code) !== 1) {
            throw new InvalidArgumentException('Invalid role code');
        }
        return $code;
    }
}
