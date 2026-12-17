<?php

declare(strict_types=1);

namespace Core;

use RuntimeException;

require_once __DIR__ . '/UpdatePath.php';

/**
 * Формирует узкий мост для проверенной опубликованной r2. Не устанавливает
 * файлы, не исполняет PHP кандидата и не расширяет исходную область резервирования.
 */
final class Source12000CompositionBridge
{
    /** @param array<string,mixed> $plan @return array<string,string> */
    public static function build(string $preflight, string $prefix, array $plan): array
    {
        $constructor = '    public function __construct(string $releaseRoot)';
        $initialize = '        $this->manifest = new MigrationManifest($releaseRoot);';
        $pending = '        $pending = [];';
        $preflight = self::replaceOnce($preflight, $constructor,
            '    private string $compositionCandidateRoot;' . "\n\n" . $constructor);
        $preflight = self::replaceOnce($preflight, $initialize,
            '        $this->compositionCandidateRoot = $releaseRoot;' . "\n" . $initialize);
        $check = <<<'PHP'
        // Мост r2: только согласованный состав и действительный исходный журнал.
        $this->assertPreparedComposition($db, $baselineVersionCode, $ledgerPresent, $applied, $files);

PHP;
        $preflight = self::replaceOnce($preflight, $pending, $check . $pending);
        $method = <<<'PHP'

    /**
     * Проверка выполняется самим замороженным исполнителем перед переключением.
     * Подпись пакета и проверка его дерева остаются обязательными штатными шагами.
     */
    private function assertPreparedComposition(
        mysqli $db, ?int $version, bool $ledgerPresent, array $applied, array $files
    ): void {
        $plan = __COMPOSITION_PLAN__;
        if ($version !== 12000 || !$ledgerPresent || !$db instanceof \Core\PrefixMysqli
            || !$db->namespace->scoped || $this->ownership === null) {
            throw new RuntimeException('Мост r2 требует подтверждённый журнал и изолированное подключение.');
        }
        if ($this->ownership->moduleIds() !== $plan['target_modules']) {
            throw new RuntimeException('Список модулей кандидата отличается от подготовленного перехода r2.');
        }
        if ($this->ownership->tables() !== $plan['target_tables']) {
            throw new RuntimeException('Состав таблиц кандидата отличается от подготовленного перехода r2.');
        }
        if ($files !== $plan['target_migrations']) {
            throw new RuntimeException('Состав миграций кандидата отличается от подготовленного перехода r2.');
        }
        foreach ($plan['hashes'] as $relative => $hash) {
            $path = $this->compositionCandidateRoot . '/' . $relative;
            if (!is_file($path) || is_link($path) || !hash_equals($hash, (string) hash_file('sha256', $path))) {
                throw new RuntimeException('Файл кандидата отличается от подготовленного перехода r2: ' . $relative);
            }
        }
        $actual = array_keys($applied);
        $expected = $plan['source_migrations'];
        sort($actual, SORT_STRING);
        sort($expected, SORT_STRING);
        if ($actual !== $expected) {
            throw new RuntimeException('Мост r2 требует точный полный исходный журнал миграций.');
        }
        foreach ($plan['source_tables'] as $table) {
            if (!$db->physicalTableExists($db->namespace->name($table))) {
                throw new RuntimeException('Отсутствует исходная таблица: ' . $table);
            }
        }
        foreach (array_diff($plan['target_tables'], $plan['source_tables']) as $table) {
            if ($db->physicalTableExists($db->namespace->name($table))) {
                throw new RuntimeException('Добавление модуля затрагивает существующий объект БД: ' . $table);
            }
        }
    }

PHP;
        $method = str_replace('__COMPOSITION_PLAN__', var_export($plan, true), $method);
        $preflight = self::replaceOnce($preflight, '    /** @return list<string> */', $method . '    /** @return list<string> */');
        // Берём только точечный метод из проверенного 1.3, остальной класс r2
        // сохраняем побайтно. Это исключает незаметную замену поведения SQL.
        $physical = <<<'PHP'
    /** Проверяет физическое имя объекта без фильтра принадлежности DBPREFIX. */
    public function physicalTableExists(string $physical): bool
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/D', $physical) !== 1) {
            throw new \InvalidArgumentException('Некорректное физическое имя таблицы');
        }
        $stmt = parent::prepare('SELECT 1 FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? LIMIT 1');
        if (!$stmt instanceof \mysqli_stmt) {
            throw new \RuntimeException('Не удалось проверить физическое имя таблицы');
        }
        try {
            $stmt->bind_param('s', $physical);
            $stmt->execute();
            return $stmt->get_result()->num_rows !== 0;
        } finally {
            $stmt->close();
        }
    }

PHP;
        $anchor = '    public function query(string $query';
        $prefix = self::replaceOnce($prefix, $anchor, $physical . $anchor);
        return ['UpdateMigrationPreflight.php' => $preflight, 'PrefixMysqli.php' => $prefix];
    }

    private static function replaceOnce(string $source, string $anchor, string $replacement): string
    {
        if (substr_count($source, $anchor) !== 1) {
            throw new RuntimeException('Исходный контракт моста r2 не соответствует опубликованному файлу.');
        }
        return str_replace($anchor, $replacement, $source);
    }
}
