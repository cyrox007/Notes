<?php

declare(strict_types=1);

namespace Core;

use mysqli;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/ModuleManifest.php';
require_once __DIR__ . '/DatabaseOwnership.php';
require_once __DIR__ . '/MigrationManifest.php';
require_once __DIR__ . '/DatabasePrefix.php';
require_once __DIR__ . '/InstallerDatabaseService.php';

/**
 * Подготовка журнала чистой установки 1.2 до переключения файлов.
 * Не выполняет исторические миграции и не исправляет неизвестную схему.
 */
final class Source12000Preparation
{
    private const SOURCE_SHA = '7c5825a6f8b628196441b5c096495f5c48004d6b';

    private array $migrations;
    private array $schemas;
    private array $tables;
    private DatabasePrefix $namespace;

    public function __construct(private readonly string $source, private readonly string $target)
    {
        $pins = json_decode((string) file_get_contents($target . '/database/baselines/12000-r2.json'), true, 16, JSON_THROW_ON_ERROR);
        if (($pins['source_commit'] ?? null) !== self::SOURCE_SHA || !is_array($pins['git_blob_sha1'] ?? null)) {
            throw new RuntimeException('Не подтверждён эталон опубликованной 1.2.');
        }

        $sourceManifest = new MigrationManifest($source);
        $targetManifest = new MigrationManifest($target);
        $sourceOwnership = DatabaseOwnership::fromPackageRoot($source);
        $targetOwnership = DatabaseOwnership::fromPackageRoot($target);
        $canonical = $sourceManifest->names();
        $targetNames = $targetManifest->names();
        if (count($canonical) !== 71 || $canonical !== array_slice($targetNames, 0, count($canonical))) {
            throw new RuntimeException('Изменён исторический порядок миграций 1.2.');
        }

        $selected = $sourceOwnership->migrationNamesInCanonicalOrder($canonical);
        $targetHistorical = array_values(array_intersect($targetOwnership->migrationNamesInCanonicalOrder($targetNames), $canonical));
        if ($selected !== $targetHistorical || $sourceOwnership->moduleIds() !== $targetOwnership->moduleIds()) {
            throw new RuntimeException('Состав исходных и целевых модулей различается; требуется отдельный переход.');
        }

        $this->schemas = $sourceOwnership->schemaFiles();
        $paths = ['core/Version.php', 'database/migrations/manifest.json', ...$this->schemas];
        foreach ($canonical as $name) {
            $paths[] = 'database/migrations/' . $name;
        }
        foreach ($sourceOwnership->moduleIds() as $id) {
            $paths[] = 'modules/' . $id . '/module.json';
        }
        foreach ($paths as $path) {
            self::assertPinnedFile($source, $path, $pins['git_blob_sha1'][$path] ?? '');
            if (str_starts_with($path, 'database/migrations/') && $path !== 'database/migrations/manifest.json') {
                self::assertPinnedFile($target, $path, $pins['git_blob_sha1'][$path] ?? '');
            }
        }

        $this->migrations = [];
        foreach ($selected as $name) {
            $this->migrations[$name] = hash('sha256', $targetManifest->readMigration($name));
        }
        $this->namespace = new DatabasePrefix();
        $this->tables = array_map(fn (string $table): string => $this->namespace->name($table), $sourceOwnership->tables());
        sort($this->tables, SORT_STRING);
    }

    private static function assertPinnedFile(string $root, string $path, string $expected): void
    {
        $real = realpath($root . '/' . $path);
        $base = realpath($root);
        if (!is_string($real) || !is_string($base) || is_link($root . '/' . $path)
            || str_replace('\\', '/', $real) !== str_replace('\\', '/', $base . '/' . $path)
            || preg_match('/^[a-f0-9]{40}$/D', $expected) !== 1) {
            throw new RuntimeException('Не подтверждён опубликованный файл: ' . $path);
        }
        $bytes = file_get_contents($real);
        if (!is_string($bytes)) {
            throw new RuntimeException('Не удалось прочитать опубликованный файл: ' . $path);
        }
        $lf = str_replace("\r\n", "\n", $bytes);
        foreach ([$bytes, $lf, str_replace("\n", "\r\n", $lf)] as $variant) {
            if (hash_equals($expected, sha1('blob ' . strlen($variant) . "\0" . $variant))) {
                return;
            }
        }
        throw new RuntimeException('Изменён опубликованный файл: ' . $path);
    }

    /** @return list<string> */
    public function schemaPaths(): array
    {
        return array_map(fn (string $path): string => $this->source . '/' . $path, $this->schemas);
    }

