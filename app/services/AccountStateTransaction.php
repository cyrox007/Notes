<?php

declare(strict_types=1);

namespace App\Services;

use Core\BackgroundAccountRetention;
use Core\DatabaseManager;
use Core\ORM;
use DomainException;
use PDO;
use Throwable;

/** Общая граница назначения владения и интерактивного отключения аккаунта. */
final class AccountStateTransaction
{
    public function __construct(private readonly DatabaseManager $db) {}

    /** @param list<int> $userIds */
    public function run(array $userIds, callable $operation): mixed
    {
        $this->db->beginTransaction();
        try {
            $this->lockAccounts($userIds, true);
            $result = $operation();
            $this->db->endTransaction();
            return $result;
        } catch (Throwable $e) {
            $this->db->endTransaction(false);
            throw $e;
        }
    }

    /** @param list<int> $userIds */
    public function lockAccounts(array $userIds, bool $exclusive): void
    {
        sort($userIds, SORT_NUMERIC);
        foreach (array_unique($userIds) as $userId) {
            // До любых чтений, задающих snapshot, и до строк предметного модуля.
            if ($this->db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $this->db->execute('UPDATE users SET id=id WHERE id=:id', [':id' => $userId]);
            } else {
                // Shared не конфликтует с FK-проверками при изменении членства.
                $lock = $exclusive ? 'FOR UPDATE' : 'LOCK IN SHARE MODE';
                $this->db->fetchOne('SELECT id FROM users WHERE id=:id ' . $lock, [':id' => $userId]);
            }
        }
    }

    /** Блокирует и проверяет владельца перед записью данных в уже открытой транзакции. */
    public function lockActiveAccount(int $actor, ?string $requiredPermission = null): void
    {
        if ($requiredPermission !== null && $actor <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }
        $accounts = ORM::fromTable($this->db, 'users', 'u', 'u.is_active', 'u.account_status', 'u.anonymized_at')
            ->where('u.id', '=', $actor);
        if ($this->db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->lockAccounts([$actor], true);
            $owner = $accounts->firstRow();
        } else {
            $owner = $accounts->firstRowForUpdate();
        }
        if ($owner === null) {
            if ($requiredPermission !== null) {
                throw new DomainException('Недостаточно прав для операции', 403);
            }
            throw new DomainException('Владелец не найден', 404);
        }
        if ((int) $owner['is_active'] !== 1 || $owner['account_status'] !== 'active'
            || $owner['anonymized_at'] !== null) {
            throw new DomainException('Владелец неактивен', 403);
        }
        if ($requiredPermission !== null) {
            (new PermissionService($this->db))->lockGrantsForUser($actor, $requiredPermission);
        }
    }

    /** @return array{code:string,message:string}|null */
    public function workspaceDeactivationBlocker(int $userId): ?array
    {
        return (new BackgroundAccountRetention($this->db, dirname(__DIR__, 2) . '/modules'))
            ->interactiveBlocker('workspaces', $userId);
    }
}
