<?php

declare(strict_types=1);

namespace Core;

/** Предметная граница личной задачи; использует соединение вызывающей транзакции. */
interface PersonalTaskAutomationProvider
{
    public function assertAutomationTarget(DatabaseManager $db, int $actor, string $uid, int $version): void;

    /** false — цель или версия больше недоступна, без изменения задачи. */
    public function completeAutomationTarget(DatabaseManager $db, int $actor, string $uid, int $version, string $commandId): bool;
}
