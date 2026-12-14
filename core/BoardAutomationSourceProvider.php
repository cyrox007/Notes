<?php

declare(strict_types=1);

namespace Core;

/** Предметная граница карточки ресурса на собственной визуальной доске. */
interface BoardAutomationSourceProvider
{
    public function assertAutomationCard(DatabaseManager $db, int $actor, string $board, string $object,
        string $task, ?string $color = null, bool $lock = true, int $minimumVersion = 0): void;
}
