<?php

declare(strict_types=1);

namespace Core;

/** Предметная граница загрузки в личную папку, без доступа ядра к таблицам Files. */
interface FileAutomationSourceProvider
{
    public function automationFolders(DatabaseManager $db, int $actor, string $query, int $offset): array;

    public function assertUploadFolder(DatabaseManager $db, int $actor, string $folderUid): void;

    public function assertUploadedSource(DatabaseManager $db, int $actor, string $folderUid, string $fileUid, bool $lock = true): void;
}
