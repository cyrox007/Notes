<?php

declare(strict_types=1);

use Core\DatabaseOwnership;
use Core\MigrationManifest;
use Core\PrefixMysqli;
use Core\UpdateBackupManager;
use Core\UpdateDatabaseMigrator;
use Core\UpdateDatabaseRestorer;
use Core\UpdateMigrationPreflight;
use Core\UpdatePath;

$root = dirname(__DIR__, 2);
require_once $root . '/core/PrefixMysqli.php';
require_once $root . '/core/UpdateMigrationPreflight.php';
require_once $root . '/core/UpdateDatabaseMigrator.php';
require_once $root . '/core/UpdateBackupManager.php';
require_once $root . '/core/UpdateDatabaseRestorer.php';
require_once $root . '/core/UpdatePath.php';

function compositionAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function compositionReject(callable $call, string $expected): void
{
    try {
        $call();
    } catch (RuntimeException $error) {
        compositionAssert(str_contains($error->getMessage(), $expected), 'Неожиданная причина отказа: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Не получен обязательный отказ: ' . $expected);
}

function compositionSnapshot(mysqli $db): array
{
    $snapshot = [];
    $tables = $db->query("SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME");
    while ($row = $tables->fetch_row()) {
        $table = $row[0];
        compositionAssert(preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/D', $table) === 1, 'Неизвестное имя таблицы');
        $rows = [];
        $result = $db->query('SELECT * FROM ' . chr(96) . $table . chr(96));
        while ($record = $result->fetch_assoc()) {
            $rows[] = serialize($record);
        }
        sort($rows, SORT_STRING);
        $stmt = $db->prepare('SELECT COLUMN_NAME,ORDINAL_POSITION,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,CHARACTER_SET_NAME,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
        $stmt->bind_param('s', $table);
        $stmt->execute();
        $columns = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $snapshot[$table] = hash('sha256', serialize([$columns, $rows]));
    }
    ksort($snapshot, SORT_STRING);
    return $snapshot;
}

function compositionCopy(string $source, string $target, string $relative): void
{
    $dest = $target . '/' . $relative;
    if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0700, true)) {
        throw new RuntimeException('Не удалось создать каталог кандидата');
    }
    compositionAssert(copy($source . '/' . $relative, $dest), 'Не удалось подготовить файл ' . $relative);
}

compositionAssert(getenv('CI') === 'true'
    && getenv('DBHOST') === '127.0.0.1'
    && getenv('DBNAME') === 'workspace_upgrade_13_test'
    && in_array(getenv('DBPREFIX'), ['', 'nt13_'], true),
    'Испытание разрешено только на одноразовой БД CI');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$connect = static function (bool $scoped): mysqli {
    $host = (string) getenv('DBHOST');
    $user = (string) getenv('DBUSER');
    $password = (string) getenv('DBPASS');
    $database = (string) getenv('DBNAME');
    $port = (int) getenv('DBPORT');
    $db = $scoped ? new PrefixMysqli($host, $user, $password, $database, $port)
        : new mysqli($host, $user, $password, $database, $port);
    $db->set_charset('utf8mb4');
    return $db;
};
$db = $connect(true);
$raw = $connect(false);
$source = DatabaseOwnership::fromPackageRoot($root);
$manifest = new MigrationManifest($root);
$names = $manifest->names();
$selected = $source->migrationNamesInCanonicalOrder($names);
$initial = compositionSnapshot($raw);
$logical = 'composition_probe_items';
$physical = $db->namespace->name($logical);
$ledger = $db->namespace->name('schema_migrations');
compositionAssert(isset($initial[$ledger]) && !isset($initial[$physical]), 'Стенд не подготовлен или имя испытания занято');
$temp = sys_get_temp_dir() . '/notes-composition-13-' . bin2hex(random_bytes(8));
compositionAssert(mkdir($temp, 0700), 'Не удалось создать изолированный каталог испытания');
$candidate = $temp . '/candidate';
try {
    compositionAssert(mkdir($candidate, 0700), 'Не удалось создать кандидат');
    compositionCopy($root, $candidate, 'core/Version.php');
    foreach ($source->moduleIds() as $id) {
        compositionCopy($root, $candidate, 'modules/' . $id . '/module.json');
    }
    foreach ($names as $name) {
        compositionCopy($root, $candidate, 'database/migrations/' . $name);
    }
    foreach ($source->schemaFiles() as $schema) {
        compositionCopy($root, $candidate, $schema);
    }

    $module = 'composition-probe';
    $migration = '20261130_composition_probe.sql';
    $schema = 'database/composition_probe_schema.sql';
    $sql = 'CREATE TABLE composition_probe_items (id INT NOT NULL PRIMARY KEY, label VARCHAR(100) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;' . PHP_EOL;
    $moduleRoot = $candidate . '/modules/' . $module;
    compositionAssert(mkdir($moduleRoot, 0700), 'Не удалось создать тестовый модуль');
    $metadata = [
        'schema' => 1, 'id' => $module, 'name' => 'Стендовый модуль',
        'version' => '1.0.0', 'core' => ['min' => '1.3.0-alpha.1', 'max_exclusive' => '2.0.0'],
        'dependencies' => [], 'capabilities' => ['workspace.composition-probe'],
        'package' => ['bundled' => true, 'default_enabled' => false, 'required' => false],
        'license' => ['feature' => null],
        'runtime' => ['mode' => 'isolated', 'entrypoint' => 'runtime.php'],
        'storage_namespaces' => [],
        'database' => ['tables' => [$logical], 'schemas' => [$schema],
            'migrations' => ['database/migrations/' . $migration]],
        'background' => ['account_purge_guard' => 'none', 'retention_cleanup' => 'none'],
    ];
    compositionAssert(file_put_contents($moduleRoot . '/module.json', json_encode($metadata, JSON_THROW_ON_ERROR)) !== false, 'Не создано описание модуля');
    compositionAssert(file_put_contents($candidate . '/' . $schema, $sql) !== false, 'Не создана схема модуля');
    compositionAssert(file_put_contents($candidate . '/database/migrations/' . $migration, $sql) !== false, 'Не создана миграция модуля');
    $targetManifest = ['schema' => 1, 'product' => 'workspace-organizer', 'migrations' => [...$names, $migration]];
    compositionAssert(file_put_contents($candidate . '/database/migrations/manifest.json', json_encode($targetManifest, JSON_THROW_ON_ERROR)) !== false, 'Не создан реестр кандидата');

    $preflight = static fn (): array => (new UpdateMigrationPreflight($candidate, $root))->check($db, 12000);

    // Удаление исходного модуля запрещено до любых изменений БД.
    $removed = $candidate . '/modules/notes';
    compositionAssert(rename($removed, $temp . '/removed-notes'), 'Не удалось подготовить отрицательный сценарий');
    try {
        compositionReject($preflight, 'Обновление не может удалять установленные модули');
    } finally {
        compositionAssert(rename($temp . '/removed-notes', $removed), 'Не удалось восстановить состав кандидата');
    }
    compositionAssert(compositionSnapshot($raw) === $initial, 'Отказ удаления изменил БД');

    // Прямое имя с текущим префиксом ещё не принадлежит исходному модулю.
    // Проверяем, что обновлятор не присваивает чужой существующий объект.
    $quoted = chr(96) . $physical . chr(96);
    $raw->query('CREATE TABLE ' . $quoted . ' (id INT PRIMARY KEY) ENGINE=InnoDB');
    try {
        $raw->query('INSERT INTO ' . $quoted . ' VALUES (42)');
        $collision = compositionSnapshot($raw);
        compositionReject($preflight, 'Добавление модуля затрагивает существующий объект БД');
        compositionAssert(compositionSnapshot($raw) === $collision, 'Отказ изменил чужую таблицу');
    } finally {
        $raw->query('DROP TABLE ' . $quoted);
    }
    compositionAssert(compositionSnapshot($raw) === $initial, 'Изменено исходное состояние после отрицательного сценария');

    $db->begin_transaction();
    try {
        $first = $selected[0];
        $stmt = $db->prepare('DELETE FROM schema_migrations WHERE migration=?');
        $stmt->bind_param('s', $first);
        $stmt->execute();
        $stmt->close();
        compositionReject($preflight, 'Расширение состава требует полного журнала исходного пакета');
    } finally {
        $db->rollback();
    }
    compositionAssert(compositionSnapshot($raw) === $initial, 'Не сохранён исходный журнал после отказа');

    $checked = $preflight();
    compositionAssert($checked['pending'] === 1 && $checked['module_composition'] === [
        'added' => [$module], 'new_tables' => [$logical], 'new_migrations' => [$migration],
    ], 'Предварительная проверка не выделила одну новую миграцию');
    compositionAssert(compositionSnapshot($raw) === $initial, 'Предварительная проверка изменила исходную БД');

    $manager = new UpdateBackupManager($temp . '/backups', $root);
    $backup = $manager->create('composition-probe-13', $db);
    $verified = $manager->verify($backup['backup_dir'], 'composition-probe-13');
    $backupTables = array_column($verified['database']['table_metadata'], 'name');
    $expectedTables = array_map(fn (string $table): string => $db->namespace->name($table), [...$source->tables(), 'schema_migrations']);
    sort($backupTables, SORT_STRING);
    sort($expectedTables, SORT_STRING);
    compositionAssert($backupTables === $expectedTables, 'Резервная точка не соответствует исходному составу');

    // Реальное применение новых SQL средствами мигратора 1.3.
    $migrator = new UpdateDatabaseMigrator($candidate);
    $applied = $migrator->run(false, 12000);
    compositionAssert($applied['applied'] === 1 && $applied['pending'] === 0, 'Не применена ровно одна миграция');
    $after = compositionSnapshot($raw);
    compositionAssert(isset($after[$physical]), 'Не создана физическая таблица нового модуля');
    $beforeData = $initial;
    $afterData = $after;
    unset($beforeData[$ledger], $afterData[$ledger], $afterData[$physical]);
    compositionAssert($beforeData === $afterData, 'Миграция изменила существующие данные или структуру столбцов');
    $repeat = $migrator->run(false, 12000);
    compositionAssert($repeat['applied'] === 0 && compositionSnapshot($raw) === $after, 'Повтор миграции изменил БД');
    $raw->query('INSERT INTO ' . $quoted . " VALUES (1, 'Контроль отката')");

    // Откат знает о новых таблицах только из проверенного кандидата.
    $db->namespace->includeTargetIdentifiers($checked['database_tables'], $checked['database_routines']);
    (new UpdateDatabaseRestorer())->restore($db, $verified['backup_dir'], $verified['database']);
    compositionAssert(compositionSnapshot($raw) === $initial, 'Откат не восстановил исходный набор и содержимое таблиц');
    echo 'Подтверждены отказ удаления, конфликт имени, неполный журнал, добавление, повтор и откат таблицы нового модуля.' . PHP_EOL;
} finally {
    $db->close();
    $raw->close();
    UpdatePath::removeTree($temp);
}