    private function quoted(string $name): string
    {
        if (preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $name) !== 1) {
            throw new RuntimeException('Некорректный SQL-идентификатор.');
        }
        return chr(96) . $name . chr(96);
    }

    private function scoped(string $name): bool
    {
        return $this->namespace->prefix === '' || str_starts_with($name, $this->namespace->prefix);
    }

    private function schema(mysqli $db): array
    {
        $ledger = $this->namespace->name('schema_migrations');
        $definitions = [];
        $result = $db->query('SHOW FULL TABLES');
        while ($row = $result->fetch_row()) {
            [$name, $type] = $row;
            if (!$this->scoped($name) || $name === $ledger) {
                continue;
            }
            if ($type !== 'BASE TABLE' || !in_array($name, $this->tables, true)) {
                throw new RuntimeException('Обнаружен неожиданный объект исходной схемы: ' . $name);
            }
            $definition = $db->query('SHOW CREATE TABLE ' . $this->quoted($name))->fetch_row()[1];
            // Счётчик уже созданных записей не является изменением схемы.
            $definitions[$name] = preg_replace('/ AUTO_INCREMENT=\d+(?=[ \n]|$)/', '', $definition);
        }
        ksort($definitions, SORT_STRING);
        if (array_keys($definitions) !== $this->tables) {
            throw new RuntimeException('Исходная схема неполна: отсутствуют таблицы опубликованного состава.');
        }

        $triggers = [];
        $result = $db->query('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_ORDER, ACTION_TIMING, ACTION_STATEMENT, SQL_MODE, DEFINER, CHARACTER_SET_CLIENT, COLLATION_CONNECTION, DATABASE_COLLATION FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY TRIGGER_NAME');
        while ($row = $result->fetch_assoc()) {
            if ($this->scoped($row['TRIGGER_NAME']) || in_array($row['EVENT_OBJECT_TABLE'], [...$this->tables, $ledger], true)) {
                // MySQL может убрать внешний разделитель после повторного CREATE.
                $row['ACTION_STATEMENT'] = preg_replace('/;\s*$/D', '', rtrim($row['ACTION_STATEMENT']));
                $triggers[$row['TRIGGER_NAME']] = $row;
            }
        }
        foreach (['ROUTINES' => ['ROUTINE_SCHEMA', 'ROUTINE_NAME'], 'EVENTS' => ['EVENT_SCHEMA', 'EVENT_NAME']] as $catalog => [$schemaColumn, $nameColumn]) {
            $result = $db->query("SELECT {$nameColumn} FROM information_schema.{$catalog} WHERE {$schemaColumn}=DATABASE()");
            while ($row = $result->fetch_row()) {
                if ($this->scoped($row[0])) {
                    throw new RuntimeException('Непроверенный SQL-объект: ' . $row[0]);
                }
            }
        }
        return ['tables' => $definitions, 'triggers' => $triggers];
    }

    /** @return array{state:string,tables:int,migrations:int,schema_sha256:string} */
    public function inspect(mysqli $live, mysqli $reference): array
    {
        $actual = $this->schema($live);
        $expected = $this->schema($reference);
        if ($actual !== $expected) {
            $different = [];
            foreach ($expected['tables'] as $name => $definition) {
                if ($actual['tables'][$name] !== $definition) {
                    $different[] = $name;
                }
            }
            if ($actual['triggers'] !== $expected['triggers']) {
                $different[] = 'триггеры';
            }
            throw new RuntimeException('Схема отличается от опубликованного эталона: ' . implode(', ', $different));
        }

        $state = $this->ledgerState($live);
        return ['state' => $state, 'tables' => count($this->tables), 'migrations' => count($this->migrations),
            'schema_sha256' => hash('sha256', serialize($expected))];
    }

    private function ledgerState(mysqli $db): string
    {
        $name = $this->namespace->name('schema_migrations');
        $stmt = $db->prepare('SELECT TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        if (!is_array($row)) {
            return 'absent';
        }
        if ($row[0] !== 'BASE TABLE') {
            throw new RuntimeException('Журнал миграций не является таблицей.');
        }
        $actual = [];
        $manifest = new MigrationManifest($this->target);
        $result = $db->query('SELECT migration,checksum,applied_at FROM ' . $this->quoted($name) . ' ORDER BY id LIMIT 72');
        while ($record = $result->fetch_assoc()) {
            $migration = $record['migration'];
            if (isset($actual[$migration]) || !isset($this->migrations[$migration])
                || !MigrationManifest::matchesChecksum($manifest->readMigration($migration), $record['checksum'])) {
                throw new RuntimeException('Журнал содержит неизвестную, повторную или изменённую миграцию.');
            }
            $actual[$migration] = true;
        }
        if (count($actual) !== count($this->migrations)) {
            throw new RuntimeException('Существующий журнал неполон; автоматическое дополнение запрещено.');
        }
        return 'complete';
    }

    /**
     * Вызывается только после операторского подтверждения чистой установки,
     * проверенной копии и остановки всех процессов приложения.
     * Пустая таблица при аварии DDL намеренно блокирует повтор.
     */
    public function prepare(mysqli $live, mysqli $reference): array
    {
        $before = $this->inspect($live, $reference);
        if ($before['state'] === 'complete') {
            return $before;
        }
        $table = $this->quoted($this->namespace->name('schema_migrations'));
        $live->query("CREATE TABLE {$table} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            migration VARCHAR(190) NOT NULL,
            checksum CHAR(64) NOT NULL,
            applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_schema_migrations_name (migration)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $live->begin_transaction();
        try {
            $stmt = $live->prepare("INSERT INTO {$table} (migration,checksum) VALUES (?,?)");
            foreach ($this->migrations as $name => $checksum) {
                $stmt->bind_param('ss', $name, $checksum);
                $stmt->execute();
            }
            $stmt->close();
            $live->commit();
        } catch (Throwable $error) {
            $live->rollback();
            throw $error;
        }

        return $this->inspect($live, $reference);
    }
}
