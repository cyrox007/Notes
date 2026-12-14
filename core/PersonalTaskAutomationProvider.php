<?php

declare(strict_types=1);

namespace Core;

/** Предметная граница личной задачи; использует соединение вызывающей транзакции. */
interface PersonalTaskAutomationProvider
{
    /** $lock=false — только проверка в неизменяемом снимке. */
    public function assertAutomationTarget(DatabaseManager $db, int $actor, string $uid, int $version, bool $lock = true): void;

    /** null — успех; target_unavailable или version_conflict — отказ без изменения задачи. */
    public function completeAutomationTarget(DatabaseManager $db, int $actor, string $uid, int $version, string $commandId): ?string;
}
