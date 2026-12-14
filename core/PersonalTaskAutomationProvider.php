<?php

declare(strict_types=1);

namespace Core;

/** Предметная граница личной задачи; использует соединение вызывающей транзакции. */
interface PersonalTaskAutomationProvider
{
    public function assertAutomationTarget(DatabaseManager $db, int $actor, string $uid, int $version): void;

    /** null — успех; target_unavailable или version_conflict — отказ без изменения задачи. */
    public function completeAutomationTarget(DatabaseManager $db, int $actor, string $uid, int $version, string $commandId): ?string;
}
