<?php

declare(strict_types=1);

namespace Core;

use mysqli;
use RuntimeException;

require_once __DIR__ . '/ModuleManifest.php';
require_once __DIR__ . '/DatabaseOwnership.php';
require_once __DIR__ . '/PrefixMysqli.php';

/**
 * Проверка изменения состава до переключения рабочих файлов.
 * Удаление модуля не является обновлением: его данные требуют отдельного
 * жизненного цикла. Допускается только расширение подтверждённого состава.
 */
final class UpdateModuleComposition
{
    /**
     * @param list<string> $sourceMigrations
     * @param list<string> $targetMigrations
     * @param array<string,mixed> $applied
     * @return array{added:list<string>,new_tables:list<string>,new_migrations:list<string>}
     */
    public static function check(
        mysqli $db,
        DatabaseOwnership $source,
        DatabaseOwnership $target,
        array $sourceMigrations,
        array $targetMigrations,
        array $applied,
        bool $ledgerPresent
    ): array {
        $removed = array_values(array_diff($source->moduleIds(), $target->moduleIds()));
        if ($removed !== []) {
            throw new RuntimeException('Обновление не может удалять установленные модули: ' . implode(', ', $removed));
        }
        $added = array_values(array_diff($target->moduleIds(), $source->moduleIds()));
        if ($added === []) {
            return ['added' => [], 'new_tables' => [], 'new_migrations' => []];
        }

        $sourceTables = $source->tables();
        $targetTables = $target->tables();
        if (array_diff($sourceTables, $targetTables) !== []
            || array_diff($sourceMigrations, $targetMigrations) !== []) {
            throw new RuntimeException('Расширение состава не сохраняет исходный контракт БД.');
        }
        if (!$ledgerPresent || array_diff($sourceMigrations, array_keys($applied)) !== []) {
            throw new RuntimeException('Расширение состава требует полного журнала исходного пакета.');
        }
        $newTables = array_values(array_diff($targetTables, $sourceTables));
        $newMigrations = array_values(array_diff($targetMigrations, $sourceMigrations));
        if (array_intersect($newMigrations, array_keys($applied)) !== []) {
            throw new RuntimeException('Обнаружена прежняя история нового модуля; требуется отдельное восстановление.');
        }
        if ($newTables !== [] && $newMigrations === []) {
            throw new RuntimeException('Добавленные таблицы не имеют новых миграций.');
        }
        // Прямой запрос метаданных обязателен: фильтр DBPREFIX исходного
        // исполнителя может скрывать таблицу, которую новый модуль захватит.
        $namespace = $db instanceof PrefixMysqli ? $db->namespace : new DatabasePrefix();
        foreach ($sourceTables as $table) {
            $physical = $namespace->name($table);
            if (!self::physicalTableExists($db, $physical)) {
                throw new RuntimeException('Расширение состава требует полного исходного набора таблиц: ' . $physical);
            }
        }
        foreach ($newTables as $table) {
            $physical = $namespace->name($table);
            if (self::physicalTableExists($db, $physical)) {
                throw new RuntimeException('Добавление модуля затрагивает существующий объект БД: ' . $physical);
            }
        }

        return ['added' => $added, 'new_tables' => $newTables, 'new_migrations' => $newMigrations];
    }

    private static function physicalTableExists(mysqli $db, string $physical): bool
    {
        if ($db instanceof PrefixMysqli) {
            return $db->physicalTableExists($physical);
        }
        $stmt = $db->prepare('SELECT 1 FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? LIMIT 1');
        if (!$stmt instanceof \mysqli_stmt) {
            throw new RuntimeException('Не удалось проверить физическое имя таблицы');
        }
        try {
            $stmt->bind_param('s', $physical);
            $stmt->execute();
            return $stmt->get_result()->num_rows !== 0;
        } finally {
            $stmt->close();
        }
    }

}
