<?php

declare(strict_types=1);

namespace Core;

/** Предметная граница уведомления участника общей задачи. */
interface SharedTaskAutomationProvider
{
    public function automationSharedTasks(DatabaseManager $db, int $actor, string $query, int $offset): array;

    public function automationRecipients(DatabaseManager $db, int $actor, string $task, string $query, int $offset): array;

    /** Проверяет владельца доски, личность адресата и его текущий доступ. */
    public function assertBoardNotificationTarget(DatabaseManager $db, int $actor, string $uid, int $recipient, bool $lock = true): void;

    /** Публикует уведомление в транзакции операции; null — успех. */
    public function notifyBoardMember(DatabaseManager $db, int $actor, string $uid, int $recipient, string $commandId): ?string;
}
