<?php

declare(strict_types=1);

namespace Core;

/** Предметная граница карточки ресурса на собственной визуальной доске. */
interface BoardAutomationSourceProvider
{
    public function automationBoards(DatabaseManager $db, int $actor, string $query, int $offset): array;

    public function automationCards(DatabaseManager $db, int $actor, string $board, int $offset): array;

    public function assertAutomationCard(DatabaseManager $db, int $actor, string $board, string $object,
        string $task, ?string $color = null, bool $lock = true, int $minimumVersion = 0): void;
}
