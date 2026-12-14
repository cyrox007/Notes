<?php

declare(strict_types=1);

namespace Core;

/** Проверка личного источника Calendar при явной настройке сценария. */
interface CalendarAutomationSourceProvider
{
    public function assertAutomationSource(DatabaseManager $db, int $actor, string $uid): void;
}
