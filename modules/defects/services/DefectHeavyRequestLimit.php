<?php

declare(strict_types=1);

namespace Modules\Defects\Services;

use Core\DatabaseManager;
use DomainException;
use PDO;
use RuntimeException;

/** Nonblocking admission for synchronous reports and reference imports. */
final class DefectHeavyRequestLimit
{
    private const SLOT_COUNT = 4;

    public function __construct(private readonly DatabaseManager $db)
    {
    }

    /** @param callable():array<string,mixed> $action */
    public function run(int $userId, callable $action): array
    {
        $pdo = $this->db->getPdo();
        $namespace = 'notes:defects:' . substr(hash('sha256', (string) getenv('DBNAME') . "\0" . (string) getenv('DBPREFIX')), 0, 20);
        $actor = $namespace . ':user:' . $userId;
        if (!$this->acquire($pdo, $actor)) {
            throw new DomainException('Операция уже выполняется. Повторите запрос позже.', 429);
        }
        try {
            for ($slot = 0; $slot < self::SLOT_COUNT; ++$slot) {
                $name = $namespace . ':slot:' . $slot;
                if (!$this->acquire($pdo, $name)) {
                    continue;
                }
                try {
                    return $action();
                } finally {
                    $this->release($pdo, $name);
                }
            }
            throw new DomainException('Сервис занят. Повторите запрос позже.', 429);
        } finally {
            $this->release($pdo, $actor);
        }
    }

    private function acquire(PDO $pdo, string $name): bool
    {
        $statement = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $statement->execute([$name]);
        $result = $statement->fetchColumn();
        if ($result === null || $result === false) {
            throw new RuntimeException('MySQL did not return an admission result');
        }
        return (int) $result === 1;
    }

    private function release(PDO $pdo, string $name): void
    {
        $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute([$name]);
    }
}
