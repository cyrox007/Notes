<?php

declare(strict_types=1);

namespace Core;

/** Предметная граница личной задачи; использует соединение вызывающей транзакции. */
interface PersonalTaskAutomationProvider
{
    public function automationTasks(DatabaseManager $db, int $actor, string $query, int $offset, ?string $uid = null): array;

    /** $lock=false — только проверка в неизменяемом снимке. */
    public function assertAutomationTarget(DatabaseManager $db, int $actor, string $uid, int $version, bool $lock = true): void;

    /** Проверка личного источника будущего завершения при настройке правила. */
    public function assertCompletionSource(DatabaseManager $db, int $actor, string $uid): void;

    /** Проверяет право и квоту в транзакции или неизменяемом снимке. */
    public function canCreateAutomationTask(DatabaseManager $db, int $actor): bool;

    /** Создание по явному шаблону в общей транзакции; null — успех. */
    public function createAutomationTask(DatabaseManager $db, int $actor, array $template, string $commandId): ?string;

    /** null — успех; target_unavailable или version_conflict — отказ без изменения задачи. */
    public function completeAutomationTarget(DatabaseManager $db, int $actor, string $uid, int $version, string $commandId): ?string;
}
