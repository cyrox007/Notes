<?php

declare(strict_types=1);

use Core\DatabaseOwnership;
use Core\InstallerDatabaseService;
use Core\MigrationManifest;
use Core\PrefixMysqli;
use Core\UpdateDatabaseMigrator;
use Core\UpdateMigrationPreflight;
use Core\UpdateMigrationPostcheck;

function checkUpgrade(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectBlocked(callable $call, string $message): void
{
    try {
        $call();
    } catch (RuntimeException $error) {
        checkUpgrade(str_contains($error->getMessage(), 'неполный журнал исторических миграций'), $message . ': ' . $error->getMessage());
        return;
    }
    throw new RuntimeException($message . ': опасный запуск разрешён');
}

function runCli(string $root, bool $statusOnly): array
{
    $command = [PHP_BINARY, $root . '/bin/migrate.php', '--baseline-version-code=12000'];
    if ($statusOnly) {
        $command[] = '--status';
    }
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    checkUpgrade(is_resource($process), 'Не удалось запустить CLI миграций');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return [proc_close($process), $output . $error];
}

function runPreparation(string $root, string $source, string $reference, bool $apply, array $extra = []): array
{
    $command = [PHP_BINARY, $root . '/bin/prepare-upgrade-12000.php',
        '--source-root=' . $source, '--source-db=' . getenv('DBNAME'),
        '--source-prefix=' . (getenv('DBPREFIX') ?: 'none'), '--reference-db=' . $reference];
    if ($apply) {
        $backup = (string) getenv('UPGRADE_BACKUP_FILE');
        $command = [...$command, '--apply', '--confirm-fresh-install', '--confirm-offline',
            '--confirm-restore-tested', '--backup-file=' . $backup, '--backup-sha256=' . hash_file('sha256', $backup)];
    }
    $process = proc_open([...$command, ...$extra], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    checkUpgrade(is_resource($process), 'Не удалось запустить подготовку журнала');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}

/** Снимок маленькой одноразовой базы: структура и все строки, без вывода содержимого. */
function snapshotDatabase(mysqli $raw): array
{
    $snapshot = [];
    $tables = $raw->query('SHOW TABLES');
    while ($row = $tables->fetch_row()) {
        $name = $row[0];
        checkUpgrade(preg_match('/^[a-zA-Z0-9_]+$/D', $name) === 1, 'Неожиданное имя таблицы');
        $definition = $raw->query('SHOW CREATE TABLE ' . chr(96) . $name . chr(96))->fetch_row()[1];
        // MySQL может вывести тот же COLLATE с явным CHARACTER SET после
        // повторного CREATE. Проверяем реальные метаданные каждого столбца,
        // а из DDL убираем только эту избыточную запись.
        $stmt = $raw->prepare('SELECT COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME, GENERATION_EXPRESSION, COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $columns = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $ddl = explode("\n", $definition);
        foreach ($columns as $column) {
            if ($column['CHARACTER_SET_NAME'] === null || $column['COLLATION_NAME'] === null) {
                continue;
            }
            $start = '  ' . chr(96) . $column['COLUMN_NAME'] . chr(96) . ' ';
            $pattern = '/ CHARACTER SET ' . preg_quote($column['CHARACTER_SET_NAME'], '/')
                . '(?= COLLATE ' . preg_quote($column['COLLATION_NAME'], '/') . '(?:[ ,]|$))/';
            foreach ($ddl as &$line) {
                if (str_starts_with($line, $start)) {
                    $line = preg_replace($pattern, '', $line, 1);
                    break;
                }
            }
            unset($line);
        }
        $definition = implode("\n", $ddl);
        $result = $raw->query('SELECT * FROM ' . chr(96) . $name . chr(96));
        $rows = [];
        while ($record = $result->fetch_assoc()) {
            $rows[] = serialize($record);
        }
        sort($rows, SORT_STRING);
        $snapshot[$name] = ['schema' => hash('sha256', serialize([$definition, $columns])), 'rows' => hash('sha256', serialize($rows))];
    }
    ksort($snapshot);
    return $snapshot;
}

$root = dirname(__DIR__, 2);
$source = realpath((string) getenv('UPGRADE_SOURCE_ROOT'));
$phase = $argv[1] ?? '';
$dbName = (string) getenv('DBNAME');
$host = (string) getenv('DBHOST');
$prefix = (string) getenv('DBPREFIX');
$storage = (string) getenv('UPGRADE_TEST_STORAGE');
checkUpgrade(PHP_VERSION_ID >= 80400 && getenv('CI') === 'true', 'Испытание разрешено только в CI на PHP 8.4+');
checkUpgrade($dbName === 'workspace_upgrade_13_test' && $host === '127.0.0.1', 'Требуется отдельная одноразовая локальная БД');
checkUpgrade(in_array($prefix, ['', 'nt13_'], true), 'Неизвестный тестовый DBPREFIX');
checkUpgrade(is_string($source) && $source !== $root && in_array($phase, ['prepare', 'backup', 'restore', 'verify-source', 'verify'], true), 'Не задан опубликованный источник или режим');
checkUpgrade($storage !== '' && is_dir(dirname($storage)) && !is_link($storage), 'Не задан отдельный каталог испытания');

$runtime = in_array($phase, ['restore', 'verify-source', 'verify'], true) ? $root : $source;
require_once $runtime . '/core/ModuleManifest.php';
require_once $runtime . '/core/DatabaseOwnership.php';
require_once $runtime . '/core/InstallerDatabaseService.php';
require_once $runtime . '/core/MigrationManifest.php';
require_once $runtime . '/core/UpdateDatabaseMigrator.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$user = (string) getenv('DBUSER');
$password = (string) getenv('DBPASS');
$port = (int) getenv('DBPORT');
$raw = new mysqli($host, $user, $password, $dbName, $port);
$raw->set_charset('utf8mb4');

$sourceOwnership = DatabaseOwnership::fromPackageRoot($source);
$sourceManifest = new MigrationManifest($source);
$names = $sourceManifest->names();
$sourceSelected = $sourceOwnership->migrationNamesInCanonicalOrder($names);
$expectedModules = getenv('UPGRADE_COMPOSITION') === 'without-defects' ? 8 : 9;
checkUpgrade(count($names) === 71 && count($sourceOwnership->moduleIds()) === $expectedModules, 'Неверная исходная схема r2');

if ($phase === 'prepare') {
    checkUpgrade($raw->query('SHOW TABLES')->num_rows === 0, 'Тестовая БД должна быть пустой');
    if ($prefix !== '') {
        $raw->query('CREATE TABLE users (id INT PRIMARY KEY, marker VARCHAR(40) NOT NULL)');
        $raw->query("INSERT INTO users VALUES (1, 'Чужая таблица')");
    }
    $schemas = array_map(static fn (string $file): string => $source . '/' . $file, $sourceOwnership->schemaFiles());
    (new InstallerDatabaseService())->importSchemas($host, $port, $dbName, $user, $password, $schemas);
    $db = new PrefixMysqli($host, $user, $password, $dbName, $port);
    $db->set_charset('utf8mb4');
    $db->query("INSERT INTO users (uid,username,email,password_hash,firstname,lastname) VALUES ('00000000-0000-4000-8000-000000001300','upgrade_13','upgrade13@example.test','fixture','Проверка','Сохранено')");
    $id = (int) $db->insert_id;
    $db->query("INSERT INTO notes (uid,user_id,notename,content,is_encrypted) VALUES ('upgrade13-note',{$id},'Заметка','Контрольные данные',0)");
    $db->query("INSERT INTO tasks (uid,user_id,title,description) VALUES ('00000000000000000000000000001300',{$id},'Задача','Сохранено')");
    $db->query("INSERT INTO user_files (uid,user_id,name,type,mime_type,size,path,extension) VALUES ('upgrade13-file',{$id},'probe.txt','file','text/plain',9,'file_manager/probe.txt','txt')");
    $db->query("INSERT INTO calendar_events (uid,owner_user_id,title,starts_at_utc) VALUES ('00000000-0000-4000-8000-000000001301',{$id},'Событие','2026-11-30 10:00:00')");
    $db->query("INSERT INTO dialogs (uid,type,name,created_by) VALUES ('00000000-0000-4000-8000-000000001302','saved','Диалог',{$id})");
    $dialog = (int) $db->insert_id;
    $db->query("INSERT INTO user_to_dialogs (dialog_id,user_id,role) VALUES ({$dialog},{$id},'owner')");
    $db->query("INSERT INTO messages (uid,dialog_id,from_user_id,message,message_type,message_status) VALUES ('00000000-0000-4000-8000-000000001303',{$dialog},{$id},'Сохранено','text','sent')");
    $db->query("INSERT INTO module_lifecycle (module_id,installed_version,manifest_hash,configured_state,effective_state) VALUES ('calendar','1.1.0',REPEAT('a',64),'disabled','disabled') ON DUPLICATE KEY UPDATE configured_state='disabled',effective_state='disabled'");
    checkUpgrade(!is_dir($storage) && mkdir($storage . '/file_manager', 0700, true), 'Не удалось создать изолированное хранилище');
    checkUpgrade(file_put_contents($storage . '/file_manager/probe.txt', 'sentinel!') === 9, 'Не удалось записать файл');
    echo 'Создана схема опубликованного r2 и контрольные данные. Журнал не подменяется.' . PHP_EOL;
    exit(0);
}

if ($phase === 'backup') {
    // Реальные службы опубликованной 1.2; восстановление только в отдельную БД.
    require_once $source . '/core/UpdateBackupManager.php';
    $backupFile = (string) getenv('UPGRADE_BACKUP_FILE');
    $backupRoot = dirname(dirname($backupFile));
    $transaction = basename(dirname($backupFile));
    checkUpgrade($transaction === 'prepare-upgrade-12000' && basename($backupFile) === 'database.sql',
        'Не задан отдельный путь штатной копии');
    $db = new PrefixMysqli($host, $user, $password, $dbName, $port);
    $db->set_charset('utf8mb4');
    $manager = new \Core\UpdateBackupManager($backupRoot, $source);
    $backup = $manager->create($transaction, $db);
    $db->close();
    $verified = $manager->verify($backup['backup_dir'], $transaction);
    checkUpgrade(hash_equals($verified['database']['sha256'], (string) hash_file('sha256', $backupFile)),
        'Не подтверждена контрольная сумма штатной копии');
    echo 'Штатная копия опубликованной 1.2 создана и проверена.' . PHP_EOL;
    exit(0);
}

if ($phase === 'restore') {
    // Копию создал неизменённый исходный runtime; проверяем её восстановление
    // отдельно целевыми службами 1.3, не изменяя исходный пакет.
    require_once $root . '/core/UpdateBackupManager.php';
    require_once $root . '/core/UpdateDatabaseRestorer.php';
    $backupFile = (string) getenv('UPGRADE_BACKUP_FILE');
    $transaction = basename(dirname($backupFile));
    $manager = new \Core\UpdateBackupManager(dirname(dirname($backupFile)), $source);
    $verified = $manager->verify(dirname($backupFile), $transaction);
    $restoreName = 'workspace_upgrade_13_restore';
    $foreign = new mysqli($host, $user, $password, $restoreName, $port);
    $foreign->set_charset('utf8mb4');
    checkUpgrade($foreign->query('SHOW FULL TABLES')->num_rows === 0, 'База восстановления не пустая');
    if ($prefix !== '') {
        // Штатная копия не содержит чужой таблицы. На стенде воспроизводим
        // постороннюю установку и проверяем, что восстановление её не тронет.
        $foreign->query('CREATE TABLE users (id INT PRIMARY KEY, marker VARCHAR(40) NOT NULL)');
        $foreign->query("INSERT INTO users VALUES (1, 'Чужая таблица')");
    }
    $foreign->close();
    $restored = new PrefixMysqli($host, $user, $password, $restoreName, $port);
    $restored->set_charset('utf8mb4');
    (new \Core\UpdateDatabaseRestorer())->restore($restored, $verified['backup_dir'], $verified['database']);
    $restored->close();
    echo 'Штатная копия опубликованной 1.2 создана, проверена и восстановлена отдельно.' . PHP_EOL;
    exit(0);
}

require_once $root . '/core/UpdateMigrationPreflight.php';
require_once $root . '/core/UpdateMigrationPostcheck.php';
$targetManifest = new MigrationManifest($root);
$targetOwnership = DatabaseOwnership::fromPackageRoot($root);
$newMigrations = [
    '20261201_file_shares_owner_created_index.sql',
    '20261201_users_active_directory_index.sql',
    '20261201_file_space_nodes_trash_index.sql',
];
checkUpgrade([...$names, ...$newMigrations] === $targetManifest->names(), 'Неизвестные новые SQL-миграции');
checkUpgrade([...$sourceSelected, ...$newMigrations] === $targetOwnership->migrationNamesInCanonicalOrder($targetManifest->names()), 'Изменился состав миграций модулей');
checkUpgrade($sourceOwnership->tables() === $targetOwnership->tables(), 'Изменился состав таблиц');
checkUpgrade($sourceOwnership->moduleIds() === $targetOwnership->moduleIds(), 'Изменился состав модулей');
foreach ($names as $name) {
    checkUpgrade(hash_equals(hash('sha256', $sourceManifest->readMigration($name)), hash('sha256', $targetManifest->readMigration($name))), 'Изменена историческая миграция: ' . $name);
}
foreach ($sourceOwnership->schemaFiles() as $file) {
    $sourceSchema = file_get_contents($source . '/' . $file);
    $targetSchema = file_get_contents($root . '/' . $file);
    if ($file === 'database/file_manager_module_schema.sql') {
        $targetSchema = preg_replace('/^ *KEY `idx_file_shares_owner_created` \(`owner_user_id`, `created_at`, `id`\),\R/m', '', $targetSchema, 1, $changes);
        checkUpgrade($changes === 1, 'Новый индекс отсутствует в канонической схеме');
    }
    if ($file === 'database/core_identity_schema.sql') {
        $targetSchema = str_replace("    KEY `idx_users_active_directory` (`is_active`, `account_status`, `firstname`, `lastname`, `username`, `id`),\n", '', $targetSchema, $changes);
        checkUpgrade($changes === 1, 'Новый индекс справочника отсутствует в канонической схеме');
    }
    if ($file === 'database/file_spaces_schema.sql') {
        $targetSchema = str_replace("    KEY idx_file_space_nodes_trash (space_id,is_deleted,deleted_at,id),\n", '', $targetSchema, $changes);
        checkUpgrade($changes === 1, 'Новый индекс корзины отсутствует в канонической схеме');
    }
    checkUpgrade($sourceSchema === $targetSchema, 'Изменена исходная схема: ' . $file);
}
$db = new PrefixMysqli($host, $user, $password, $dbName, $port);
$db->set_charset('utf8mb4');
$runner = new UpdateDatabaseMigrator($root);
$preflight = new UpdateMigrationPreflight($root, $source);
$ledger = $db->namespace->name('schema_migrations');
$initial = snapshotDatabase($raw);
checkUpgrade(!isset($initial[$ledger]), 'Исходная чистая схема неожиданно содержит журнал');
foreach ($sourceOwnership->tables() as $table) {
    checkUpgrade(isset($initial[$db->namespace->name($table)]), 'Отсутствует исходная таблица: ' . $table);
}
$filePath = $storage . '/file_manager/probe.txt';
$fileHash = hash_file('sha256', $filePath);
checkUpgrade($fileHash === hash('sha256', 'sentinel!'), 'Отсутствует контрольный файл');

// Без журнала или при неполном журнале нельзя повторно выполнять старые SQL.
$assertBlocked = static function () use ($preflight, $db, $runner, $root): void {
    expectBlocked(static fn () => $preflight->check($db, 12000), 'Предварительная проверка');
    expectBlocked(static fn () => $runner->run(true, 12000), 'Проверка состояния');
    expectBlocked(static fn () => $runner->run(false, 12000), 'Мигратор');
    [$code, $output] = runCli($root, false);
    checkUpgrade($code !== 0 && str_contains($output, 'неполный журнал исторических миграций'), 'CLI не остановил опасное обновление: ' . $output);
};
$assertBlocked();
checkUpgrade(snapshotDatabase($raw) === $initial, 'Отказ без журнала изменил исходную БД');

// Проверенная копия исходной БД и файла создаётся отдельным шагом CI.
$restored = new mysqli($host, $user, $password, 'workspace_upgrade_13_restore', $port);
$restored->set_charset('utf8mb4');
$restoredSnapshot = snapshotDatabase($restored);
if ($restoredSnapshot !== $initial) {
    $changed = [];
    foreach (array_unique([...array_keys($initial), ...array_keys($restoredSnapshot)]) as $name) {
        if (!isset($initial[$name], $restoredSnapshot[$name])) {
            $changed[] = $name . ': отсутствует';
            continue;
        }
        foreach (['schema', 'rows'] as $part) {
            if ($initial[$name][$part] !== $restoredSnapshot[$name][$part]) {
                $changed[] = $name . ': ' . $part;
            }
        }

    }
    throw new RuntimeException('Копия БД отличается: ' . implode(', ', $changed));
}
$triggerQuery = 'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_ORDER, ACTION_TIMING, ACTION_STATEMENT, SQL_MODE, DEFINER, CHARACTER_SET_CLIENT, COLLATION_CONNECTION, DATABASE_COLLATION FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY TRIGGER_NAME';
$readTriggers = static function (mysqli $db) use ($triggerQuery): array {
    $rows = $db->query($triggerQuery)->fetch_all(MYSQLI_ASSOC);
    foreach ($rows as &$row) {
        // Удаляем только внешний SQL-разделитель; тело и метаданные неизменны.
        $row['ACTION_STATEMENT'] = preg_replace('/;\s*$/D', '', rtrim($row['ACTION_STATEMENT']));
    }
    unset($row);
    return $rows;
};
checkUpgrade($readTriggers($raw) === $readTriggers($restored), 'Копия не сохранила определения триггеров');
$restored->close();
checkUpgrade(hash_file('sha256', (string) getenv('UPGRADE_BACKUP_STORAGE')) === $fileHash, 'Не сохранена копия файла');

[$code, $out, $err] = runPreparation($root, $source, 'workspace_upgrade_13_ref_check', false);
checkUpgrade($code === 0 && (json_decode($out, true)['state'] ?? '') === 'absent', 'Проверка эталона: ' . $err);
checkUpgrade(snapshotDatabase($raw) === $initial, 'Режим проверки изменил БД');

[$code, , $err] = runPreparation($root, $source, $dbName, true);
checkUpgrade($code !== 0 && str_contains($err, 'эталон не изолирован'), 'Разрешена исходная БД в качестве эталона');

[$code, , $err] = runPreparation($root, $source, 'workspace_upgrade_13_ref_bad', false, ['--apply']);
checkUpgrade($code !== 0 && str_contains($err, 'подтвердите'), 'Разрешена запись без подтверждений');

[$code, , $err] = runPreparation($root, $source, 'workspace_upgrade_13_ref_bad', true, ['--backup-sha256=' . str_repeat('0', 64)]);
checkUpgrade($code !== 0, 'Разрешена неправильная контрольная сумма копии');

$db->query('ALTER TABLE users ADD COLUMN upgrade_fixture_drift INT DEFAULT NULL');
$drift = snapshotDatabase($raw);
[$code, , $err] = runPreparation($root, $source, 'workspace_upgrade_13_ref_drift', true);
checkUpgrade($code !== 0 && str_contains($err, 'Схема отличается'), 'Не заблокировано изменение схемы: ' . $err);
checkUpgrade(snapshotDatabase($raw) === $drift, 'Отказ при несовпадении схемы изменил БД');
$db->query('ALTER TABLE users DROP COLUMN upgrade_fixture_drift');
checkUpgrade(snapshotDatabase($raw) === $initial, 'Не восстановлена контрольная схема');

// В тестовой БД имитируется повреждённый журнал; штатная команда не должна его исправлять.
$raw->query('CREATE TABLE ' . chr(96) . $ledger . chr(96) . ' (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, migration VARCHAR(190) NOT NULL UNIQUE, checksum CHAR(64) NOT NULL, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
$name = $sourceSelected[0];
$checksum = hash('sha256', $sourceManifest->readMigration($name));
$stmt = $db->prepare('INSERT INTO schema_migrations (migration,checksum) VALUES (?,?)');
$stmt->bind_param('ss', $name, $checksum);
$stmt->execute();
$stmt->close();
$partial = snapshotDatabase($raw);
$assertBlocked();
[$code, , $err] = runPreparation($root, $source, 'workspace_upgrade_13_ref_partial', true);
checkUpgrade($code !== 0 && str_contains($err, 'журнал неполон'), 'Разрешено дополнение неполного журнала: ' . $err);
checkUpgrade(snapshotDatabase($raw) === $partial, 'Отказ изменил неполный журнал');
// Удаляется только созданный самим испытанием объект одноразовой БД.
$raw->query('DROP TABLE ' . chr(96) . $ledger . chr(96));
checkUpgrade(snapshotDatabase($raw) === $initial, 'Не восстановлено исходное состояние стенда');

[$code, $out, $err] = runPreparation($root, $source, 'workspace_upgrade_13_ref_apply', true);
$prepared = json_decode($out, true);
checkUpgrade($code === 0 && ($prepared['state'] ?? '') === 'complete'
    && ($prepared['migrations'] ?? -1) === count($sourceSelected), 'Подготовка журнала: ' . $err);
$preparedSnapshot = snapshotDatabase($raw);
[$code, $out, $err] = runPreparation($root, $source, 'workspace_upgrade_13_ref_repeat', true);
checkUpgrade($code === 0 && (json_decode($out, true)['state'] ?? '') === 'complete', 'Повтор подготовки: ' . $err);
checkUpgrade(snapshotDatabase($raw) === $preparedSnapshot, 'Повторная подготовка изменила БД');

$tracked = snapshotDatabase($raw);
$withoutLedger = $tracked;
unset($withoutLedger[$ledger]);
checkUpgrade($initial === $withoutLedger, 'Подготовка журнала изменила данные');

$checked = $preflight->check($db, 12000);
checkUpgrade($checked['ledger_present'] && array_column($checked['pending_migrations'], 'name') === $newMigrations,
    'Предварительная проверка не выделила точный состав новых миграций');
if ($phase === 'verify-source') {
    checkUpgrade(snapshotDatabase($raw) === $tracked, 'Проверка миграции изменила исходную БД');
    echo 'Исходный журнал готов, миграция индекса ожидает обновления.', PHP_EOL;
    exit(0);
}
$applied = $runner->run(false, 12000);
checkUpgrade($applied['applied'] === count($newMigrations) && $applied['pending'] === 0, 'Не применены миграции индексов');
$indexes = [
    ['file_shares','idx_file_shares_owner_created',['owner_user_id','created_at','id']],
    ['users','idx_users_active_directory',['is_active','account_status','firstname','lastname','username','id']],
    ['file_space_nodes','idx_file_space_nodes_trash',['space_id','is_deleted','deleted_at','id']],
];
$afterIndex = snapshotDatabase($raw);
$withoutIndexChanges = $afterIndex;
foreach ($indexes as [$logical,$indexName,$columns]) {
    $physical = $db->namespace->name($logical);
    $index = $raw->query("SELECT COLUMN_NAME FROM information_schema.statistics
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$physical}'
          AND INDEX_NAME='{$indexName}' ORDER BY SEQ_IN_INDEX")->fetch_all(MYSQLI_NUM);
    checkUpgrade(array_column($index, 0) === $columns, 'Неверный индекс: ' . $indexName);
    checkUpgrade($afterIndex[$physical]['rows'] === $tracked[$physical]['rows'], 'Индекс изменил данные: ' . $logical);
    $withoutIndexChanges[$physical] = $tracked[$physical];
}
$withoutIndexChanges[$ledger] = $tracked[$ledger];
checkUpgrade($withoutIndexChanges === $tracked, 'Миграции изменили посторонние таблицы');
for ($i = 0; $i < 2; $i++) {
    $repeated = $runner->run(false, 12000);
    checkUpgrade($repeated['applied'] === 0 && $repeated['pending'] === 0, 'Повторное применение изменило журнал');
    [$code, $output] = runCli($root, $i === 0);
    checkUpgrade($code === 0, 'CLI миграций: ' . $output);
    [$statusCode, $statusOutput] = runCli($root, true);
    checkUpgrade($statusCode === 0, 'Статус CLI миграций: ' . $statusOutput);
    UpdateMigrationPostcheck::assertComplete($statusOutput);
    checkUpgrade(snapshotDatabase($raw) === $afterIndex, 'Повтор изменил структуру или данные');
    checkUpgrade(hash_file('sha256', $filePath) === $fileHash, 'Изменился контрольный файл');
}
echo 'Подтверждены неизменность ' . count($names) . ' SQL-файлов, ' . count($sourceOwnership->moduleIds())
    . ' модулей, проверка копии, подготовка журнала и повтор без изменения '
    . count($tracked) . ' таблиц и файла; DBPREFIX=' . ($prefix === '' ? 'пустой' : $prefix) . PHP_EOL;
