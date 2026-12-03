<?php

declare(strict_types=1);

namespace App\Services;

use Core\BackgroundAccountRetention;
use Core\DatabaseManager;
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

    /** @return array{code:string,message:string}|null */
    public function workspaceDeactivationBlocker(int $userId): ?array
    {
        return (new BackgroundAccountRetention($this->db, dirname(__DIR__, 2) . '/modules'))
            ->interactiveBlocker('workspaces', $userId);
    }
}
