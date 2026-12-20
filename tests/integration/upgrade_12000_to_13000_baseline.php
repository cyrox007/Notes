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
function snapshotDatabase(mysqli $raw, array $newColumns = [], array $newIndexes = [], bool $ignoreAutoIncrement = false): array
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
        // Исключаем только заранее перечисленные новые столбцы и индексы.
        $ignoredColumns = $newColumns[$name] ?? [];
        $ignoredIndexes = $newIndexes[$name] ?? [];
        if ($ignoredColumns !== [] || $ignoredIndexes !== []) {
            $ddl = array_filter($ddl, static function (string $line) use ($ignoredColumns, $ignoredIndexes): bool {
                if (preg_match('/^  `([a-zA-Z0-9_]+)` /', $line, $match) === 1) {
                    return !in_array($match[1], $ignoredColumns, true);
                }
                if (preg_match('/^  KEY `([a-zA-Z0-9_]+)` /', $line, $match) === 1) {
                    return !in_array($match[1], $ignoredIndexes, true);
                }
                return true;
            });
            $columns = array_values(array_filter($columns, static fn (array $column): bool =>
                !in_array($column['COLUMN_NAME'], $ignoredColumns, true)));
            foreach ($columns as $position => &$column) $column['ORDINAL_POSITION'] = $position + 1;
            unset($column);
        }
        // После удаления последнего добавленного индекса может остаться запятая.
        $definition = preg_replace('/,\n(\) ENGINE=)/', "\n$1", implode("\n", $ddl));
        if ($ignoreAutoIncrement) {
            // Отменённые INSERT законно расходуют номер, но не сохраняют строки.
            $definition = preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition);
        }
        $result = $raw->query('SELECT * FROM ' . chr(96) . $name . chr(96));
        $rows = [];
        while ($record = $result->fetch_assoc()) {
            foreach ($ignoredColumns as $column) unset($record[$column]);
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
    $db->query("INSERT INTO work_permit_documents (kind,state,organization,facility,work_description,created_by_user_id,creation_command_id,creation_request_hash)
        VALUES ('permit','draft','Контрольная организация','Контрольный объект','Исторический черновик',{$id},REPEAT('a',32),REPEAT('b',64))");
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
    '20261201_notification_sms_quota.sql',
    '20261201_messenger_notification_outbox.sql',
    '20261031_messenger_e2ee_relay.sql',
    '20261107_messenger_e2ee_dialog_mode.sql',
    '20261108_messenger_e2ee_membership_epochs.sql',
    '20261108_auth_session_epoch.sql',
    '20261205_workspace_search_metadata.sql',
    '20261208_workspace_search_generation_state.sql',
    '20261213_work_permits_draft_plan.sql',
    '20261213_automation_rules.sql',
    '20261213_automation_operations.sql',
    '20261214_automation_execution_guard.sql',
    '20261214_automation_calendar_tasks.sql',
    '20261214_automation_operation_reasons.sql',
    '20261215_workspace_search_notes_draft.sql',
    '20261216_workspace_search_notes_publication.sql',
    '20261216_workspace_search_tasks_draft.sql',
    '20261217_workspace_search_tasks_publication.sql',
    '20261217_workspace_search_files_draft.sql',
    '20261220_work_permits_issued_crew.sql',
];
$newTables = [
    'notification_sms_quota',
    'messenger_notification_outbox',
    'messenger_e2ee_devices',
    'messenger_e2ee_prekeys',
    'messenger_e2ee_mailbox',
    'messenger_e2ee_events',
    'messenger_e2ee_attachments',
    'workspace_search_metadata',
    'workspace_search_generation_state',
    'automation_rules',
    'automation_operations',
];
$newTriggers = [
    'messenger_reject_plain_e2ee_message',
    'messenger_reject_plain_e2ee_attachment',
    'messenger_immutable_encryption_mode',
];
$expectedTables = [...$sourceOwnership->tables(), ...$newTables];
$targetTables = $targetOwnership->tables();
sort($expectedTables, SORT_STRING);
sort($targetTables, SORT_STRING);
checkUpgrade([...$names, ...$newMigrations] === $targetManifest->names(), 'Неизвестные новые SQL-миграции');
checkUpgrade([...$sourceSelected, ...$newMigrations] === $targetOwnership->migrationNamesInCanonicalOrder($targetManifest->names()), 'Изменился состав миграций модулей');
checkUpgrade($expectedTables === $targetTables, 'Неизвестные изменения состава таблиц');
$searchIndexSchema = 'database/migrations/20261205_workspace_search_metadata.sql';
$searchStateSchema = 'database/migrations/20261208_workspace_search_generation_state.sql';
$automationRulesSchema = 'database/migrations/20261213_automation_rules.sql';
$automationOperationsSchema = 'database/migrations/20261213_automation_operations.sql';
$automationExecutionSchema = 'database/migrations/20261214_automation_execution_guard.sql';
$automationScenarioSchema = 'database/migrations/20261214_automation_calendar_tasks.sql';
$automationReasonsSchema = 'database/migrations/20261214_automation_operation_reasons.sql';
$searchNotesSchema = 'database/migrations/20261215_workspace_search_notes_draft.sql';
$searchNotesPublicationSchema = 'database/migrations/20261216_workspace_search_notes_publication.sql';
$searchTasksSchema = 'database/migrations/20261216_workspace_search_tasks_draft.sql';
$searchTasksPublicationSchema = 'database/migrations/20261217_workspace_search_tasks_publication.sql';
$searchFilesSchema = 'database/migrations/20261217_workspace_search_files_draft.sql';
$targetSchemas = $targetOwnership->schemaFiles();
checkUpgrade(in_array($searchIndexSchema, $targetSchemas, true)
    && in_array($searchStateSchema, $targetSchemas, true)
    && in_array($automationRulesSchema, $targetSchemas, true)
    && in_array($automationOperationsSchema, $targetSchemas, true)
    && in_array($automationExecutionSchema, $targetSchemas, true)
    && in_array($automationScenarioSchema, $targetSchemas, true)
    && in_array($automationReasonsSchema, $targetSchemas, true)
    && in_array($searchNotesSchema, $targetSchemas, true)
    && in_array($searchNotesPublicationSchema, $targetSchemas, true)
    && in_array($searchTasksSchema, $targetSchemas, true)
    && in_array($searchTasksPublicationSchema, $targetSchemas, true)
    && in_array($searchFilesSchema, $targetSchemas, true)
    && array_values(array_diff($targetSchemas, [$searchIndexSchema, $searchStateSchema, $automationRulesSchema, $automationOperationsSchema, $automationExecutionSchema, $automationScenarioSchema, $automationReasonsSchema, $searchNotesSchema, $searchNotesPublicationSchema, $searchTasksSchema, $searchTasksPublicationSchema, $searchFilesSchema])) === $sourceOwnership->schemaFiles(),
    'Неожиданно изменился состав файлов схемы');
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
    if ($file === 'database/core_identity_schema.sql') {
        $targetSchema = str_replace("    `auth_session_epoch` INT UNSIGNED NOT NULL DEFAULT 1,\n", '', $targetSchema, $changes);
        checkUpgrade($changes === 1, 'Новый столбец сеанса отсутствует в канонической схеме');
    }
    if ($file === 'database/messenger_module_schema.sql' || $file === 'database/notifications_schema.sql') {
        if ($file === 'database/messenger_module_schema.sql') {
            foreach ([
                "    `encryption_mode` ENUM('server_encrypted','e2ee') NOT NULL DEFAULT 'server_encrypted',\n",
                "    `e2ee_membership_version` BIGINT UNSIGNED NOT NULL DEFAULT 1,\n",
                "    `e2ee_join_version` BIGINT UNSIGNED NOT NULL DEFAULT 1,\n",
            ] as $definition) {
                $targetSchema = str_replace($definition, '', $targetSchema, $changes);
                checkUpgrade($changes === 1, 'Новый столбец Messenger отсутствует в канонической схеме');
            }
        }
        checkUpgrade(is_string($sourceSchema) && str_starts_with($targetSchema, $sourceSchema),
            'Историческое определение изменено: ' . $file);
        $addedSql = substr($targetSchema, strlen($sourceSchema));
        preg_match_all('/^CREATE TABLE IF NOT EXISTS `([a-z0-9_]+)`/m', $addedSql, $addedTables);
        preg_match_all('/^CREATE TRIGGER `([a-z0-9_]+)`/m', $addedSql, $addedTriggers);
        $expectedTailTables = $file === 'database/notifications_schema.sql' ? ['notification_sms_quota']
            : array_values(array_filter($newTables, static fn (string $table): bool => str_starts_with($table, 'messenger_')));
        $expectedTailTriggers = $file === 'database/notifications_schema.sql' ? [] : $newTriggers;
        sort($addedTables[1]); sort($expectedTailTables);
        sort($addedTriggers[1]); sort($expectedTailTriggers);
        checkUpgrade($addedTables[1] === $expectedTailTables && $addedTriggers[1] === $expectedTailTriggers,
            'Неизвестные добавленные объекты: ' . $file);
        // Новые определения сверяются с чистой установкой после миграций.
        $targetSchema = substr($targetSchema, 0, strlen($sourceSchema));
    }
    if ($file === 'database/file_spaces_schema.sql') {
        $targetSchema = str_replace("    KEY idx_file_space_nodes_trash (space_id,is_deleted,deleted_at,id),\n", '', $targetSchema, $changes);
        checkUpgrade($changes === 1, 'Новый индекс корзины отсутствует в канонической схеме');
    }
    if ($file === 'database/work_permits_schema.sql') {
        $targetSchema = str_replace("    `draft_plan_json` JSON DEFAULT NULL,\n", '', $targetSchema, $changes);
        checkUpgrade($changes === 1, 'Поле плана черновика отсутствует в канонической схеме');
        $targetSchema = str_replace(" issued_crew_json JSON DEFAULT NULL,\n", '', $targetSchema, $changes);
        checkUpgrade($changes === 1, 'Снимок состава выдачи отсутствует в канонической схеме');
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
$initialTriggers = $readTriggers($raw);
checkUpgrade($initialTriggers === $readTriggers($restored), 'Копия не сохранила определения триггеров');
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
    echo 'Исходный журнал готов; ожидаются только ' . count($newMigrations) . ' согласованных миграций.', PHP_EOL;
    exit(0);
}
$applied = $runner->run(false, 12000);
checkUpgrade($applied['applied'] === count($newMigrations) && $applied['pending'] === 0, 'Не применён точный набор новых миграций');
$indexes = [
    ['file_shares','idx_file_shares_owner_created',['owner_user_id','created_at','id']],
    ['users','idx_users_active_directory',['is_active','account_status','firstname','lastname','username','id']],
    ['file_space_nodes','idx_file_space_nodes_trash',['space_id','is_deleted','deleted_at','id']],
];
$afterMigration = snapshotDatabase($raw);
$allowedIndexes = [];
$allowedColumns = [];
foreach ($indexes as [$logical,$indexName,$columns]) {
    $physical = $db->namespace->name($logical);
    $index = $raw->query("SELECT COLUMN_NAME FROM information_schema.statistics
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$physical}'
          AND INDEX_NAME='{$indexName}' ORDER BY SEQ_IN_INDEX")->fetch_all(MYSQLI_NUM);
    checkUpgrade(array_column($index, 0) === $columns, 'Неверный индекс: ' . $indexName);
    $allowedIndexes[$physical][] = $indexName;
}
$columnDefaults = [
    'users' => ['auth_session_epoch' => ['int unsigned', '1']],
    'dialogs' => [
        'encryption_mode' => ["enum('server_encrypted','e2ee')", 'server_encrypted'],
        'e2ee_membership_version' => ['bigint unsigned', '1'],
    ],
    'user_to_dialogs' => ['e2ee_join_version' => ['bigint unsigned', '1']],
    'messenger_e2ee_mailbox' => ['membership_version' => ['bigint unsigned', '1']],
    'messenger_e2ee_events' => ['membership_version' => ['bigint unsigned', '1']],
];
foreach ($columnDefaults as $logical => $expectedColumns) {
    $physical = $db->namespace->name($logical);
    foreach ($expectedColumns as $column => [$type, $default]) {
        $stmt = $raw->prepare('SELECT COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $stmt->bind_param('ss', $physical, $column);
        $stmt->execute();
        $actual = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $actualType = preg_replace('/^(int|bigint)\(\d+\)/', '$1', (string) ($actual['COLUMN_TYPE'] ?? ''));
        checkUpgrade($actualType === $type && ($actual['IS_NULLABLE'] ?? null) === 'NO'
            && trim((string) ($actual['COLUMN_DEFAULT'] ?? ''), "'") === $default, 'Неверный новый столбец: ' . $logical . '.' . $column);
        $stmt = $raw->prepare("SELECT COUNT(*) FROM `{$physical}` WHERE `{$column}` IS NULL OR `{$column}`<>?");
        $stmt->bind_param('s', $default);
        $stmt->execute();
        checkUpgrade((int) $stmt->get_result()->fetch_row()[0] === 0,
            'Историческая строка получила неверное значение: ' . $logical . '.' . $column);
        $stmt->close();
        $allowedColumns[$physical][] = $column;
    }
}
$readPermitJsonColumn = static function (mysqli $db, string $table, string $column): ?array {
    $stmt = $db->prepare('SELECT COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,COLLATION_NAME,ORDINAL_POSITION
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $result;
};
$permitJsonColumns = [];
foreach (['work_permit_documents' => 'draft_plan_json', 'work_permit_issuances' => 'issued_crew_json'] as $logical => $column) {
    $table = $db->namespace->name($logical);
    $info = $readPermitJsonColumn($raw, $table, $column);
    checkUpgrade(in_array($info['COLUMN_TYPE'] ?? null, ['json', 'longtext'], true)
        && ($info['IS_NULLABLE'] ?? null) === 'YES'
        && strtoupper((string) ($info['COLUMN_DEFAULT'] ?? 'NULL')) === 'NULL',
        'Неверное новое поле наряда после миграции: ' . $column);
    checkUpgrade((int) $raw->query("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` IS NOT NULL")->fetch_row()[0] === 0,
        'Исторический наряд получил неподтверждённые данные: ' . $column);
    $allowedColumns[$table][] = $column;
    $permitJsonColumns[] = [$table, $column, $info];
}
$normalizedHistory = snapshotDatabase($raw, $allowedColumns, $allowedIndexes);
$normalizedHistory[$ledger] = $tracked[$ledger];
$keys = array_map($db->namespace->name(...), $newTables);
foreach ($keys as $physical) unset($normalizedHistory[$physical]);
checkUpgrade($normalizedHistory === $tracked, 'Миграции изменили исходные данные или незаявленные определения');

// Независимая штатная установка целевого пакета в пустую отдельную БД.
$targetReference = 'workspace_upgrade_13_ref_target';
$reference = new mysqli($host, $user, $password, $targetReference, $port);
$reference->set_charset('utf8mb4');
checkUpgrade($reference->query('SHOW FULL TABLES')->num_rows === 0, 'Целевой эталон не пуст');
$targetSchemas = array_map(static fn (string $file): string => $root . '/' . $file, $targetOwnership->schemaFiles());
(new InstallerDatabaseService())->importSchemas($host, $port, $targetReference, $user, $password, $targetSchemas);
foreach ($permitJsonColumns as [$table, $column, $info]) {
    checkUpgrade($readPermitJsonColumn($reference, $table, $column) === $info,
        'Поле наряда отличается от чистой установки: ' . $column);
}
$referenceSnapshot = snapshotDatabase($reference);
$emptyRows = hash('sha256', serialize([]));
foreach ($keys as $physical) {
    checkUpgrade(isset($afterMigration[$physical], $referenceSnapshot[$physical])
        && $afterMigration[$physical]['rows'] === $emptyRows
        && $afterMigration[$physical] === $referenceSnapshot[$physical],
        'Новая таблица не пуста или отличается от чистой установки: ' . $physical);
}
$targetTriggers = $readTriggers($reference);
$reference->close();
$triggersByName = static fn (array $rows): array => array_column($rows, null, 'TRIGGER_NAME');
$verifiedTriggers = $triggersByName($readTriggers($raw));
$expectedTriggers = $triggersByName($initialTriggers);
$referenceTriggers = $triggersByName($targetTriggers);
foreach ($newTriggers as $logical) {
    $physical = $db->namespace->name($logical);
    checkUpgrade(isset($referenceTriggers[$physical]), 'Триггер отсутствует в чистой установке: ' . $physical);
    $expectedTriggers[$physical] = $referenceTriggers[$physical];
}
ksort($expectedTriggers);
checkUpgrade($expectedTriggers === $verifiedTriggers, 'Изменились незаявленные триггеры или новые отличаются от чистой установки');
for ($i = 0; $i < 2; $i++) {
    $repeated = $runner->run(false, 12000);
    checkUpgrade($repeated['applied'] === 0 && $repeated['pending'] === 0, 'Повторное применение изменило журнал');
    [$code, $output] = runCli($root, $i === 0);
    checkUpgrade($code === 0, 'CLI миграций: ' . $output);
    [$statusCode, $statusOutput] = runCli($root, true);
    checkUpgrade($statusCode === 0, 'Статус CLI миграций: ' . $statusOutput);
    UpdateMigrationPostcheck::assertComplete($statusOutput);
    checkUpgrade(snapshotDatabase($raw) === $afterMigration && $triggersByName($readTriggers($raw)) === $verifiedTriggers, 'Повтор изменил структуру или данные');
    checkUpgrade(hash_file('sha256', $filePath) === $fileHash, 'Изменился контрольный файл');
}
// Штатный прямой поиск на обновлённой БД; все фикстуры одноразовые.
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/core/ORM.php';
require_once $root . '/core/RuntimeAutoloader.php';
Core\RuntimeAutoloader::register($root);
require $root . '/modules/calendar/runtime.php';
$pdo = (new InstallerDatabaseService())->connect($host, $port, $dbName, $user, $password);
$searchDb = Core\DatabaseManager::forConnection($pdo);
$searchBaseline = snapshotDatabase($raw, ignoreAutoIncrement: true);
$lifecycleOwner = $lifecycleOther = 0;
try {
    $makeOwner = static function (string $suffix) use ($searchDb): int {
        $searchDb->execute('INSERT INTO users (uid, username, email, password_hash) VALUES (:uid, :name, :email, :password)', [
            ':uid' => '00000000-0000-4000-8000-00000000135' . $suffix,
            ':name' => 'direct_search_lifecycle_' . $suffix,
            ':email' => 'direct_search_lifecycle_' . $suffix . '@example.test',
            ':password' => 'fixture',
        ]);
        return (int) $searchDb->lastInsertId();
    };
    $lifecycleOwner = $makeOwner('1');
    $lifecycleOther = $makeOwner('2');
    // Внешний контракт Files использует те же живые проверки, что и карточка.
    require_once $root . '/modules/files/services/FileShareService.php';
    $fileMetadata = new App\Services\FileShareService($searchDb);
    $searchDb->beginTransaction();
    try {
        $folderUid = 'api-file-parent-13';
        Core\ORM::insertRow($searchDb, 'user_files', ['uid' => $folderUid, 'user_id' => $lifecycleOwner,
            'name' => 'Папка', 'type' => 'folder']);
        $folderId = (int) $searchDb->lastInsertId();
        $fileUid = 'api-file-metadata-13';
        Core\ORM::insertRow($searchDb, 'user_files', ['uid' => $fileUid, 'user_id' => $lifecycleOwner,
            'name' => 'Документ', 'type' => 'file', 'extension' => 'txt', 'parent_id' => $folderId,
            'path' => 'private-fixture/secret.txt', 'size' => 42]);
        checkUpgrade($fileMetadata->readFileMetadata($lifecycleOwner, $fileUid)
            === ['uid' => $fileUid, 'title' => 'Документ.txt'], 'API Files раскрыл лишние поля');
        $rejectFile = static function (int $status, int $actor, string $uid) use ($fileMetadata): void {
            try {
                $fileMetadata->readFileMetadata($actor, $uid);
                checkUpgrade(false, 'API Files выдал недоступный объект');
            } catch (DomainException $error) {
                checkUpgrade($error->getCode() === $status, 'Неверный отказ API Files');
            }
        };
        $rejectFile(404, $lifecycleOther, $fileUid);
        $rejectFile(404, $lifecycleOwner, 'api-file-absent-13');
        $rejectFile(404, $lifecycleOwner, $folderUid);
        $folder = Core\ORM::fromTable($searchDb, 'user_files', 'f')->where('f.id', '=', $folderId);
        $folder->updateMatchingRows(['is_deleted' => 1]);
        $rejectFile(404, $lifecycleOwner, $fileUid);
        $folder->updateMatchingRows(['is_deleted' => 0]);
        Core\ORM::fromTable($searchDb, 'user_files', 'f')->where('f.uid', '=', $fileUid)
            ->updateMatchingRows(['is_deleted' => 1]);
        $rejectFile(404, $lifecycleOwner, $fileUid);
        Core\ORM::fromTable($searchDb, 'user_files', 'f')->where('f.uid', '=', $fileUid)
            ->updateMatchingRows(['is_deleted' => 0]);
        checkUpgrade($fileMetadata->readFileMetadata($lifecycleOwner, $fileUid)['title'] === 'Документ.txt',
            'API Files не восстановил доступ');
        Core\ORM::fromTable($searchDb, 'user_roles', 'ur')->where('ur.user_id', '=', $lifecycleOwner)->deleteMatchingRows();
        $rejectFile(403, $lifecycleOwner, $fileUid);
    } finally {
        $searchDb->endTransaction(false);
    }


    // Кандидат — не разрешение. Между чтениями объект может сменить имя,
    // стать недоступным или попасть в корзину.
    $assertRevoked = static function (callable $call): void {
        try {
            $call();
            checkUpgrade(false, 'Поиск использовал отозванное право');
        } catch (DomainException $error) {
            checkUpgrade($error->getCode() === 403, 'Поиск вернул неверный отказ');
        }
    };
    require_once $root . '/modules/notes/NotesCalendarLinkProvider.php';
    require_once $root . '/modules/tasks/TasksCalendarLinkProvider.php';
    $directProviders = [
        ['notes', new Modules\Notes\NotesCalendarLinkProvider($searchDb), 'notename', 'content',
            'acl-search-note-13', 'acl-search-note-other-13', '/notes/acl-search-note-13/edit'],
        ['tasks', new Modules\Tasks\TasksCalendarLinkProvider($searchDb), 'title', 'description',
            '00000000000040008000000000001351', '00000000000040008000000000001352',
            Core\RouteTemplate::normalize('/tasks') . '?task=00000000000040008000000000001351'],
    ];
    foreach ($directProviders as [$module, $provider, $titleField, $privateField, $uid, $foreignUid, $href]) {
        $searchDb->beginTransaction();
        try {
            $title = 'Исходный заголовок %_';
            foreach ([$lifecycleOwner => $uid, $lifecycleOther => $foreignUid] as $ownerId => $candidateUid) {
                Core\ORM::insertRow($searchDb, $module, [
                    'uid' => $candidateUid, 'user_id' => $ownerId, $titleField => $title,
                    $privateField => 'Закрытый текст не ищется',
                ]);
            }
            $candidates = $provider->searchCandidateIds($lifecycleOwner, '%_', 50);
            $complete = $provider->resolveSearchResults($lifecycleOwner, [$uid, $foreignUid], '%_');
            checkUpgrade($candidates === [$uid] && $complete === [
                    $uid => ['uid' => $uid, 'title' => $title, 'href' => $href],
                ] && $provider->searchCandidateIds($lifecycleOwner, 'Закрытый текст', 50) === [],
                $module . ': раскрыты чужие данные или неразрешённые поля');

            $row = Core\ORM::fromTable($searchDb, $module, 'r')->where('r.uid', '=', $uid)
                ->where('r.user_id', '=', $lifecycleOwner);
            checkUpgrade($row->updateMatchingRows([$titleField => 'Новое название']) === 1
                && $provider->resolveSearchResults($lifecycleOwner, $candidates, '%_') === []
                && $provider->searchCandidateIds($lifecycleOwner, 'новое название', 50) === [$uid]
                && ($provider->resolveSearchResults($lifecycleOwner, $candidates, 'новое название')[$uid]['title'] ?? null)
                    === 'Новое название', $module . ': переименование не обновило прямую выдачу');
            if ($module === 'tasks') {
                checkUpgrade($row->updateMatchingRows(['archived_at' => '2026-01-01 00:00:00']) === 1
                    && $provider->resolveSearchResults($lifecycleOwner, $candidates) === []
                    && $row->updateMatchingRows(['archived_at' => null]) === 1,
                    'Tasks: в выдаче осталась архивная задача');
            }
            checkUpgrade($row->updateMatchingRows(['is_deleted' => 1]) === 1
                && $provider->resolveSearchResults($lifecycleOwner, $candidates) === []
                && $row->updateMatchingRows(['is_deleted' => 0]) === 1
                && isset($provider->resolveSearchResults($lifecycleOwner, $candidates)[$uid]),
                $module . ': запись не исчезла из корзины или не вернулась после восстановления');
            Core\ORM::fromTable($searchDb, 'user_roles', 'ur')
                ->where('ur.user_id', '=', $lifecycleOwner)->deleteMatchingRows();
            $assertRevoked(fn () => $provider->resolveSearchResults($lifecycleOwner, $candidates));
            $assertRevoked(fn () => $provider->searchCandidateIds($lifecycleOwner, 'Новое', 50));
            checkUpgrade($provider->searchCandidateIds($lifecycleOther, '%_', 50) === [$foreignUid],
                $module . ': отзыв затронул другого владельца');
        } finally {
            $searchDb->endTransaction(false);
        }
        checkUpgrade($provider->searchCandidateIds($lifecycleOwner, '%_', 50) === [],
            $module . ': откат оставил временные данные');
    }

    $events = new Modules\Calendar\Services\CalendarEventService($searchDb);
    $calendar = new Modules\Calendar\CalendarCapability(searchDb: $searchDb);
    $payload = ['title' => 'Исходный заголовок %_', 'description' => 'Скрытый текст',
        'location' => 'Скрытое место', 'starts_at' => '2026-12-01T10:00',
        'timezone' => 'UTC', 'all_day' => false, 'reminder_offsets' => []];
    $event = $events->createForUser($lifecycleOwner, $payload);
    $foreignEvent = $events->createForUser($lifecycleOther, $payload);
    $uid = $event['uid'];
    $candidates = $calendar->searchCandidateIds($lifecycleOwner, '%_', 50);
    $both = [$uid, $foreignEvent['uid']];
    checkUpgrade($candidates === [$uid]
        && $calendar->resolveSearchResults($lifecycleOwner, $both, '%_') === [
            $uid => ['uid' => $uid, 'title' => $payload['title'],
                'href' => Core\RouteTemplate::normalize('/calendar') . '?event=' . $uid],
        ] && $calendar->searchCandidateIds($lifecycleOwner, 'Скрытый текст', 50) === []
        && $calendar->searchCandidateIds($lifecycleOwner, 'Скрытое место', 50) === [],
        'Calendar: поиск раскрыл чужое событие, текст или место');
    $events->updateForUser($lifecycleOwner, $uid, ['title' => 'Новое название'] + $payload);
    checkUpgrade($calendar->resolveSearchResults($lifecycleOwner, $candidates, '%_') === []
        && $calendar->searchCandidateIds($lifecycleOwner, 'новое название', 50) === [$uid]
        && ($calendar->resolveSearchResults($lifecycleOwner, $candidates, 'новое название')[$uid]['title'] ?? null)
            === 'Новое название',
        'Calendar: после переименования поиск вернул неверное название');
    $searchDb->beginTransaction();
    try {
        Core\ORM::fromTable($searchDb, 'user_roles', 'ur')
            ->where('ur.user_id', '=', $lifecycleOwner)->deleteMatchingRows();
        $assertRevoked(fn () => $calendar->resolveSearchResults($lifecycleOwner, $candidates));
        $assertRevoked(fn () => $calendar->searchCandidateIds($lifecycleOwner, 'Новое', 50));
    } finally {
        $searchDb->endTransaction(false);
    }
    $events->cancelForUser($lifecycleOwner, $uid);
    checkUpgrade($calendar->resolveSearchResults($lifecycleOwner, $candidates) === []
        && $calendar->searchCandidateIds($lifecycleOwner, 'Новое', 50) === [],
        'Calendar: отменённое событие вернулось в поиск');

    // Files: недоступный предок должен скрыть даже сохранившуюся активную запись файла.
    require_once $root . '/modules/files/services/FileShareService.php';
    $fileSearch = new App\Services\FileShareService($searchDb);
    $searchDb->beginTransaction();
    try {
        $insertFile = static function (array $data) use ($searchDb, $lifecycleOwner): int {
            Core\ORM::insertRow($searchDb, 'user_files', $data + ['user_id' => $lifecycleOwner]);
            return (int) $searchDb->lastInsertId();
        };
        $rootFolder = $insertFile(['uid' => 'acl-search-root-13', 'name' => 'Корневая папка', 'type' => 'folder']);
        $nestedFolder = $insertFile(['uid' => 'acl-search-nested-13', 'name' => 'Вложенная папка',
            'type' => 'folder', 'parent_id' => $rootFolder]);
        $hiddenUid = 'acl-search-nested-file-13';
        $hiddenId = $insertFile(['uid' => $hiddenUid, 'name' => 'ACL поиск вложенный',
            'type' => 'file', 'extension' => 'txt', 'parent_id' => $nestedFolder]);
        $controlUid = 'acl-search-control-file-13';
        $insertFile(['uid' => $controlUid, 'name' => 'ACL поиск независимый',
            'type' => 'file', 'extension' => 'txt']);
        Core\ORM::insertRow($searchDb, 'user_files', ['uid' => 'acl-search-foreign-file-13',
            'name' => 'ACL поиск чужой', 'type' => 'file', 'user_id' => $lifecycleOther]);
        $fileCandidates = $fileSearch->searchCandidateIds($lifecycleOwner, 'ACL поиск', 50);
        $expectedHidden = ['uid' => $hiddenUid, 'title' => 'ACL поиск вложенный.txt',
            'href' => Core\RouteTemplate::normalize('/files') . '?file=' . $hiddenUid];
        $expectedControl = ['uid' => $controlUid, 'title' => 'ACL поиск независимый.txt',
            'href' => Core\RouteTemplate::normalize('/files') . '?file=' . $controlUid];
        $before = $fileSearch->resolveSearchResults($lifecycleOwner, $fileCandidates);
        checkUpgrade($fileCandidates === [$controlUid, $hiddenUid] && count($before) === 2
            && ($before[$hiddenUid] ?? null) === $expectedHidden
            && ($before[$controlUid] ?? null) === $expectedControl
            && $fileSearch->personalFileCard($lifecycleOwner, $hiddenUid) !== null,
            'Files не вернул исходные разрешённые метаданные');

        $rootRow = Core\ORM::fromTable($searchDb, 'user_files', 'f')
            ->where('f.id', '=', $rootFolder)->where('f.user_id', '=', $lifecycleOwner);
        checkUpgrade($rootRow->updateMatchingRows(['is_deleted' => 1]) === 1,
            'Не выполнено удаление верхней папки');
        checkUpgrade((int) $searchDb->fetchValue('SELECT is_deleted FROM user_files WHERE id=:id',
            [':id' => $hiddenId]) === 0, 'Сценарий должен сохранить активную запись дочернего файла');
        checkUpgrade($fileSearch->resolveSearchResults($lifecycleOwner, $fileCandidates) === [
                $controlUid => $expectedControl,
            ] && $fileSearch->searchCandidateIds($lifecycleOwner, 'ACL поиск', 50) === [$controlUid]
            && $fileSearch->personalFileCard($lifecycleOwner, $hiddenUid) === null,
            'Недоступный предок раскрыл название, ссылку или карточку файла');
        // Совпадения в недоступной папке новее видимых файлов и заполняют целый пакет.
        $searchWindowIds = [];
        foreach (['first', 'second'] as $label) {
            $searchWindowIds[] = $insertFile(['uid' => 'files-window-' . $label . '-13',
                'name' => 'Окно поиска %_ ' . $label, 'type' => 'file']);
        }
        $searchWindowIds[] = $insertFile(['uid' => 'files-window-control-13',
            'name' => 'Окно поиска ab без буквальных знаков', 'type' => 'file']);
        for ($i = 0; $i < 52; $i++) {
            $searchWindowIds[] = $insertFile(['uid' => 'files-window-hidden-' . $i,
                'name' => 'Окно поиска %_ скрыто', 'type' => 'file', 'parent_id' => $nestedFolder]);
        }
        checkUpgrade($fileSearch->searchCandidateIds($lifecycleOwner, 'Окно поиска %_', 1)
                === ['files-window-second-13']
            && $fileSearch->searchCandidateIds($lifecycleOwner, 'Окно поиска %_', 50)
                === ['files-window-second-13', 'files-window-first-13'],
            'Скрытые более новые совпадения не должны вытеснять видимые результаты прямого поиска');
        foreach ($searchWindowIds as $rowId) {
            checkUpgrade(Core\ORM::fromTable($searchDb, 'user_files', 'f')->where('f.id', '=', $rowId)
                ->where('f.user_id', '=', $lifecycleOwner)->deleteMatchingRows() === 1,
                'Не удалена временная фикстура узкого окна поиска Files');
        }

        checkUpgrade($rootRow->updateMatchingRows(['is_deleted' => 0]) === 1,
            'Не восстановлена верхняя папка');
        $restored = $fileSearch->resolveSearchResults($lifecycleOwner, $fileCandidates);
        checkUpgrade($fileSearch->searchCandidateIds($lifecycleOwner, 'ACL поиск', 50) === $fileCandidates
            && $restored == $before && $fileSearch->personalFileCard($lifecycleOwner, $hiddenUid) !== null,
            'Files не восстановил разрешённый доступ после восстановления папки');

        checkUpgrade(Core\ORM::fromTable($searchDb, 'user_files', 'f')->where('f.id', '=', $hiddenId)
            ->where('f.user_id', '=', $lifecycleOwner)->updateMatchingRows(['name' => 'Переименованный файл']) === 1
            && $fileSearch->resolveSearchResults($lifecycleOwner, [$hiddenUid], 'ACL поиск') === []
            && ($fileSearch->resolveSearchResults($lifecycleOwner, [$hiddenUid], 'переименованный')[$hiddenUid]['title']
                ?? null) === 'Переименованный файл.txt',
            'Files: поиск после переименования вернул неверное имя');
        Core\ORM::fromTable($searchDb, 'user_roles', 'ur')
            ->where('ur.user_id', '=', $lifecycleOwner)->deleteMatchingRows();
        $assertRevoked(fn () => $fileSearch->resolveSearchResults($lifecycleOwner, [$hiddenUid]));
        $assertRevoked(fn () => $fileSearch->searchCandidateIds($lifecycleOwner, 'переименованный', 50));
    } finally {
        $searchDb->endTransaction(false);
    }
    echo "Прямой поиск Notes, Tasks, Calendar и Files: актуальность, ACL и изоляция подтверждены\n";

    // Реальные писатели после отзыва права в другом соединении, без проекций.
    // Files открывает свою транзакцию: одноразовый hook снимает RR-снимок сразу
    // после BEGIN и проверяет блокировку непосредственно перед фиксацией.
    $writerPdo = new class(
        "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4",
        $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STATEMENT_CLASS => [Core\PrefixPDOStatement::class, [new Core\DatabasePrefix()]]],
    ) extends PDO {
        public ?Closure $afterBegin = null;
        public ?Closure $beforeCommit = null;

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return parent::prepare((new Core\DatabasePrefix())->sql($query), $options);
        }

        public function beginTransaction(): bool
        {
            $started = parent::beginTransaction();
            if ($started && $this->afterBegin !== null) {
                $callback = $this->afterBegin;
                $this->afterBegin = null;
                $callback();
            }
            return $started;
        }

        public function commit(): bool
        {
            if ($this->beforeCommit !== null) {
                $callback = $this->beforeCommit;
                $this->beforeCommit = null;
                $callback();
            }
            return parent::commit();
        }
    };
    $writerDb = Core\DatabaseManager::forConnection($writerPdo);
    $permissions = new App\Services\PermissionService($writerDb);
    // Вторая сессия использует уже открытое штатное соединение с тем же DBPREFIX.
    $lockTimeout = (int) $pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
    $oldKey = getenv('UNIQUE_KEY');
    $oldEnvKey = $_ENV['UNIQUE_KEY'] ?? null;
    $temporaryKey = bin2hex(random_bytes(32));
    putenv('UNIQUE_KEY=' . $temporaryKey);
    $_ENV['UNIQUE_KEY'] = $temporaryKey;
    $instance = new ReflectionProperty(Core\DatabaseManager::class, 'instance');
    $previousInstance = $instance->getValue();
    $instance->setValue(null, $writerDb);
    $actor = $roleId = 0;
    try {
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $actor = $makeOwner('3');
        $searchDb->execute("INSERT INTO roles(code,name) VALUES ('direct_search_writer_fixture','Writer fixture')");
        $roleId = (int) $searchDb->lastInsertId();
        $searchDb->execute('DELETE FROM user_roles WHERE user_id=:actor', [':actor' => $actor]);
        $searchDb->execute('INSERT INTO user_roles(user_id,role_id) VALUES (:actor,:role)',
            [':actor' => $actor, ':role' => $roleId]);
        $searchDb->execute("INSERT INTO user_files(uid,user_id,name,type) VALUES ('rr-files-write-13',:actor,'Исходный файл','file')",
            [':actor' => $actor]);
        $fileId = (int) $searchDb->lastInsertId();
        require_once $root . '/modules/notes/NotesCapability.php';
        require_once $root . '/modules/tasks/TasksCapability.php';
        require_once $root . '/modules/files/services/FileLifecycleService.php';
        $notesWrite = new Modules\Notes\NotesCapability();
        $tasksWrite = new Modules\Tasks\TasksCapability($writerDb);
        $filesWrite = new App\Services\FileLifecycleService($writerDb);
        foreach ([
            ['notes.use', 'notes', fn () => $notesWrite->createWorkspaceNote($actor, 'Контроль Notes', 'Фикстура'), 'notename'],
            ['tasks.use', 'tasks', fn () => $tasksWrite->createWorkspaceTask($actor, 'Контроль Tasks', 'Фикстура'), 'title'],
            ['files.use', 'user_files', fn () => $filesWrite->renamePersonalItem($actor, $fileId, 'Контроль Files'), 'name'],
        ] as [$permission, $table, $operation, $titleField]) {
            $id = (int) $searchDb->fetchValue('SELECT id FROM permissions WHERE code=:code', [':code' => $permission]);
            checkUpgrade($id > 0, 'Нет зарегистрированного права: ' . $permission);
            $params = [':role' => $roleId, ':permission' => $id];
            $grant = static fn () => $searchDb->execute(
                'INSERT INTO role_permissions(role_id,permission_id) VALUES (:role,:permission)', $params);
            $revoke = static fn () => $searchDb->execute(
                'DELETE FROM role_permissions WHERE role_id=:role AND permission_id=:permission', $params);
            $rows = static fn () => $searchDb->fetchAll("SELECT * FROM {$table} WHERE user_id=:actor ORDER BY id",
                [':actor' => $actor]);
            checkUpgrade($grant() === 1, 'Не выдано право: ' . $permission);
            $before = $rows();
            $runWriter = static function () use ($writerPdo, $writerDb, $table, $operation): void {
                $writerPdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                if ($table === 'user_files') {
                    $operation(); // FileLifecycleService управляет BEGIN/COMMIT сам.
                    return;
                }
                checkUpgrade($writerDb->beginTransaction(), 'Не открыта транзакция писателя');
                try {
                    $operation();
                    $writerDb->endTransaction(true);
                } finally {
                    $writerDb->endTransaction(false);
                }
            };
            $writerPdo->afterBegin = static function () use ($permissions, $actor, $permission, $searchDb, $revoke): void {
                checkUpgrade($permissions->hasPermission($actor, $permission), 'В исходном снимке нет права: ' . $permission);
                checkUpgrade($searchDb->beginTransaction(), 'Не начата транзакция отзыва');
                try {
                    checkUpgrade($revoke() === 1, 'Не отозвано право: ' . $permission);
                    $searchDb->endTransaction(true);
                } finally {
                    $searchDb->endTransaction(false);
                }
                checkUpgrade($permissions->hasPermission($actor, $permission), 'Прежний RR-снимок не воспроизведён: ' . $permission);
            };
            $assertRevoked($runWriter);
            checkUpgrade($writerPdo->afterBegin === null && !$writerPdo->inTransaction()
                && !$pdo->inTransaction() && $rows() === $before && !$permissions->hasPermission($actor, $permission),
                'Отказ изменил источник или оставил незакрытую транзакцию: ' . $permission);
            checkUpgrade($grant() === 1, 'После отказа осталась блокировка права: ' . $permission);

            $writerPdo->beforeCommit = static function () use ($searchDb, $revoke, $rows, $before, $permission): void {
                checkUpgrade($rows() === $before, 'Изменение видимо до COMMIT: ' . $permission);
                checkUpgrade($searchDb->beginTransaction(), 'Не начата попытка отзыва');
                try {
                    $revoke();
                    checkUpgrade(false, 'Отзыв обошёл блокировку записи: ' . $permission);
                } catch (PDOException $error) {
                    checkUpgrade((int) ($error->errorInfo[1] ?? 0) === 1205,
                        'Ожидался таймаут блокировки второго соединения: ' . $permission);
                } finally {
                    $searchDb->endTransaction(false);
                }
            };
            $runWriter();
            $after = $rows();
            $expectedCount = count($before) + ($table === 'user_files' ? 0 : 1);
            checkUpgrade($writerPdo->beforeCommit === null && !$writerPdo->inTransaction()
                && !$pdo->inTransaction() && count($after) === $expectedCount
                && str_starts_with((string) ($after[array_key_last($after)][$titleField] ?? ''), 'Контроль')
                && $revoke() === 1 && !$permissions->hasPermission($actor, $permission),
                'Запись не зафиксирована или отзыв не освободился после COMMIT: ' . $permission);
            echo "Конкурентный отзыв {$permission}: RR, 403, атомарность, блокировка до COMMIT и освобождение — OK\n";
        }
    } finally {
        if ($writerPdo->inTransaction()) $writerPdo->rollBack();
        $searchDb->endTransaction(false);
        $instance->setValue(null, $previousInstance);
        if ($actor > 0) $searchDb->execute('DELETE FROM users WHERE id=:id', [':id' => $actor]);
        if ($roleId > 0) $searchDb->execute('DELETE FROM roles WHERE id=:id', [':id' => $roleId]);
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . $lockTimeout);
        putenv($oldKey === false ? 'UNIQUE_KEY' : 'UNIQUE_KEY=' . $oldKey);
        if ($oldEnvKey === null) unset($_ENV['UNIQUE_KEY']);
        else $_ENV['UNIQUE_KEY'] = $oldEnvKey;
    }

    // Поддерживаем прежние установки: старые производные строки не входят в поиск,
    // но при обезличивании владельца обязаны исчезнуть, включая откат при отказе.
    checkUpgrade($searchDb->beginTransaction(), 'Не началась транзакция фикстуры старых таблиц поиска');
    try {
        foreach ([$lifecycleOwner => $uid, $lifecycleOther => $foreignEvent['uid']] as $ownerId => $resourceUid) {
            Core\ORM::insertRow($searchDb, 'workspace_search_generation_state', [
                'owner_user_id' => $ownerId, 'module_id' => 'calendar', 'revision' => 1,
                'published_generation' => 7, 'published_revision' => 1,
            ]);
            Core\ORM::insertRow($searchDb, 'workspace_search_metadata', [
                'owner_user_id' => $ownerId, 'module_id' => 'calendar', 'generation' => 7,
                'resource_uid' => $resourceUid, 'title' => 'Устаревшая служебная копия',
                'source_fingerprint' => str_repeat('0', 32),
            ]);
        }
        $searchDb->endTransaction(true);
    } finally {
        $searchDb->endTransaction(false);
    }
    $legacy = static fn (int $ownerId): array => array_map(
        static fn (string $table): array => Core\ORM::fromTable($searchDb, $table, 'legacy')
            ->where('legacy.owner_user_id', '=', $ownerId)->rows(),
        ['workspace_search_generation_state', 'workspace_search_metadata'],
    );
    $independentLegacy = $legacy($lifecycleOwner);
    $targetLegacy = $legacy($lifecycleOther);
    checkUpgrade(count($independentLegacy[0]) === 1 && count($independentLegacy[1]) === 1
        && count($targetLegacy[0]) === 1 && count($targetLegacy[1]) === 1
        && $calendar->searchCandidateIds($lifecycleOther, 'Устаревшая служебная копия', 50) === []
        && $calendar->searchCandidateIds($lifecycleOther, '%_', 50) === [$foreignEvent['uid']],
        'Прямой поиск прочитал старую проекцию вместо источника');
    $searchDb->execute("UPDATE users SET is_active=0, account_status='inactive',
        deletion_requested_at='2026-01-01 00:00:00', purge_after='2026-01-02 00:00:00' WHERE id=:id",
        [':id' => $lifecycleOther]);
    $previousPrivatePath = getenv('PRIVATE_STORAGE_PATH');
    putenv('PRIVATE_STORAGE_PATH=' . $storage);
    $purgeTrigger = $prefix . 'search_purge_rollback_probe';
    $purgeTriggerCreated = false;
    try {
        $retention = new App\Services\RetentionService($searchDb, $root);
        $raw->query('CREATE TRIGGER ' . chr(96) . $purgeTrigger . chr(96)
            . ' BEFORE DELETE ON ' . chr(96) . $prefix . 'workspace_search_metadata' . chr(96)
            . " FOR EACH ROW BEGIN IF OLD.owner_user_id=" . (int) $lifecycleOther
            . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='search purge rollback probe'; END IF; END");
        $purgeTriggerCreated = true;
        $failure = $retention->purgeScheduledAccounts(1);
        checkUpgrade($failure['accounts_failed'] === 1 && $failure['accounts_purged'] === 0
            && $searchDb->fetchValue('SELECT anonymized_at FROM users WHERE id=:id', [':id' => $lifecycleOther]) === null
            && $legacy($lifecycleOther) === $targetLegacy && $legacy($lifecycleOwner) === $independentLegacy,
            'Сбой очистки устаревших строк не откатил обезличивание');
        $raw->query('DROP TRIGGER ' . chr(96) . $purgeTrigger . chr(96));
        $purgeTriggerCreated = false;
        $purged = $retention->purgeScheduledAccounts(1);
        checkUpgrade($purged['accounts_purged'] === 1 && $purged['accounts_failed'] === 0
            && $searchDb->fetchValue('SELECT anonymized_at FROM users WHERE id=:id', [':id' => $lifecycleOther]) !== null
            && $legacy($lifecycleOther) === [[], []] && $legacy($lifecycleOwner) === $independentLegacy
            && $searchDb->fetchValue('SELECT uid FROM calendar_events WHERE uid=:uid', [':uid' => $foreignEvent['uid']])
                === $foreignEvent['uid']
            && $retention->purgeScheduledAccounts(1)['accounts_purged'] === 0,
            'Обезличивание не удалило исключительно устаревшие производные данные нужного владельца');
    } finally {
        if ($purgeTriggerCreated) $raw->query('DROP TRIGGER ' . chr(96) . $purgeTrigger . chr(96));
        putenv($previousPrivatePath === false ? 'PRIVATE_STORAGE_PATH' : 'PRIVATE_STORAGE_PATH=' . $previousPrivatePath);
    }
} finally {
    foreach ([$lifecycleOwner, $lifecycleOther] as $userId) {
        if ($userId > 0) $searchDb->execute('DELETE FROM users WHERE id = :id', [':id' => $userId]);
    }
}
checkUpgrade(snapshotDatabase($raw, ignoreAutoIncrement: true) === $searchBaseline
    && $triggersByName($readTriggers($raw)) === $verifiedTriggers, 'Проверка оставила временные данные или триггер');
echo 'Подтверждены неизменность ' . count($names) . ' SQL-файлов, ' . count($sourceOwnership->moduleIds())
    . ' модулей, проверка копии, подготовка журнала и повтор без изменения '
    . count($tracked) . ' таблиц и файла; DBPREFIX=' . ($prefix === '' ? 'пустой' : $prefix) . PHP_EOL;
