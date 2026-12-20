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

function profileWorkspaceSearch(PDO $pdo, Core\DatabaseManager $indexDb, int $owner,
    Core\WorkspaceSearchProvider $directSearch, Core\WorkspaceSearchProvider $indexedSearch,
    callable $probe, array $terms, array $fallbackCases): array
{
    // SHOW STATUS выполняется вне таймера и не увеличивает Com_select.
    $selectCount = static function () use ($pdo): int {
        $stmt = $pdo->query("SHOW SESSION STATUS LIKE 'Com_select'");
        $value = $stmt->fetchColumn(1);
        $stmt->closeCursor();
        checkUpgrade(is_numeric($value), 'Не доступен счётчик SELECT соединения');
        return (int) $value;
    };
    $percentile = static function (array $samples, float $p): float {
        sort($samples, SORT_NUMERIC);
        return round($samples[(int) ceil(count($samples) * $p) - 1], 3);
    };
    $profileSearch = static function ($provider, string $query, int $limit) use ($owner): array {
        $ids = $provider->searchCandidateIds($owner, $query, $limit);
        $resolved = $ids === [] ? [] : $provider->resolveSearchResults($owner, $ids);
        $ordered = [];
        foreach ($ids as $id) {
            checkUpgrade(isset($resolved[$id]), 'Кандидат потерян при разрешении');
            $ordered[] = $resolved[$id];
        }
        return $ordered;
    };
    $profileResults = [];
    foreach ($terms as $case => $term) {
        foreach ([1, 50] as $limit) {
            $reference = $profileSearch($directSearch, $term, $limit);
            $freshRows = $probe($term, $limit);
            $fallback = in_array($case, $fallbackCases, true);
            checkUpgrade($fallback ? $freshRows === null
                : is_array($freshRows) && array_column($freshRows, 'uid') === array_column($reference, 'uid'),
                'Профиль не подтвердил ожидаемый путь поиска');
            checkUpgrade(count(array_unique(array_column($reference, 'uid'))) === count($reference),
                'Дубли в контрольной выдаче');
            $samples = ['direct' => [], 'indexed' => []];
            $sql = $orm = $samples;
            $providers = ['direct' => $directSearch, 'indexed' => $indexedSearch];
            for ($sample = -4; $sample < 30; $sample++) {
                $order = $sample % 2 === 0 ? ['direct', 'indexed'] : ['indexed', 'direct'];
                foreach ($order as $mode) {
                    $beforeSelect = $selectCount();
                    $beforeOrm = Core\ORM::getQueryStats();
                    $started = hrtime(true);
                    $actual = $profileSearch($providers[$mode], $term, $limit);
                    $elapsed = (hrtime(true) - $started) / 1e6;
                    $ormDelta = Core\ORM::getQueryStats() - $beforeOrm;
                    $selectDelta = $selectCount() - $beforeSelect;
                    checkUpgrade($actual === $reference && !$indexDb->inTransaction(),
                        'Расхождение результатов или незакрытая транзакция в профиле');
                    if ($sample < 0) continue;
                    $samples[$mode][] = $elapsed;
                    $sql[$mode][] = $selectDelta;
                    $orm[$mode][] = $ormDelta;
                }
            }
            $row = ['case' => $case, 'limit' => $limit, 'results' => count($reference), 'samples' => 30,
                'indexed_path' => $fallback ? 'direct_fallback' : 'bounded_index'];
            foreach (['direct', 'indexed'] as $mode) {
                checkUpgrade(min($sql[$mode]) === max($sql[$mode]) && min($orm[$mode]) === max($orm[$mode]),
                    'Нестабильное число SQL/ORM обращений в неизменном наборе');
                $row[$mode] = ['p50_ms' => $percentile($samples[$mode], 0.50),
                    'p95_ms' => $percentile($samples[$mode], 0.95),
                    'selects' => max($sql[$mode]), 'orm_queries' => max($orm[$mode])];
            }
            // Порог диагностический; шум CI не должен ломать функциональный тест.
            $row['regression'] = $row['indexed']['p95_ms'] > max(
                $row['direct']['p95_ms'] * 1.25, $row['direct']['p95_ms'] + 1.0);
            $profileResults[$case][$limit] = $row;
        }
    }
    foreach ($profileResults as $case => $limits) {
        foreach (['direct', 'indexed'] as $mode) {
            checkUpgrade($limits[1][$mode]['selects'] === $limits[50][$mode]['selects']
                && $limits[1][$mode]['orm_queries'] === $limits[50][$mode]['orm_queries'],
                'Рост числа запросов при увеличении LIMIT: ' . $case . '/' . $mode);
        }
    }
    return array_merge(...array_map('array_values', array_values($profileResults)));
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
// Репетиция проекции только на одноразовых данных: миграция сама ничего не индексирует.
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/core/ORM.php';
require_once $root . '/core/RuntimeAutoloader.php';
Core\RuntimeAutoloader::register($root);
require $root . '/modules/calendar/runtime.php';
$pdo = (new InstallerDatabaseService())->connect($host, $port, $dbName, $user, $password);
$indexDb = Core\DatabaseManager::forConnection($pdo);
$projectionBaseline = snapshotDatabase($raw, ignoreAutoIncrement: true);
$calendar = new Modules\Calendar\CalendarCapability();
try {
    $calendar->seedSearchMetadataRange($indexDb, 1, 2, 0, 1);
    checkUpgrade(false, 'Заполнение допустили вне транзакции');
} catch (LogicException) {
    // Даже пустой диапазон требует транзакцию вызывающего кода.
}
try {
    $calendar->reconcileSearchMetadataDraftPage($indexDb, 1, 2);
    checkUpgrade(false, 'Сверка страницы допустила запись вне транзакции');
} catch (LogicException) {
    // Граница курсора относится к транзакции вызывающего кода.
}
$indexDb->beginTransaction();
try {
    $fixture = $indexDb->fetchOne('SELECT id FROM users WHERE username = :username', [':username' => 'upgrade_13']);
    $owner = (int) ($fixture['id'] ?? 0);
    $activeUid = '00000000-0000-4000-8000-000000001301';
    checkUpgrade($owner > 0, 'Нет владельца стендового события');

    $stateRow = static fn (): array => Core\ORM::fromTable($indexDb, 'workspace_search_generation_state', 's',
        's.revision', 's.published_generation', 's.published_revision')
        ->where('s.owner_user_id', '=', $owner)->where('s.module_id', '=', 'calendar')->firstRow() ?? [];
    Core\ORM::insertRow($indexDb, 'workspace_search_generation_state', [
        'owner_user_id' => $owner, 'module_id' => 'calendar',
    ]);
    $state = $stateRow();
    checkUpgrade((int) $state['revision'] === 0 && $state['published_generation'] === null
        && $state['published_revision'] === null, 'Новое состояние не должно публиковать индекс');
    foreach ([
        ['published_generation' => 1, 'published_revision' => null],
        ['published_generation' => null, 'published_revision' => 0],
        ['published_generation' => 0, 'published_revision' => 0],
        ['published_generation' => 1, 'published_revision' => 1],
    ] as $invalid) {
        try {
            $indexDb->execute('UPDATE workspace_search_generation_state SET published_generation = :generation, published_revision = :revision
                WHERE owner_user_id = :owner AND module_id = :module',
                [':generation' => $invalid['published_generation'], ':revision' => $invalid['published_revision'],
                    ':owner' => $owner, ':module' => 'calendar']);
            checkUpgrade(false, 'Схема приняла недопустимое состояние публикации');
        } catch (PDOException) {
            // Ограничение БД запрещает неполную или опережающую публикацию.
        }
        checkUpgrade($stateRow() === $state, 'Отклонённая публикация изменила состояние');
    }
    $indexDb->execute('UPDATE workspace_search_generation_state SET revision = 2, published_generation = 1, published_revision = 1
        WHERE owner_user_id = :owner AND module_id = :module', [':owner' => $owner, ':module' => 'calendar']);
    $state = $stateRow();
    checkUpgrade((int) $state['revision'] === 2 && (int) $state['published_generation'] === 1
        && (int) $state['published_revision'] === 1, 'Схема не сохраняет явно устаревшее поколение');
    Core\ORM::fromTable($indexDb, 'workspace_search_generation_state', 's', 's.owner_user_id')
        ->where('s.owner_user_id', '=', $owner)->where('s.module_id', '=', 'calendar')->deleteMatchingRows();

    $indexDb->execute("INSERT INTO users (uid,username,email,password_hash) VALUES
        ('00000000-0000-4000-8000-000000001340','index_13_other','index13@example.test','fixture')");
    $other = (int) $indexDb->lastInsertId();
    $indexDb->execute("INSERT INTO calendar_events
        (uid, owner_user_id, title, description, location, starts_at_utc, status)
        VALUES ('00000000-0000-4000-8000-000000001341', :owner, 'Отменённое', 'Не копировать', 'Не копировать', '2026-11-30 10:00:00', 'cancelled'),
               ('00000000-0000-4000-8000-000000001342', :other, 'Чужое', 'Не копировать', 'Не копировать', '2026-11-30 10:00:00', 'active')",
        [':owner' => $owner, ':other' => $other]);
    try {
        Core\ORM::fromTable($indexDb, 'workspace_search_metadata', 'i')->deleteMatchingRows();
        checkUpgrade(false, 'ORM разрешил удаление без ограничения');
    } catch (LogicException) {
        // Явная область обязательна даже внутри транзакции.
    }
    checkUpgrade($calendar->refreshSearchMetadata($indexDb, $other, $activeUid, 1) === 'unchanged',
        'Чужое событие попало в проекцию');
    checkUpgrade($calendar->refreshSearchMetadata($indexDb, $owner, '00000000-0000-4000-8000-000000001341', 1) === 'unchanged',
        'Отменённое событие попало в проекцию');
    checkUpgrade($calendar->refreshSearchMetadata($indexDb, $owner, $activeUid, 1) === 'written'
        && $calendar->refreshSearchMetadata($indexDb, $owner, $activeUid, 1) === 'unchanged',
        'Пробный повтор неидемпотентен');
    $candidates = static fn (int $actor, string $query = 'быт'): array =>
        Core\ORM::fromTable($indexDb, 'workspace_search_metadata', 'i', 'i.resource_uid')
            ->where('i.owner_user_id', '=', $actor)->where('i.module_id', '=', 'calendar')->where('i.generation', '=', 1)
            ->whereContainsLiteral('i.title', $query)->limit(50)->rows();
    checkUpgrade($candidates($owner) === [['resource_uid' => $activeUid]] && $candidates($other) === [],
        'Кандидаты индекса выходят за пределы владельца');
    $indexDb->execute('UPDATE calendar_events SET title = :title WHERE uid = :uid',
        [':title' => 'Новый %_ заголовок', ':uid' => $activeUid]);
    checkUpgrade($calendar->refreshSearchMetadata($indexDb, $owner, $activeUid, 1) === 'written'
        && $candidates($owner) === [] && $candidates($owner, '%_') === [['resource_uid' => $activeUid]],
        'Проекция не обновила переименованное событие');
    $indexDb->execute("UPDATE calendar_events SET status = 'cancelled' WHERE uid = :uid", [':uid' => $activeUid]);
    checkUpgrade($calendar->refreshSearchMetadata($indexDb, $owner, $activeUid, 1) === 'removed'
        && $calendar->refreshSearchMetadata($indexDb, $owner, $activeUid, 1) === 'unchanged'
        && $candidates($owner, '%_') === [], 'Повтор отмены не очистил проекцию');
    $indexDb->execute("UPDATE calendar_events SET status = 'active' WHERE uid = :uid", [':uid' => $activeUid]);
    checkUpgrade($calendar->refreshSearchMetadata($indexDb, $owner, $activeUid, 1) === 'written', 'Проекция не восстановилась');
    $firstId = (int) $indexDb->fetchOne('SELECT id FROM calendar_events WHERE uid = :uid',
        [':uid' => $activeUid])['id'];
    $secondUid = '00000000-0000-4000-8000-000000001343';
    $indexDb->execute("INSERT INTO calendar_events
        (uid, owner_user_id, title, description, location, starts_at_utc, status)
        VALUES (:uid, :owner, 'Второе окно', 'Закрыто', 'Закрыто', '2026-12-01 10:00:00', 'active')",
        [':uid' => $secondUid, ':owner' => $owner]);
    $secondId = (int) $indexDb->lastInsertId();
    foreach ([[0, 51], [1, 1], [-1, 1]] as [$after, $through]) {
        try {
            $calendar->seedSearchMetadataRange($indexDb, $owner, 2, $after, $through);
            checkUpgrade(false, 'Допустили неверные границы заполнения');
        } catch (InvalidArgumentException) {
            // Ограничиваем ширину диапазона, а не только число возвращённых строк.
        }
    }
    $batchUids = static function (int $actor) use ($indexDb): array {
        return array_column(Core\ORM::fromTable($indexDb, 'workspace_search_metadata', 'i', 'i.resource_uid')
            ->where('i.owner_user_id', '=', $actor)->where('i.generation', '=', 2)
            ->orderBy('i.resource_uid', 'ASC')->rows(), 'resource_uid');
    };
    $batchRevision = static fn (): int => (int) (Core\ORM::fromTable($indexDb, 'workspace_search_generation_state', 's', 's.revision')
        ->where('s.owner_user_id', '=', $owner)->where('s.module_id', '=', 'calendar')->firstRow()['revision'] ?? 0);
    $beforeSeed = $batchRevision();
    try {
        Core\ORM::fromTable($indexDb, 'workspace_search_generation_state', 's')->updateMatchingRows(['revision' => 0]);
        checkUpgrade(false, 'ORM разрешил обновление без ограничения');
    } catch (LogicException) {
        // Явная область обязательна и для UPDATE.
    }
    checkUpgrade($calendar->seedSearchMetadataRange($indexDb, $owner, 2, $firstId - 1, $firstId)
            === ['written' => 1, 'removed' => 0, 'unchanged' => 0]
        && $batchUids($owner) === [$activeUid], 'Первое окно пропустило границу или включило следующее');
    checkUpgrade($calendar->seedSearchMetadataRange($indexDb, $owner, 2, $firstId, $secondId)
            === ['written' => 1, 'removed' => 0, 'unchanged' => 1]
        && $batchUids($owner) === [$activeUid, $secondUid] && $batchUids($other) === [],
        'Второе окно пропустило событие или включило отменённое/чужое');
    checkUpgrade($calendar->seedSearchMetadataRange($indexDb, $owner, 2, $firstId, $secondId)
            === ['written' => 0, 'removed' => 0, 'unchanged' => 2],
        'Повтор второго окна изменил проекцию');
    checkUpgrade($batchRevision() === $beforeSeed + 2, 'Пакетное заполнение или повтор неверно изменили ревизию');
    checkUpgrade($calendar->verifySearchMetadataDraft($indexDb, $owner, 2) === 'matched'
        && $calendar->verifySearchMetadataDraft($indexDb, $owner, 1) === 'different'
        && $calendar->verifySearchMetadataDraft($indexDb, $other, 2) === 'different',
        'Сверка пропустила отсутствие записи в другом поколении или области');
    // Повреждённая исходная запись и совпадающий отпечаток не делают проекцию корректной.
    $invalidSearchUid = '00000000-0000-4000-8000-00000000zzzz';
    $invalidSearchTitle = 'Повреждённый UID';
    Core\ORM::insertRow($indexDb, 'calendar_events', [
        'uid' => $invalidSearchUid, 'owner_user_id' => $owner, 'title' => $invalidSearchTitle,
        'starts_at_utc' => '2026-12-01 10:00:00', 'status' => 'active',
    ]);
    Core\ORM::insertRow($indexDb, 'workspace_search_metadata', [
        'owner_user_id' => $owner, 'module_id' => 'calendar', 'generation' => 2,
        'resource_uid' => $invalidSearchUid, 'title' => $invalidSearchTitle,
        'source_fingerprint' => hash('sha256', $invalidSearchUid . ':' . $invalidSearchTitle, true),
    ]);
    checkUpgrade($calendar->verifySearchMetadataDraft($indexDb, $owner, 2) === 'different',
        'Сверка приняла совпадающий черновик с повреждённым UID');
    Core\ORM::fromTable($indexDb, 'workspace_search_metadata', 'i', 'i.resource_uid')
        ->where('i.owner_user_id', '=', $owner)->where('i.module_id', '=', 'calendar')
        ->where('i.generation', '=', 2)->where('i.resource_uid', '=', $invalidSearchUid)->deleteMatchingRows();
    Core\ORM::fromTable($indexDb, 'calendar_events', 'e', 'e.uid')
        ->where('e.owner_user_id', '=', $owner)->where('e.uid', '=', $invalidSearchUid)->deleteMatchingRows();
    checkUpgrade($calendar->verifySearchMetadataDraft($indexDb, $owner, 2) === 'matched',
        'После удаления повреждённой записи корректная проекция не принята');
    $indexDb->execute('UPDATE calendar_events SET title = :title WHERE uid = :uid',
        [':title' => 'второе окно', ':uid' => $secondUid]);
    checkUpgrade($calendar->verifySearchMetadataDraft($indexDb, $owner, 2) === 'different',
        'Сверка не увидела изменение регистра заголовка');
    checkUpgrade($calendar->refreshSearchMetadata($indexDb, $owner, $secondUid, 2) === 'written'
        && $calendar->verifySearchMetadataDraft($indexDb, $owner, 2) === 'matched',
        'Сверка не приняла обновлённый заголовок');
    $indexDb->execute('UPDATE workspace_search_metadata SET source_fingerprint = :bad WHERE resource_uid = :uid AND generation = 2',
        [':bad' => str_repeat('0', 32), ':uid' => $secondUid]);
    checkUpgrade($calendar->verifySearchMetadataDraft($indexDb, $owner, 2) === 'different',
        'Сверка пропустила неправильный отпечаток');
    $indexDb->execute("UPDATE calendar_events SET status = 'cancelled' WHERE uid = :uid", [':uid' => $secondUid]);
    checkUpgrade($calendar->verifySearchMetadataDraft($indexDb, $owner, 2) === 'different',
        'Сверка пропустила отменённую запись в черновике');
    checkUpgrade($calendar->seedSearchMetadataRange($indexDb, $owner, 2, $firstId, $secondId)
            === ['written' => 0, 'removed' => 1, 'unchanged' => 1]
        && $batchUids($owner) === [$activeUid] && $candidates($owner, '%_') === [['resource_uid' => $activeUid]],
        'Повтор после отмены не очистил только черновое поколение');
    checkUpgrade($calendar->verifySearchMetadataDraft($indexDb, $owner, 2) === 'matched',
        'После очистки черновик не сошёлся');
    $indexDb->execute('DELETE FROM calendar_events WHERE uid = :uid', [':uid' => $activeUid]);
    checkUpgrade($calendar->verifySearchMetadataDraft($indexDb, $owner, 2) === 'different'
        && $calendar->refreshSearchMetadata($indexDb, $owner, $activeUid, 2) === 'removed'
        && $calendar->verifySearchMetadataDraft($indexDb, $owner, 2) === 'matched',
        'Сверка двух пустых наборов или удалённой цели не сработала');
    $indexDb->execute("UPDATE calendar_events SET status = 'active' WHERE uid = :uid", [':uid' => $secondUid]);
    $orphan = static fn (int $i): string => sprintf('00000000-0000-4000-8000-%012d', 1500 + $i);
    $addDraft = static function (int $actor, int $generation, string $uid) use ($indexDb): void {
        Core\ORM::insertRow($indexDb, 'workspace_search_metadata', [
            'owner_user_id' => $actor, 'module_id' => 'calendar', 'generation' => $generation,
            'resource_uid' => $uid, 'title' => 'Старый заголовок', 'source_fingerprint' => str_repeat('0', 32),
        ]);
    };
    for ($i = 1; $i <= 52; $i++) {
        $addDraft($owner, 3, $orphan($i));
    }
    // Старый заголовок своего события и след чужого события в черновике владельца.
    $otherUid = '00000000-0000-4000-8000-000000001342';
    $addDraft($owner, 3, $secondUid);
    $addDraft($owner, 3, $otherUid);
    $addDraft($owner, 4, $orphan(1));
    checkUpgrade($calendar->refreshSearchMetadata($indexDb, $other, $otherUid, 3) === 'written',
        'Не удалось создать проекцию второго владельца');
    checkUpgrade($calendar->verifySearchMetadataDraft($indexDb, $owner, 3) === 'different',
        'Не обнаружены устаревшие строки в черновике наполнения');
    $beforeSweep = $batchRevision();
    $page = $calendar->reconcileSearchMetadataDraftPage($indexDb, $owner, 3);
    checkUpgrade($page === ['written' => 1, 'removed' => 49, 'unchanged' => 0, 'next' => $orphan(48)],
        'Сверка не остановилась на 50 строках или не сохранила курсор при удалении');
    checkUpgrade($calendar->reconcileSearchMetadataDraftPage($indexDb, $owner, 3, $page['next'])
            === ['written' => 0, 'removed' => 4, 'unchanged' => 0, 'next' => null]
        && $calendar->reconcileSearchMetadataDraftPage($indexDb, $owner, 3)
            === ['written' => 0, 'removed' => 0, 'unchanged' => 1, 'next' => null],
        'Сверка пропустила хвост или повтор изменил черновик');
    checkUpgrade($batchRevision() === $beforeSweep + 2, 'Пакетная сверка или повтор неверно изменили ревизию');
    checkUpgrade($calendar->verifySearchMetadataDraft($indexDb, $owner, 3) === 'matched'
        && $calendar->verifySearchMetadataDraft($indexDb, $other, 3) === 'matched'
        && (int) $indexDb->fetchValue('SELECT COUNT(*) FROM workspace_search_metadata WHERE owner_user_id = :owner AND generation = 4',
            [':owner' => $owner]) === 1,
        'Сверка изменила чужую область, соседнее поколение или не сошлась с источником');
    try {
        $calendar->reconcileSearchMetadataDraftPage($indexDb, $owner, 3, str_repeat('a', 129));
        checkUpgrade(false, 'Сверка допустила курсор длиннее ключа');
    } catch (InvalidArgumentException) {
        // Курсор не может выйти за ширину ключа проекции.
    }
    $init = $calendar->advanceSearchMetadataDraft($indexDb, $owner, 5, []);
    $countDraft = static fn (): int => (int) $indexDb->fetchValue(
        'SELECT COUNT(*) FROM workspace_search_metadata WHERE owner_user_id = :owner AND generation = 5',
        [':owner' => $owner]
    );
    checkUpgrade($init === ['state' => ['phase' => 'seed', 'through' => $secondId, 'after' => 0], 'verification' => null]
        && $countDraft() === 0, 'Начальное состояние черновика не должно записывать строки');
    $step = $calendar->advanceSearchMetadataDraft($indexDb, $owner, 5, $init['state']);
    checkUpgrade($step['state']['after'] === $secondId && $countDraft() === 1
        && $calendar->advanceSearchMetadataDraft($indexDb, $owner, 5, $init['state']) === $step && $countDraft() === 1,
        'Повтор сохранённого шага изменил курсор или число строк');
    $next = $calendar->advanceSearchMetadataDraft($indexDb, $owner, 5, $step['state']);
    checkUpgrade($next === ['state' => ['phase' => 'sweep', 'after' => null], 'verification' => null],
        'Заполнение не перешло к проверке старых строк');
    $verify = $calendar->advanceSearchMetadataDraft($indexDb, $owner, 5, $next['state']);
    checkUpgrade($verify === ['state' => ['phase' => 'verify'], 'verification' => null]
        && $calendar->advanceSearchMetadataDraft($indexDb, $owner, 5, $verify['state'])['verification'] === 'matched',
        'Сверка не завершила проход восстановления');
    $indexDb->execute("UPDATE calendar_events SET title = 'Записано позже' WHERE uid = :uid", [':uid' => $secondUid]);
    checkUpgrade($calendar->advanceSearchMetadataDraft($indexDb, $owner, 5, $verify['state'])['verification'] === 'different',
        'Результат сверки сохранился после изменения источника');
    $values = [];
    for ($i = 1; $i <= 501; $i++) {
        $uid = sprintf('00000000-0000-4000-8000-%012d', 2000 + $i);
        $values[] = "('$uid', " . $owner . ", 'Много событий', '2026-12-01 10:00:00', 'active')";
    }
    $indexDb->execute('INSERT INTO calendar_events (uid,owner_user_id,title,starts_at_utc,status) VALUES ' . implode(',', $values));
    checkUpgrade($calendar->verifySearchMetadataDraft($indexDb, $owner, 2) === 'too_large',
        'Сверка приняла результат сверх ограничения');
    $indexDb->execute('UPDATE users SET is_active = 0 WHERE id = :id', [':id' => $owner]);
    try {
        $calendar->refreshSearchMetadata($indexDb, $owner, $activeUid, 2);
        checkUpgrade(false, 'Неактивный пользователь не должен изменять проекцию');
    } catch (DomainException $error) {
        checkUpgrade($error->getCode() === 403, 'Отзыв права проверен некорректно');
    }
    try {
        $calendar->seedSearchMetadataRange($indexDb, $owner, 2, $secondId, $secondId + 1);
        checkUpgrade(false, 'Допустили пользователя без права к пустому окну');
    } catch (DomainException $error) {
        checkUpgrade($error->getCode() === 403, 'Заполнение не проверило доступ');
    }
    try {
        $calendar->verifySearchMetadataDraft($indexDb, $owner, 2);
        checkUpgrade(false, 'Сверку допустили после отзыва права');
    } catch (DomainException $error) {
        checkUpgrade($error->getCode() === 403, 'Сверка не проверила доступ');
    }
    try {
        $calendar->reconcileSearchMetadataDraftPage($indexDb, $owner, 3);
        checkUpgrade(false, 'Сверка страниц допустила пользователя без права');
    } catch (DomainException $error) {
        checkUpgrade($error->getCode() === 403, 'Сверка страниц не проверила доступ');
    }
    $indexDb->execute('DELETE FROM users WHERE id = :id', [':id' => $owner]);
    checkUpgrade($candidates($owner, '%_') === [], 'Удаление владельца не удалило строки индекса');
} finally {
    $indexDb->endTransaction(false);
}
checkUpgrade(snapshotDatabase($raw, ignoreAutoIncrement: true) === $projectionBaseline,
    'Репетиция наполнения не была полностью отменена');
// Реальный CRUD на одноразовых владельцах, без включения выдачи по индексу.
$draftEnv = 'WORKSPACE_CALENDAR_INDEX_DRAFT_GENERATION';
$oldDraft = getenv($draftEnv);
$lifecycleOwner = $lifecycleOther = 0;
$testTrigger = $prefix . 'calendar_index_reject_probe';
$triggerCreated = false;
try {
    $makeOwner = static function (string $suffix) use ($indexDb): int {
        $indexDb->execute('INSERT INTO users (uid, username, email, password_hash) VALUES (:uid, :name, :email, :password)', [
            ':uid' => '00000000-0000-4000-8000-00000000135' . $suffix,
            ':name' => 'calendar_index_lifecycle_' . $suffix,
            ':email' => 'calendar_index_lifecycle_' . $suffix . '@example.test',
            ':password' => 'fixture',
        ]);
        return (int) $indexDb->lastInsertId();
    };
    $lifecycleOwner = $makeOwner('1');
    $lifecycleOther = $makeOwner('2');
    // Внешний контракт Files использует те же живые проверки, что и карточка.
    require_once $root . '/modules/files/services/FileShareService.php';
    $fileMetadata = new App\Services\FileShareService($indexDb);
    $indexDb->beginTransaction();
    try {
        $folderUid = 'api-file-parent-13';
        Core\ORM::insertRow($indexDb, 'user_files', ['uid' => $folderUid, 'user_id' => $lifecycleOwner,
            'name' => 'Папка', 'type' => 'folder']);
        $folderId = (int) $indexDb->lastInsertId();
        $fileUid = 'api-file-metadata-13';
        Core\ORM::insertRow($indexDb, 'user_files', ['uid' => $fileUid, 'user_id' => $lifecycleOwner,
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
        $folder = Core\ORM::fromTable($indexDb, 'user_files', 'f')->where('f.id', '=', $folderId);
        $folder->updateMatchingRows(['is_deleted' => 1]);
        $rejectFile(404, $lifecycleOwner, $fileUid);
        $folder->updateMatchingRows(['is_deleted' => 0]);
        Core\ORM::fromTable($indexDb, 'user_files', 'f')->where('f.uid', '=', $fileUid)
            ->updateMatchingRows(['is_deleted' => 1]);
        $rejectFile(404, $lifecycleOwner, $fileUid);
        Core\ORM::fromTable($indexDb, 'user_files', 'f')->where('f.uid', '=', $fileUid)
            ->updateMatchingRows(['is_deleted' => 0]);
        checkUpgrade($fileMetadata->readFileMetadata($lifecycleOwner, $fileUid)['title'] === 'Документ.txt',
            'API Files не восстановил доступ');
        Core\ORM::fromTable($indexDb, 'user_roles', 'ur')->where('ur.user_id', '=', $lifecycleOwner)->deleteMatchingRows();
        $rejectFile(403, $lifecycleOwner, $fileUid);
    } finally {
        $indexDb->endTransaction(false);
    }

    // Notes: реальный отзыв роли между фазами поиска, не подмена поставщика.
    require_once $root . '/modules/notes/NotesCalendarLinkProvider.php';
    $noteSearch = new Modules\Notes\NotesCalendarLinkProvider($indexDb);
    $indexDb->beginTransaction();
    try {
        $noteUid = 'acl-search-note-13';
        $otherNoteUid = 'acl-search-other-note-13';
        foreach ([$lifecycleOwner => $noteUid, $lifecycleOther => $otherNoteUid] as $noteOwner => $candidateUid) {
            Core\ORM::insertRow($indexDb, 'notes', [
                'uid' => $candidateUid, 'user_id' => $noteOwner,
                'notename' => 'Проверка ACL заметки', 'content' => 'Закрытый текст',
            ]);
        }
        $deletedNoteUid = 'acl-search-deleted-note-13';
        Core\ORM::insertRow($indexDb, 'notes', [
            'uid' => $deletedNoteUid, 'user_id' => $lifecycleOwner,
            'notename' => 'Удалённая заметка', 'content' => 'Закрытый текст', 'is_deleted' => 1,
        ]);
        $draftPage = $noteSearch->readSearchDraftPage($lifecycleOwner, 0, 1);
        checkUpgrade(count($draftPage) === 1 && array_keys($draftPage[0]) === ['id', 'uid', 'notename']
            && $draftPage[0]['uid'] === $noteUid && $draftPage[0]['notename'] === 'Проверка ACL заметки'
            && $noteSearch->readSearchDraftPage($lifecycleOwner, (int) $draftPage[0]['id']) === [],
            'Источник индекса Notes раскрыл лишние поля, чужую или удалённую заметку');
        checkUpgrade(array_column($noteSearch->readSearchDraftPage($lifecycleOther), 'uid') === [$otherNoteUid],
            'Страница черновика смешала владельцев');
        $candidatesBeforeRevoke = $noteSearch->searchCandidateIds($lifecycleOwner, 'Проверка ACL', 50);
        checkUpgrade($candidatesBeforeRevoke === [$noteUid]
            && $noteSearch->resolveSearchResults($lifecycleOwner, [$noteUid, $otherNoteUid]) === [
                $noteUid => ['uid' => $noteUid, 'title' => 'Проверка ACL заметки',
                    'href' => '/notes/' . $noteUid . '/edit'],
            ], 'Notes не ограничил исходную выдачу владельцем и метаданными');
        // Писатель использует только закрытую транзакционную страницу источника.
        $noteProjection = static fn (int $owner, int $gen): array => Core\ORM::fromTable(
            $indexDb, 'workspace_search_metadata', 'i', 'i.resource_uid', 'i.title', 'i.source_fingerprint')
            ->where('i.owner_user_id', '=', $owner)->where('i.module_id', '=', 'notes')
            ->where('i.generation', '=', $gen)->orderBy('i.resource_uid', 'ASC')->rows();
        $noteState = static fn (int $owner): ?array => Core\WorkspaceSearchDraftStorage::revisionRow(
            $indexDb, $owner, 'notes')->firstRow();
        $calendar->advanceSearchRevision($indexDb, $lifecycleOwner);
        $calendarBeforeNotes = Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'calendar')->firstRow();
        $pageSaved = $noteSearch->saveSearchDraftPage($lifecycleOwner, 21, 0, 1);
        $savedNoteState = $noteState($lifecycleOwner);
        checkUpgrade($pageSaved === ['written' => 1, 'unchanged' => 0, 'next' => (int) $draftPage[0]['id']]
            && $noteSearch->saveSearchDraftPage($lifecycleOwner, 21, 0, 1)
                === ['written' => 0, 'unchanged' => 1, 'next' => $pageSaved['next']]
            && $noteSearch->saveSearchDraftPage($lifecycleOwner, 21, $pageSaved['next'], 1)
                === ['written' => 0, 'unchanged' => 0, 'next' => null]
            && $noteState($lifecycleOwner) === $savedNoteState
            && (int) $savedNoteState['revision'] === 1 && $savedNoteState['published_generation'] === null
            && $savedNoteState['published_revision'] === null, 'Повтор страницы изменил ревизию или указатель Notes');
        $ownRows = $noteProjection($lifecycleOwner, 21);
        checkUpgrade($ownRows === [['resource_uid' => $noteUid, 'title' => 'Проверка ACL заметки',
            'source_fingerprint' => hash('sha256', $noteUid . ':Проверка ACL заметки', true)]],
            'Черновик Notes раскрыл чужие/удалённые данные или сохранил неверный отпечаток');
        checkUpgrade($noteSearch->saveSearchDraftPage($lifecycleOther, 21)['written'] === 1
            && array_column($noteProjection($lifecycleOther, 21), 'resource_uid') === [$otherNoteUid]
            && $noteProjection($lifecycleOwner, 21) === $ownRows, 'Смешались черновики владельцев');
        checkUpgrade($noteSearch->saveSearchDraftPage($lifecycleOwner, 22)['written'] === 1,
            'Не создано отдельное поколение Notes');
        $longTitle = str_repeat('Я', 255);
        Core\ORM::fromTable($indexDb, 'notes', 'n')->where('n.user_id', '=', $lifecycleOwner)
            ->where('n.uid', '=', $noteUid)->updateMatchingRows(['notename' => $longTitle]);
        checkUpgrade($noteSearch->saveSearchDraftPage($lifecycleOwner, 21)['written'] === 1
            && $noteProjection($lifecycleOwner, 21) === [['resource_uid' => $noteUid, 'title' => $longTitle,
                'source_fingerprint' => hash('sha256', $noteUid . ':' . $longTitle, true)]]
            && $noteProjection($lifecycleOwner, 22) === $ownRows
            && (int) $noteState($lifecycleOwner)['revision'] === 3
            && Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'calendar')->firstRow() === $calendarBeforeNotes,
            'Изменение Notes усекло заголовок, затронуло другое поколение или Calendar');
        foreach ([
            ['published_generation' => 21, 'published_revision' => null],
            ['published_generation' => null, 'published_revision' => 3],
            ['published_generation' => 0, 'published_revision' => 3],
            ['published_generation' => 21, 'published_revision' => 4],
        ] as $invalid) {
            try {
                Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'notes')->updateMatchingRows($invalid);
                checkUpgrade(false, 'Схема допустила некорректный указатель Notes');
            } catch (PDOException) {
                // Общий CHECK сохраняет атомарность и не допускает будущую ревизию.
            }
        }
        foreach (['workspace_search_generation_state', 'workspace_search_metadata'] as $table) {
            try {
                Core\ORM::insertRow($indexDb, $table, ['owner_user_id' => $lifecycleOwner, 'module_id' => 'messenger']
                    + ($table === 'workspace_search_metadata' ? ['generation' => 21, 'resource_uid' => $noteUid,
                        'title' => 'Запрещено', 'source_fingerprint' => hash('sha256', $noteUid, true)] : []));
                checkUpgrade(false, 'Схема допустила посторонний модуль');
            } catch (PDOException) {
                // Допуск ограничен Calendar, Notes и Tasks.
            }
        }
        checkUpgrade($noteState($lifecycleOwner)['published_generation'] === null
            && $noteState($lifecycleOwner)['published_revision'] === null, 'Отказ публикации изменил указатель');
        // Обратный проход: 57 строк, включая исчезнувший источник, удалённую
        // заметку, чужой UID и неканонический регистр. Курсор первой страницы удаляется.
        $physicalNoteUid = 'acl-search-physical-note-13';
        Core\ORM::insertRow($indexDb, 'notes', ['uid' => $physicalNoteUid, 'user_id' => $lifecycleOwner,
            'notename' => 'Исчезающая заметка', 'content' => 'Закрытый текст']);
        $noteSource = static fn (string $uid): Core\ORM => Core\ORM::fromTable($indexDb, 'notes', 'n')
            ->where('n.user_id', '=', $lifecycleOwner)->where('n.uid', '=', $uid);
        $noteSource($deletedNoteUid)->updateMatchingRows(['is_deleted' => 0]);
        checkUpgrade($noteSearch->saveSearchDraftPage($lifecycleOwner, 24)['written'] === 3,
            'Не подготовлены три исходные строки обратного прохода Notes');
        $noteSource($deletedNoteUid)->updateMatchingRows(['is_deleted' => 1]);
        $noteSource($physicalNoteUid)->deleteMatchingRows();
        $newTitle = 'Актуальный заголовок после сверки';
        $noteSource($noteUid)->updateMatchingRows(['notename' => $newTitle]);
        $orphanNote = static fn (int $i): string => sprintf('z-note-orphan-%03d', $i);
        $staleUids = [$otherNoteUid, strtoupper($noteUid)];
        for ($i = 1; $i <= 52; $i++) {
            $staleUids[] = $orphanNote($i);
        }
        foreach ($staleUids as $uid) {
            Core\ORM::insertRow($indexDb, 'workspace_search_metadata', [
                'owner_user_id' => $lifecycleOwner, 'module_id' => 'notes', 'generation' => 24,
                'resource_uid' => $uid, 'title' => 'Устаревший заголовок',
                'source_fingerprint' => str_repeat('0', 32),
            ]);
        }
        $otherBeforeSweep = $noteProjection($lifecycleOther, 21);
        $ownBeforeSweep = $noteProjection($lifecycleOwner, 21);
        $revisionBeforeSweep = (int) $noteState($lifecycleOwner)['revision'];
        $sweepPage = $noteSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 24);
        checkUpgrade($sweepPage === ['written' => 1, 'removed' => 49, 'unchanged' => 0, 'next' => $orphanNote(45)]
            && count($noteProjection($lifecycleOwner, 24)) === 8,
            'Сверка Notes не ограничила страницу или потеряла курсор удалённого UID');
        checkUpgrade($noteSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 24, $sweepPage['next'])
                === ['written' => 0, 'removed' => 7, 'unchanged' => 0, 'next' => null]
            && $noteSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 24)
                === ['written' => 0, 'removed' => 0, 'unchanged' => 1, 'next' => null]
            && $noteProjection($lifecycleOwner, 24) === [['resource_uid' => $noteUid, 'title' => $newTitle,
                'source_fingerprint' => hash('sha256', $noteUid . ':' . $newTitle, true)]]
            && (int) $noteState($lifecycleOwner)['revision'] === $revisionBeforeSweep + 2
            && $noteState($lifecycleOwner)['published_generation'] === null
            && $noteProjection($lifecycleOwner, 21) === $ownBeforeSweep
            && $noteProjection($lifecycleOwner, 22) === $ownRows
            && $noteProjection($lifecycleOther, 21) === $otherBeforeSweep
            && Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'calendar')->firstRow() === $calendarBeforeNotes,
            'Обратный проход Notes пропустил хвост, нарушил изоляцию или изменил ревизию при повторе');
        // Физическая очистка не меняет уже исключённый из поиска источник.
        require_once $root . '/core/ModuleRetentionCleanup.php';
        require_once $root . '/core/RetentionFileCleanup.php';
        require_once $root . '/core/RetentionCleanupContext.php';
        require_once $root . '/modules/notes/services/NotesRetentionService.php';
        $retentionRoot = sys_get_temp_dir() . '/notes-search-retention-' . bin2hex(random_bytes(8));
        checkUpgrade(mkdir($retentionRoot, 0700), 'Не создано изолированное хранилище очистки Notes');
        $attachmentPath = $retentionRoot . '/attachment.txt';
        try {
            checkUpgrade(file_put_contents($attachmentPath, 'fixture') === 7, 'Не создано вложение Notes');
            $oldDate = '1999-01-01 00:00:00';
            $cutoff = '2000-01-01 00:00:00';
            $noteSource($deletedNoteUid)->updateMatchingRows(['deleted_at' => $oldDate]);
            $deletedId = (int) $indexDb->fetchValue('SELECT id FROM notes WHERE uid=:uid', [':uid' => $deletedNoteUid]);
            Core\ORM::insertRow($indexDb, 'note_attachments', ['note_id' => $deletedId,
                'file_uid' => bin2hex(random_bytes(16)), 'file_name' => 'attachment.txt', 'file_path' => $attachmentPath,
                'file_type' => 'document', 'mime_type' => 'text/plain', 'file_size' => 7,
                'is_deleted' => 1, 'deleted_at' => '2001-01-01 00:00:00']);
            Core\ORM::insertRow($indexDb, 'shared_notes', ['note_id' => $deletedId, 'owner_id' => $lifecycleOwner,
                'share_token' => bin2hex(random_bytes(32)), 'access_type' => 'view', 'is_active' => 0]);
            Core\ORM::insertRow($indexDb, 'note_history', ['note_id' => $deletedId,
                'user_id' => $lifecycleOwner, 'action' => 'delete']);
            $context = new Core\RetentionCleanupContext($indexDb, new Core\RetentionFileCleanup($root, $retentionRoot));
            $cleanup = new Modules\Notes\NotesRetentionService();
            $searchSnapshot = static fn (): array => [
                $noteSearch->readSearchDraftPage($lifecycleOwner), $noteSearch->readSearchDraftPage($lifecycleOther),
                $noteState($lifecycleOwner), $noteState($lifecycleOther),
                $noteProjection($lifecycleOwner, 21), $noteProjection($lifecycleOwner, 22),
                $noteProjection($lifecycleOwner, 24), $noteProjection($lifecycleOther, 21),
                Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'calendar')->firstRow(),
            ];
            $beforeRetention = $searchSnapshot();
            $result = ['purged' => [], 'files_deleted' => 0, 'files_missing' => 0, 'files_blocked' => 0, 'files_failed' => 0];
            // Сначала проверяем изоляцию фикстуры: чужие старые записи не трогаем.
            checkUpgrade($cleanup->preview($cutoff, 50, $context) === ['note_attachments' => 0, 'notes' => 0],
                'Молодое вложение не задержало очистку заметки или фикстура не изолирована');
            $cleanup->apply($cutoff, 50, $context, $result);
            checkUpgrade($result['purged'] === ['note_attachments' => 0, 'notes' => 0]
                && is_file($attachmentPath) && $noteSource($deletedNoteUid)->firstRow() !== null
                && $searchSnapshot() === $beforeRetention, 'Преждевременная очистка Notes');
            Core\ORM::fromTable($indexDb, 'note_attachments', 'a')->where('a.note_id', '=', $deletedId)
                ->updateMatchingRows(['deleted_at' => $oldDate]);
            checkUpgrade($cleanup->preview($cutoff, 50, $context) === ['note_attachments' => 1, 'notes' => 1],
                'Очистка не обнаружила единственную просроченную фикстуру Notes');
            $cleanup->apply($cutoff, 50, $context, $result);
            checkUpgrade($result['purged'] === ['note_attachments' => 1, 'notes' => 1]
                && $result['files_deleted'] === 1 && !is_file($attachmentPath)
                && $noteSource($deletedNoteUid)->firstRow() === null, 'Физическая очистка Notes не завершилась');
            foreach (['note_attachments', 'shared_notes', 'note_history'] as $table) {
                checkUpgrade((int) $indexDb->fetchValue('SELECT COUNT(*) FROM ' . $table . ' WHERE note_id=:id',
                    [':id' => $deletedId]) === 0, 'Очистка оставила связанные строки Notes: ' . $table);
            }
            checkUpgrade($searchSnapshot() === $beforeRetention, 'Физическая очистка изменила источник, ревизию или черновик');
            $cleanup->apply($cutoff, 50, $context, $result);
            checkUpgrade($result['purged'] === ['note_attachments' => 1, 'notes' => 1]
                && $result['files_deleted'] === 1 && $searchSnapshot() === $beforeRetention,
                'Повтор физической очистки изменил поисковое состояние');
            echo "Notes: физическая очистка, связанные строки и неизменность ревизии подтверждены\n";
        } finally {
            if (is_file($attachmentPath)) unlink($attachmentPath);
            rmdir($retentionRoot);
        }
        foreach ([str_repeat('a', 129), 'не ASCII'] as $badCursor) {
            try {
                $noteSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 24, $badCursor);
                checkUpgrade(false, 'Сверка Notes приняла недопустимый курсор');
            } catch (InvalidArgumentException) {
                // Курсор ограничен шириной и кодировкой ключа проекции.
            }
        }
        checkUpgrade(Core\ORM::fromTable($indexDb, 'user_roles', 'ur')
            ->where('ur.user_id', '=', $lifecycleOwner)->deleteMatchingRows() > 0,
            'Не выполнен отзыв ролей тестового владельца');
        foreach ([
            fn () => $noteSearch->resolveSearchResults($lifecycleOwner, $candidatesBeforeRevoke),
            fn () => $noteSearch->searchCandidateIds($lifecycleOwner, 'Проверка ACL', 50),
            fn () => $noteSearch->readSearchDraftPage($lifecycleOwner),
            fn () => $noteSearch->saveSearchDraftPage($lifecycleOwner, 23),
            fn () => $noteSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 24),
        ] as $denied) {
            try {
                $denied();
                checkUpgrade(false, 'Notes выдал метаданные после отзыва роли');
            } catch (DomainException $error) {
                checkUpgrade($error->getCode() === 403, 'Неверный отказ Notes после отзыва роли');
            }
        }
        checkUpgrade($noteSearch->searchCandidateIds($lifecycleOther, 'Проверка ACL', 50) === [$otherNoteUid]
            && array_keys($noteSearch->resolveSearchResults($lifecycleOther, [$noteUid, $otherNoteUid])) === [$otherNoteUid],
            'Отзыв роли затронул независимого владельца');
    } finally {
        $indexDb->endTransaction(false);
    }
    checkUpgrade((new App\Services\PermissionService($indexDb))->hasPermission($lifecycleOwner, 'notes.use'),
        'Тест Notes не восстановил права после отката');

    checkUpgrade($noteState($lifecycleOwner) === null && $noteState($lifecycleOther) === null
        && $noteProjection($lifecycleOwner, 21) === [] && $noteProjection($lifecycleOwner, 22) === []
        && $noteProjection($lifecycleOther, 21) === [] && $noteProjection($lifecycleOwner, 24) === []
        && Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'calendar')->firstRow() === null,
        'Откат оставил проекцию или ревизию Notes/Calendar');
    try {
        $noteSearch->saveSearchDraftPage($lifecycleOwner, 21);
        checkUpgrade(false, 'Писатель Notes допустил запись без транзакции');
    } catch (LogicException $error) {
        checkUpgrade(!$indexDb->inTransaction(), 'Отказ писателя оставил транзакцию');
    }
    try {
        $noteSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 24);
        checkUpgrade(false, 'Сверка Notes допустила запись без транзакции');
    } catch (LogicException $error) {
        checkUpgrade(!$indexDb->inTransaction(), 'Отказ сверки оставил транзакцию');
    }
    echo "Notes: непубличная запись страниц, изоляция, повтор и откат подтверждены\n";
    echo "Notes: обратный проход, удаление, курсор и повтор подтверждены\n";

    // Полная сверка открывает собственный read-only snapshot, поэтому фикстура фиксируется отдельно.
    $verifyGeneration = 31;
    $verifyUid = static fn (int $i): string => $i === 501 ? '913425674' : sprintf('%s-note-verify-%04d', $i % 2 ? 'Z' : 'a', $i);
    $verifyTitle = 'Заголовок %_ Case';
    $verifyResult = static fn (int $generation = 31): array => $noteSearch->verifySearchMetadataDraftSnapshotWithRevision($lifecycleOwner, $generation);
    $different = ['status' => 'different', 'revision' => null];
    checkUpgrade($verifyResult() === ['status' => 'matched', 'revision' => null], 'Пустая сверка Notes создала состояние');
    $indexDb->beginTransaction();
    try {
        Core\WorkspaceSearchDraftStorage::lockDraftGeneration($indexDb, $lifecycleOwner, 'notes', $verifyGeneration);
        Core\WorkspaceSearchDraftStorage::lockDraftGeneration($indexDb, $lifecycleOther, 'notes', $verifyGeneration);
        for ($i = 1; $i <= 501; $i++) {
            $uid = $verifyUid($i);
            $title = $i <= 50 ? 'Узкий %_ Case' : ($i <= 101 ? 'Граница %_ Case' : $verifyTitle);
            if ($i === 102) $title .= ' редкий';
            Core\ORM::insertRow($indexDb, 'notes', ['uid' => $uid, 'user_id' => $lifecycleOwner, 'notename' => $title]);
            Core\WorkspaceSearchDraftStorage::writeMetadata($indexDb, $lifecycleOwner, 'notes', $verifyGeneration, $uid, $title);
        }
        Core\ORM::insertRow($indexDb, 'notes', ['uid' => 'notes-verify-deleted-13', 'user_id' => $lifecycleOwner,
            'notename' => 'Удалённая', 'is_deleted' => 1]);
        Core\ORM::insertRow($indexDb, 'notes', ['uid' => 'notes-verify-other-13', 'user_id' => $lifecycleOther, 'notename' => 'Чужая']);
        Core\WorkspaceSearchDraftStorage::writeMetadata($indexDb, $lifecycleOther, 'notes', $verifyGeneration, 'notes-verify-other-13', 'Чужая');
        Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $lifecycleOther, 'notes');
        Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $lifecycleOwner, 'notes');
        $indexDb->endTransaction(true);
    } finally {
        $indexDb->endTransaction(false);
    }
    try {
        $stateBeforeVerify = $noteState($lifecycleOwner);
        $otherBeforeVerify = $noteState($lifecycleOther);
        $projectionBeforeVerify = $noteProjection($lifecycleOwner, $verifyGeneration);
        $calendarBeforeVerify = Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'calendar')->firstRow();
        $matched = ['status' => 'matched', 'revision' => (int) $stateBeforeVerify['revision']];
        checkUpgrade($verifyResult() === $matched && $verifyResult() === $matched && !$indexDb->inTransaction()
            && $noteSearch->verifySearchMetadataDraftSnapshotWithRevision($lifecycleOther, $verifyGeneration)
                === ['status' => 'matched', 'revision' => (int) $otherBeforeVerify['revision']],
            'Сверка Notes пропустила страницу, смешала владельцев или оставила транзакцию');
        checkUpgrade($verifyResult(32) === $different, 'Сверка Notes приняла пустое поколение');
        $lastUid = $verifyUid(501);
        $params = [':owner' => $lifecycleOwner, ':gen' => $verifyGeneration, ':uid' => $lastUid];
        $where = " WHERE owner_user_id=:owner AND module_id='notes' AND generation=:gen AND resource_uid=:uid";
        $indexDb->execute('UPDATE workspace_search_metadata SET source_fingerprint=:fp' . $where,
            $params + [':fp' => str_repeat('x', 32)]);
        checkUpgrade($verifyResult() === $different, 'Сверка Notes пропустила повреждённый отпечаток на последней странице');
        $indexDb->execute('UPDATE workspace_search_metadata SET source_fingerprint=:fp' . $where,
            $params + [':fp' => Core\WorkspaceSearchDraftStorage::fingerprint($lastUid, $verifyTitle)]);
        $indexDb->execute('UPDATE notes SET notename=:title WHERE uid=:uid', [':title' => 'заголовок %_ case', ':uid' => $lastUid]);
        checkUpgrade($verifyResult() === $different, 'Сверка Notes пропустила изменение регистра заголовка');
        $indexDb->execute('UPDATE notes SET notename=:title WHERE uid=:uid', [':title' => $verifyTitle, ':uid' => $lastUid]);
        $indexDb->execute('UPDATE workspace_search_metadata SET resource_uid=:replacement' . $where,
            $params + [':replacement' => 'notes-verify-extra-13']);
        checkUpgrade($verifyResult() === $different, 'Сверка Notes приняла лишнюю строку вместо пропущенной');
        $indexDb->execute('DELETE FROM workspace_search_metadata' . $where, array_replace($params, [':uid' => 'notes-verify-extra-13']));
        checkUpgrade($verifyResult() === $different, 'Сверка Notes пропустила отсутствующий UID');
        $indexDb->beginTransaction();
        try {
            Core\WorkspaceSearchDraftStorage::lockDraftGeneration($indexDb, $lifecycleOwner, 'notes', $verifyGeneration);
            Core\WorkspaceSearchDraftStorage::writeMetadata($indexDb, $lifecycleOwner, 'notes', $verifyGeneration, $lastUid, $verifyTitle);
            Core\WorkspaceSearchDraftStorage::writeMetadata($indexDb, $lifecycleOwner, 'notes', $verifyGeneration, 'notes-verify-extra-13', 'Лишняя');
            $indexDb->endTransaction(true);
        } finally {
            $indexDb->endTransaction(false);
        }
        checkUpgrade($verifyResult() === $different, 'Сверка Notes пропустила лишний UID');
        $indexDb->execute('DELETE FROM workspace_search_metadata' . $where, array_replace($params, [':uid' => 'notes-verify-extra-13']));
        // 501 * 40 строк, превышение лимита только в черновике, без больших полей источника.
        $batches = implode(' UNION ALL ', array_map(static fn (int $i): string => 'SELECT ' . $i . ' AS batch_id', range(1, 40)));
        $indexDb->execute("INSERT INTO workspace_search_metadata (owner_user_id,module_id,generation,resource_uid,title,source_fingerprint)
            SELECT n.user_id,'notes',32,CONCAT('limit-',b.batch_id,'-',n.id),'fixture',UNHEX(SHA2('fixture',256))
            FROM notes n CROSS JOIN (" . $batches . ') b WHERE n.user_id=:owner AND n.is_deleted=0', [':owner' => $lifecycleOwner]);
        checkUpgrade($verifyResult(32) === ['status' => 'too_large', 'revision' => null], 'Сверка Notes обошла верхний предел');
        checkUpgrade($verifyResult() === $matched && $noteState($lifecycleOwner) === $stateBeforeVerify
            && $noteState($lifecycleOther) === $otherBeforeVerify && $noteProjection($lifecycleOwner, $verifyGeneration) === $projectionBeforeVerify
            && Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'calendar')->firstRow() === $calendarBeforeVerify,
            'Сверка Notes изменила состояние или поколение');
        $indexDb->beginTransaction();
        try {
            try {
                $verifyResult();
                checkUpgrade(false, 'Сверка Notes допустила вложенный снимок');
            } catch (LogicException) {
                checkUpgrade($indexDb->inTransaction(), 'Сверка Notes закрыла чужую транзакцию');
            }
        } finally {
            $indexDb->endTransaction(false);
        }
        // Используем только что полностью сверенную фикстуру; CLI публикации проверяется ниже отдельно.
        $noteIndexed = new Modules\Notes\NotesCalendarLinkProvider($indexDb, usePublishedSearchIndex: true);
        $noteProbe = new ReflectionMethod(Modules\Notes\NotesCalendarLinkProvider::class, 'indexedSearchCandidates');
        checkUpgrade($noteProbe->invoke($noteIndexed, $lifecycleOwner, 'Узкий', 50) === null,
            'Неопубликованные Notes использованы в поиске');
        checkUpgrade($indexDb->beginTransaction(), 'Не открыта транзакция публикации фикстуры Notes');
        try {
            Core\WorkspaceSearchDraftStorage::lockState($indexDb, $lifecycleOwner, 'notes', true);
            checkUpgrade(Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'notes')->updateMatchingRows([
                'published_generation' => $verifyGeneration, 'published_revision' => $stateBeforeVerify['revision'],
            ]) === 1, 'Не установлен указатель фикстуры Notes');
            $indexDb->endTransaction(true);
        } finally {
            $indexDb->endTransaction(false);
        }
        $publishedNotes = $noteState($lifecycleOwner);
        foreach (['Узкий', 'узкий', 'Граница', 'Case', '%_', '%', '_', 'несуществующий маркер'] as $term) {
            foreach ([1, 50] as $limit) {
                $expected = $noteSearch->searchCandidateIds($lifecycleOwner, $term, $limit);
                $actualRows = $noteProbe->invoke($noteIndexed, $lifecycleOwner, $term, $limit);
                $fallback = in_array($term, ['Граница', 'Case', '%_', '%', '_'], true);
                checkUpgrade(($fallback ? $actualRows === null : is_array($actualRows) && array_column($actualRows, 'uid') === $expected)
                    && $noteIndexed->searchCandidateIds($lifecycleOwner, $term, $limit) === $expected
                    && $noteIndexed->resolveSearchResults($lifecycleOwner, $expected) === $noteSearch->resolveSearchResults($lifecycleOwner, $expected)
                    && !$indexDb->inTransaction(), 'Индекс Notes и прямой поиск расходятся: ' . $term . '/' . $limit);
            }
        }
        checkUpgrade($noteIndexed->searchCandidateIds($lifecycleOwner, 'Узкий', 50) === array_map($verifyUid, range(50, 1))
            && $noteIndexed->searchCandidateIds($lifecycleOwner, 'Чужая', 50) === []
            && $noteIndexed->searchCandidateIds($lifecycleOwner, 'Удалённая', 50) === [],
            'Индекс Notes нарушил порядок, LIMIT или границу владельца');
        checkUpgrade($noteSearch->searchCandidateIds($lifecycleOwner, 'редкий', 50) === [$verifyUid(102)],
            'Профиль Notes не содержит единственного редкого совпадения');
        $notesProfile = profileWorkspaceSearch($pdo, $indexDb, $lifecycleOwner, $noteSearch, $noteIndexed,
            fn (string $term, int $limit): ?array => $noteProbe->invoke($noteIndexed, $lifecycleOwner, $term, $limit),
            ['wide' => 'Case', 'literal' => '%_', 'rare' => 'редкий', 'miss' => 'несуществующий маркер'],
            ['wide', 'literal']);
        echo 'NOTES_SEARCH_PROFILE ' . json_encode([
            'schema' => 1, 'db' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
            'php' => PHP_VERSION, 'prefix' => $prefix, 'composition' => getenv('UPGRADE_COMPOSITION'),
            'active_notes' => 501, 'warmups_per_mode' => 4,
            'scope' => 'provider_candidates_and_resolution_without_http',
            'results' => $notesProfile,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        // Повреждение UID проверяем отдельно от штатных писателей на одноразовой фикстуре.
        $firstUid = $verifyUid(1);
        $firstParams = [':owner' => $lifecycleOwner, ':gen' => $verifyGeneration, ':uid' => $firstUid];
        foreach ([strtolower($firstUid), str_repeat('x', 65), 'notes-verify-other-13'] as $wrongUid) {
            $indexDb->execute('UPDATE workspace_search_metadata SET resource_uid=:replacement' . $where,
                $firstParams + [':replacement' => $wrongUid]);
            try {
                checkUpgrade($noteProbe->invoke($noteIndexed, $lifecycleOwner, 'Узкий', 50) === null
                    && $noteIndexed->searchCandidateIds($lifecycleOwner, 'Узкий', 50) === array_map($verifyUid, range(50, 1)),
                    'Повреждённый UID Notes не вызвал безопасный прямой поиск');
            } finally {
                $indexDb->execute('UPDATE workspace_search_metadata SET resource_uid=:replacement' . $where,
                    array_replace($firstParams, [':uid' => $wrongUid, ':replacement' => $firstUid]));
            }
        }
        $indexDb->beginTransaction();
        try {
            checkUpgrade($noteProbe->invoke($noteIndexed, $lifecycleOwner, 'Узкий', 50) === null
                && $noteIndexed->searchCandidateIds($lifecycleOwner, 'Узкий', 50) === array_map($verifyUid, range(50, 1))
                && $indexDb->inTransaction(), 'Поиск Notes закрыл чужую транзакцию');
        } finally {
            $indexDb->endTransaction(false);
        }
        $noteIndexTable = chr(96) . $prefix . 'workspace_search_metadata' . chr(96);
        $noteHiddenTable = chr(96) . $prefix . 'workspace_search_metadata_test_hidden' . chr(96);
        $raw->query('RENAME TABLE ' . $noteIndexTable . ' TO ' . $noteHiddenTable);
        try {
            checkUpgrade($noteProbe->invoke($noteIndexed, $lifecycleOwner, 'Узкий', 50) === null
                && $noteIndexed->searchCandidateIds($lifecycleOwner, 'Узкий', 50) === array_map($verifyUid, range(50, 1))
                && !$indexDb->inTransaction(), 'Недоступная проекция сломала поиск Notes');
        } finally {
            $raw->query('RENAME TABLE ' . $noteHiddenTable . ' TO ' . $noteIndexTable);
        }
        $indexDb->execute("UPDATE users SET is_active=0, account_status='inactive' WHERE id=:id", [':id' => $lifecycleOwner]);
        try {
            foreach ([
                fn () => $noteIndexed->searchCandidateIds($lifecycleOwner, 'Узкий', 50),
                fn () => $noteIndexed->resolveSearchResults($lifecycleOwner, [$firstUid]),
            ] as $denied) {
                try {
                    $denied();
                    checkUpgrade(false, 'Индекс Notes обошёл отзыв доступа');
                } catch (DomainException $error) {
                    checkUpgrade($error->getCode() === 403, 'Неверный отказ поиска Notes');
                }
            }
        } finally {
            $indexDb->execute("UPDATE users SET is_active=1, account_status='active' WHERE id=:id", [':id' => $lifecycleOwner]);
        }
        checkUpgrade($noteState($lifecycleOwner) === $publishedNotes
            && $noteState($lifecycleOther) === $otherBeforeVerify
            && $noteProjection($lifecycleOwner, $verifyGeneration) === $projectionBeforeVerify
            && Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'calendar')->firstRow() === $calendarBeforeVerify,
            'Чтение индекса Notes изменило состояние');
        $indexDb->beginTransaction();
        try {
            Core\WorkspaceSearchDraftStorage::lockState($indexDb, $lifecycleOwner, 'notes');
            $indexDb->execute('UPDATE notes SET notename=:title WHERE uid=:uid', [':title' => 'После сверки', ':uid' => $firstUid]);
            Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $lifecycleOwner, 'notes');
            $indexDb->endTransaction(true);
        } finally {
            $indexDb->endTransaction(false);
        }
        checkUpgrade($noteProbe->invoke($noteIndexed, $lifecycleOwner, 'Узкий', 50) === null
            && $noteIndexed->searchCandidateIds($lifecycleOwner, 'Узкий', 50) === array_map($verifyUid, range(50, 2))
            && $noteIndexed->searchCandidateIds($lifecycleOwner, 'После сверки', 50) === [$firstUid]
            && $noteProjection($lifecycleOwner, $verifyGeneration) === $projectionBeforeVerify,
            'Устаревший указатель Notes повлиял на выдачу');
        echo "Notes: индексированный поиск, границы, резервный путь и ACL подтверждены\n";
    } finally {
        foreach (['workspace_search_metadata', 'workspace_search_generation_state', 'notes'] as $table) {
            $ownerColumn = $table === 'notes' ? 'user_id' : 'owner_user_id';
            $moduleFilter = $table === 'notes' ? '' : " AND module_id='notes'";
            $indexDb->execute('DELETE FROM ' . $table . ' WHERE ' . $ownerColumn . ' IN (:owner,:other)' . $moduleFilter,
                [':owner' => $lifecycleOwner, ':other' => $lifecycleOther]);
        }
    }
    echo "Notes: полная сверка поколения, предел, отпечатки и изоляция подтверждены\n";

    // Источник черновика Notes должен отказать даже при прежнем снимке RBAC.
    $noteAclPdo = (new InstallerDatabaseService())->connect($host, $port, $dbName, $user, $password);
    $noteAclPdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $noteAclDb = Core\DatabaseManager::forConnection($noteAclPdo);
    $noteGrant = $noteAclDb->fetchOne('SELECT rp.role_id,rp.permission_id,rp.granted_at
        FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id
        JOIN permissions p ON p.id=rp.permission_id WHERE ur.user_id=:owner AND p.code=:code',
        [':owner' => $lifecycleOwner, ':code' => 'notes.use']);
    checkUpgrade($noteGrant !== null, 'Нет исходной выдачи Notes');
    $noteGrantParams = [':role' => $noteGrant['role_id'], ':permission' => $noteGrant['permission_id']];
    $revokeNoteGrant = static fn () => $noteAclDb->execute(
        'DELETE FROM role_permissions WHERE role_id=:role AND permission_id=:permission', $noteGrantParams);
    $notePermissions = new App\Services\PermissionService($indexDb);
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $indexDb->beginTransaction();
    $noteRevoked = false;
    try {
        checkUpgrade($notePermissions->hasPermission($lifecycleOwner, 'notes.use'), 'Нет исходного права Notes');
        $noteRevoked = $revokeNoteGrant() === 1;
        checkUpgrade($noteRevoked && $notePermissions->hasPermission($lifecycleOwner, 'notes.use'),
            'Не воспроизведён прежний снимок Notes');
        foreach ([
            fn () => $noteSearch->saveSearchDraftPage($lifecycleOwner, 23),
            fn () => $noteSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 24),
        ] as $operation) {
            try {
                $operation();
                checkUpgrade(false, 'Писатель Notes использовал право из прежнего снимка');
            } catch (DomainException $error) {
                checkUpgrade($error->getCode() === 403, 'Неверный отказ источника индекса Notes');
            }
        }
    } finally {
        $indexDb->endTransaction(false);
        if ($noteRevoked) {
            $noteAclDb->execute('INSERT INTO role_permissions (role_id,permission_id,granted_at)
                VALUES (:role,:permission,:granted_at)', $noteGrantParams + [':granted_at' => $noteGrant['granted_at']]);
        }
    }
    $indexDb->beginTransaction();
    try {
        checkUpgrade($noteSearch->readSearchDraftPage($lifecycleOwner) === [], 'Откат оставил тестовые заметки');
        $noteAclDb->beginTransaction();
        try {
            $revokeNoteGrant();
            checkUpgrade(false, 'Отзыв права Notes обошёл блокировку источника черновика');
        } catch (PDOException $error) {
            checkUpgrade((int) ($error->errorInfo[1] ?? 0) === 1205, 'Ожидался таймаут блокировки Notes');
        } finally {
            $noteAclDb->endTransaction(false);
        }
    } finally {
        $indexDb->endTransaction(false);
    }
    try {
        $noteSearch->readSearchDraftPage($lifecycleOwner);
        checkUpgrade(false, 'Источник индекса Notes допустил чтение без транзакции');
    } catch (LogicException $error) {
        checkUpgrade(!$indexDb->inTransaction(), 'Отказ источника оставил транзакцию');
    }
    echo "Notes: источник черновика, текущая ACL и блокировка отзыва подтверждены\n";

    // Tasks: отзыв полномочий после выдачи UID и повторная проверка живого объекта.
    require_once $root . '/modules/tasks/TasksCalendarLinkProvider.php';
    $taskSearch = new Modules\Tasks\TasksCalendarLinkProvider($indexDb);
    $indexDb->beginTransaction();
    try {
        $taskUid = '00000000000040008000000000001351';
        $otherTaskUid = '00000000000040008000000000001352';
        foreach ([$lifecycleOwner => $taskUid, $lifecycleOther => $otherTaskUid] as $taskOwner => $candidateUid) {
            Core\ORM::insertRow($indexDb, 'tasks', [
                'uid' => $candidateUid, 'user_id' => $taskOwner,
                'title' => 'Проверка ACL задачи', 'description' => 'Закрытое описание',
            ]);
        }
        $nextTaskUid = '00000000000040008000000000001353';
        $archivedTaskUid = '00000000000040008000000000001354';
        $deletedTaskUid = '00000000000040008000000000001355';
        foreach ([
            ['uid' => $nextTaskUid, 'title' => 'Следующая задача'],
            ['uid' => $archivedTaskUid, 'title' => 'Проверка ACL архив', 'archived_at' => '2026-01-01 00:00:00'],
            ['uid' => $deletedTaskUid, 'title' => 'Проверка ACL удаление', 'is_deleted' => 1],
        ] as $taskData) {
            Core\ORM::insertRow($indexDb, 'tasks', $taskData + [
                'user_id' => $lifecycleOwner, 'description' => 'Закрытое описание',
            ]);
        }
        $taskPage = $taskSearch->readSearchDraftPage($lifecycleOwner, 0, 1);
        checkUpgrade(count($taskPage) === 1 && array_keys($taskPage[0]) === ['id', 'uid', 'title']
            && $taskPage[0]['uid'] === $taskUid && $taskPage[0]['title'] === 'Проверка ACL задачи',
            'Источник Tasks раскрыл лишние поля или нарушил порядок');
        $taskAfter = (int) $taskPage[0]['id'];
        $taskNext = $taskSearch->readSearchDraftPage($lifecycleOwner, $taskAfter, 1);
        checkUpgrade(count($taskNext) === 1 && $taskNext[0]['uid'] === $nextTaskUid
            && $taskSearch->readSearchDraftPage($lifecycleOwner, (int) $taskNext[0]['id']) === []
            && $taskSearch->readSearchDraftPage($lifecycleOwner, 0, 50, $taskAfter) === $taskPage
            && $taskSearch->readSearchDraftPage($lifecycleOwner, $taskAfter, 50, $taskAfter) === [],
            'Источник Tasks нарушил курсор, верхнюю границу или исключение архива/удаления');
        checkUpgrade(array_column($taskSearch->readSearchDraftPage($lifecycleOther), 'uid') === [$otherTaskUid],
            'Черновик Tasks смешал владельцев');
        foreach ([[-1, 1, null], [0, 0, null], [0, 51, null], [2, 1, 1]] as $invalidPage) {
            try {
                $taskSearch->readSearchDraftPage($lifecycleOwner, ...$invalidPage);
                checkUpgrade(false, 'Источник Tasks принял неверную границу');
            } catch (InvalidArgumentException) {
                // Проверяем границы до чтения БД.
            }
        }
        $taskProjection = static fn (int $owner, int $gen): array => Core\ORM::fromTable(
            $indexDb, 'workspace_search_metadata', 'i', 'i.resource_uid', 'i.title', 'i.source_fingerprint')
            ->where('i.owner_user_id', '=', $owner)->where('i.module_id', '=', 'tasks')
            ->where('i.generation', '=', $gen)->orderBy('i.resource_uid', 'ASC')->rows();
        $taskState = static fn (int $owner): ?array => Core\WorkspaceSearchDraftStorage::revisionRow(
            $indexDb, $owner, 'tasks')->firstRow();
        $calendar->advanceSearchRevision($indexDb, $lifecycleOwner);
        Core\WorkspaceSearchDraftStorage::lockRevision($indexDb, $lifecycleOwner, 'notes');
        $otherStates = static fn (): array => array_map(
            fn (string $module): ?array => Core\WorkspaceSearchDraftStorage::revisionRow(
                $indexDb, $lifecycleOwner, $module)->firstRow(), ['calendar', 'notes']);
        $beforeTaskWrite = $otherStates();
        $saved = $taskSearch->saveSearchDraftPage($lifecycleOwner, 31, 0, 1, $taskAfter);
        $savedTaskState = $taskState($lifecycleOwner);
        checkUpgrade($saved === ['written' => 1, 'unchanged' => 0, 'next' => $taskAfter]
            && $taskSearch->saveSearchDraftPage($lifecycleOwner, 31, 0, 1, $taskAfter)
                === ['written' => 0, 'unchanged' => 1, 'next' => $taskAfter]
            && $taskState($lifecycleOwner) === $savedTaskState
            && (int) $savedTaskState['revision'] === 1,
            'Повтор сохранения Tasks изменил ревизию или курсор');
        checkUpgrade($taskSearch->saveSearchDraftPage($lifecycleOwner, 31, $taskAfter, 50)
            === ['written' => 1, 'unchanged' => 0, 'next' => null],
            'Следующая страница Tasks не сохранена');
        $ownTasks = $taskProjection($lifecycleOwner, 31);
        checkUpgrade($ownTasks === [
            ['resource_uid' => $taskUid, 'title' => 'Проверка ACL задачи',
                'source_fingerprint' => hash('sha256', $taskUid . ':Проверка ACL задачи', true)],
            ['resource_uid' => $nextTaskUid, 'title' => 'Следующая задача',
                'source_fingerprint' => hash('sha256', $nextTaskUid . ':Следующая задача', true)],
        ], 'Черновик Tasks содержит лишние строки или неверный отпечаток');
        checkUpgrade($taskSearch->saveSearchDraftPage($lifecycleOther, 31)['written'] === 1
            && array_column($taskProjection($lifecycleOther, 31), 'resource_uid') === [$otherTaskUid]
            && $taskSearch->saveSearchDraftPage($lifecycleOwner, 32)['written'] === 2
            && $taskProjection($lifecycleOwner, 31) === $ownTasks,
            'Черновик Tasks смешал владельцев или поколения');
        $longTaskTitle = str_repeat('Я', 255);
        Core\ORM::fromTable($indexDb, 'tasks', 't')->where('t.user_id', '=', $lifecycleOwner)
            ->where('t.uid', '=', $nextTaskUid)->updateMatchingRows(['title' => $longTaskTitle]);
        checkUpgrade($taskSearch->saveSearchDraftPage($lifecycleOwner, 31)
            === ['written' => 1, 'unchanged' => 1, 'next' => null]
            && $taskProjection($lifecycleOwner, 31)[1] === ['resource_uid' => $nextTaskUid,
                'title' => $longTaskTitle, 'source_fingerprint' => hash('sha256', $nextTaskUid . ':' . $longTaskTitle, true)]
            && $taskProjection($lifecycleOwner, 32) === $ownTasks
            && (int) $taskState($lifecycleOwner)['revision'] === 4 && $otherStates() === $beforeTaskWrite,
            'Сохранение Tasks усекло заголовок или затронуло чужое состояние');
        foreach ([
            ['published_generation' => 31, 'published_revision' => null],
            ['published_generation' => null, 'published_revision' => 4],
            ['published_generation' => 0, 'published_revision' => 4],
            ['published_generation' => 31, 'published_revision' => 5],
        ] as $invalidTaskPublication) {
            try {
                Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'tasks')
                    ->updateMatchingRows($invalidTaskPublication);
                checkUpgrade(false, 'Схема допустила некорректный указатель Tasks');
            } catch (PDOException) {
                // Общий CHECK пары указателя и ревизии сохраняется.
            }
        }
        checkUpgrade($taskState($lifecycleOwner)['published_generation'] === null
            && $taskState($lifecycleOwner)['published_revision'] === null,
            'Отказ публикации изменил указатель Tasks');
        $taskCandidates = $taskSearch->searchCandidateIds($lifecycleOwner, 'Проверка ACL', 50);
        checkUpgrade($taskCandidates === [$taskUid]
            && $taskSearch->resolveSearchResults($lifecycleOwner, [$taskUid, $otherTaskUid]) === [
                $taskUid => ['uid' => $taskUid, 'title' => 'Проверка ACL задачи',
                    'href' => Core\RouteTemplate::normalize('/tasks') . '?task=' . $taskUid],
            ], 'Tasks не ограничил выдачу владельцем и разрешёнными метаданными');
        // Обратный проход: 60 строк; курсор первой страницы тоже удаляется.
        $physicalTaskUid = '00000000000040008000000000001356';
        $alphaTaskUid = 'abcdefabcdefabcdefabcdefabcdefab';
        foreach ([$physicalTaskUid, $alphaTaskUid] as $uid) {
            Core\ORM::insertRow($indexDb, 'tasks', ['uid' => $uid, 'user_id' => $lifecycleOwner,
                'title' => 'Задача для сверки', 'description' => 'Закрытое описание']);
        }
        $taskSource = static fn (string $uid): Core\ORM => Core\ORM::fromTable($indexDb, 'tasks', 't')
            ->where('t.user_id', '=', $lifecycleOwner)->where('t.uid', '=', $uid);
        $taskSource($archivedTaskUid)->updateMatchingRows(['archived_at' => null]);
        $taskSource($deletedTaskUid)->updateMatchingRows(['is_deleted' => 0]);
        checkUpgrade($taskSearch->saveSearchDraftPage($lifecycleOwner, 33)['written'] === 6,
            'Не подготовлены шесть строк обратного прохода Tasks');
        $taskSource($archivedTaskUid)->updateMatchingRows(['archived_at' => '2026-01-01 00:00:00']);
        $taskSource($deletedTaskUid)->updateMatchingRows(['is_deleted' => 1]);
        $taskSource($physicalTaskUid)->deleteMatchingRows();
        $newTaskTitle = 'Актуальный заголовок после сверки';
        $taskSource($nextTaskUid)->updateMatchingRows(['title' => $newTaskTitle]);
        $orphanTask = static fn (int $i): string => sprintf('f%031x', $i);
        $staleTaskUids = [$otherTaskUid, strtoupper($alphaTaskUid)];
        for ($i = 1; $i <= 52; $i++) {
            $staleTaskUids[] = $orphanTask($i);
        }
        foreach ($staleTaskUids as $uid) {
            Core\ORM::insertRow($indexDb, 'workspace_search_metadata', [
                'owner_user_id' => $lifecycleOwner, 'module_id' => 'tasks', 'generation' => 33,
                'resource_uid' => $uid, 'title' => 'Устаревший заголовок',
                'source_fingerprint' => str_repeat('0', 32),
            ]);
        }
        $taskSourceSnapshot = static fn (): array => $indexDb->fetchAll(
            'SELECT id,uid,user_id,title,description,is_deleted,archived_at FROM tasks WHERE user_id IN (:owner,:other) ORDER BY id',
            [':owner' => $lifecycleOwner, ':other' => $lifecycleOther]);
        $sourceBeforeSweep = $taskSourceSnapshot();
        $ownerBeforeSweep = $taskProjection($lifecycleOwner, 31);
        $otherBeforeTaskSweep = $taskProjection($lifecycleOther, 31);
        $otherTaskState = $taskState($lifecycleOther);
        $taskRevisionBeforeSweep = (int) $taskState($lifecycleOwner)['revision'];
        $taskSweep = $taskSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 33);
        checkUpgrade($taskSweep === ['written' => 1, 'removed' => 47, 'unchanged' => 2, 'next' => $orphanTask(42)]
            && count($taskProjection($lifecycleOwner, 33)) === 13,
            'Сверка Tasks нарушила размер страницы или потеряла курсор удалённого UID');
        checkUpgrade($taskSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 33, $taskSweep['next'])
                === ['written' => 0, 'removed' => 10, 'unchanged' => 0, 'next' => null]
            && $taskSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 33)
                === ['written' => 0, 'removed' => 0, 'unchanged' => 3, 'next' => null]
            && $taskProjection($lifecycleOwner, 33) === [
                ['resource_uid' => $taskUid, 'title' => 'Проверка ACL задачи',
                    'source_fingerprint' => hash('sha256', $taskUid . ':Проверка ACL задачи', true)],
                ['resource_uid' => $nextTaskUid, 'title' => $newTaskTitle,
                    'source_fingerprint' => hash('sha256', $nextTaskUid . ':' . $newTaskTitle, true)],
                ['resource_uid' => $alphaTaskUid, 'title' => 'Задача для сверки',
                    'source_fingerprint' => hash('sha256', $alphaTaskUid . ':Задача для сверки', true)],
            ]
            && (int) $taskState($lifecycleOwner)['revision'] === $taskRevisionBeforeSweep + 2
            && $taskState($lifecycleOwner)['published_generation'] === null
            && $taskState($lifecycleOwner)['published_revision'] === null
            && $taskState($lifecycleOther) === $otherTaskState
            && $taskProjection($lifecycleOwner, 31) === $ownerBeforeSweep
            && $taskProjection($lifecycleOwner, 32) === $ownTasks
            && $taskProjection($lifecycleOther, 31) === $otherBeforeTaskSweep
            && $otherStates() === $beforeTaskWrite && $taskSourceSnapshot() === $sourceBeforeSweep,
            'Обратный проход Tasks изменил источник, соседние поколения, права или ревизию при повторе');
        foreach ([str_repeat('a', 129), 'не ASCII'] as $badTaskCursor) {
            try {
                $taskSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 33, $badTaskCursor);
                checkUpgrade(false, 'Сверка Tasks приняла некорректный курсор');
            } catch (InvalidArgumentException) {
                // Проверяем ширину и кодировку ключа проекции.
            }
        }
        checkUpgrade(Core\ORM::fromTable($indexDb, 'user_roles', 'ur')
            ->where('ur.user_id', '=', $lifecycleOwner)->deleteMatchingRows() > 0,
            'Не выполнен отзыв ролей владельца задачи');
        foreach ([
            fn () => $taskSearch->resolveSearchResults($lifecycleOwner, $taskCandidates),
            fn () => $taskSearch->searchCandidateIds($lifecycleOwner, 'Проверка ACL', 50),
            fn () => $taskSearch->readSearchDraftPage($lifecycleOwner),
            fn () => $taskSearch->saveSearchDraftPage($lifecycleOwner, 31),
            fn () => $taskSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 33),
        ] as $denied) {
            try {
                $denied();
                checkUpgrade(false, 'Tasks выдал метаданные после отзыва роли');
            } catch (DomainException $error) {
                checkUpgrade($error->getCode() === 403, 'Неверный отказ Tasks после отзыва роли');
            }
        }
        checkUpgrade($taskSearch->searchCandidateIds($lifecycleOther, 'Проверка ACL', 50) === [$otherTaskUid]
            && array_keys($taskSearch->resolveSearchResults($lifecycleOther, [$taskUid, $otherTaskUid])) === [$otherTaskUid],
            'Отзыв роли Tasks затронул независимого владельца');
    } finally {
        $indexDb->endTransaction(false);
    }
    checkUpgrade((new App\Services\PermissionService($indexDb))->hasPermission($lifecycleOwner, 'tasks.use'),
        'Тест Tasks не восстановил права после отката');

    // Tasks: реальная синхронизация поисковой ревизии при версионных мутациях.
    require_once $root . '/modules/tasks/services/TaskVersionMutationService.php';
    $taskMutationUid = '00000000000040008000000000001357';
    $taskRollbackUid = '00000000000040008000000000001358';
    $taskRevisionTrigger = $prefix . 'tasks_revision_rollback_probe';
    $taskRevisionTriggerCreated = false;
    $taskMutationService = new App\Services\Tasks\TaskVersionMutationService($indexDb);

    $indexDb->beginTransaction();
    try {
        Core\ORM::insertRow($indexDb, 'tasks', [
            'uid' => $taskMutationUid, 'user_id' => $lifecycleOwner,
            'title' => 'К07 исходная личная задача', 'description' => 'Исходное описание',
        ]);
        Core\ORM::insertRow($indexDb, 'tasks', [
            'uid' => $taskRollbackUid, 'user_id' => $lifecycleOwner,
            'title' => 'К07 задача для проверки отката', 'description' => 'Исходное описание',
        ]);
        $indexDb->endTransaction(true);
    } finally {
        $indexDb->endTransaction(false);
    }

    try {
        checkUpgrade($taskState($lifecycleOwner) === null, 'Для Tasks осталось состояние от предыдущего теста');
        $renamed = $taskMutationService->mutateOwned(
            $lifecycleOwner, $taskMutationUid, 1, 'task-search-title-0001', 'task.update',
            ['title' => 'К07 переименованная личная задача']
        );
        $afterRename = $taskState($lifecycleOwner);
        $renamedTask = $indexDb->fetchOne('SELECT title,version FROM tasks WHERE uid=:uid AND user_id=:owner',
            [':uid' => $taskMutationUid, ':owner' => $lifecycleOwner]);
        checkUpgrade(($renamed['success'] ?? false) === true && (int) ($renamed['version'] ?? 0) === 2
            && (int) ($afterRename['revision'] ?? 0) === 1
            && $renamedTask['title'] === 'К07 переименованная личная задача'
            && (int) $renamedTask['version'] === 2
            && $taskSearch->searchCandidateIds($lifecycleOwner, 'К07 переименованная', 50) === [$taskMutationUid],
            'Переименование личной задачи не увеличило поисковую ревизию ровно один раз');

        $replayed = $taskMutationService->mutateOwned(
            $lifecycleOwner, $taskMutationUid, 1, 'task-search-title-0001', 'task.update',
            ['title' => 'К07 переименованная личная задача']
        );
        checkUpgrade(($replayed['replayed'] ?? false) === true
            && $taskState($lifecycleOwner) === $afterRename
            && (int) $indexDb->fetchValue('SELECT version FROM tasks WHERE uid=:uid',
                [':uid' => $taskMutationUid]) === 2,
            'Повтор версионной команды Tasks повторно увеличил поисковую ревизию');

        $conflict = $taskMutationService->mutateOwned(
            $lifecycleOwner, $taskMutationUid, 1, 'task-search-conflict-0001', 'task.update',
            ['title' => 'К07 конфликтующее название']
        );
        checkUpgrade(($conflict['success'] ?? true) === false
            && ($conflict['error'] ?? '') === 'version_conflict'
            && $taskState($lifecycleOwner) === $afterRename
            && $indexDb->fetchValue('SELECT title FROM tasks WHERE uid=:uid', [':uid' => $taskMutationUid])
                === 'К07 переименованная личная задача',
            'Конфликт версии Tasks изменил источник или поисковую ревизию');

        $description = $taskMutationService->mutateOwned(
            $lifecycleOwner, $taskMutationUid, 2, 'task-search-description-0001', 'task.update',
            ['description' => 'Обновлено только описание']
        );
        checkUpgrade(($description['success'] ?? false) === true
            && (int) ($description['version'] ?? 0) === 3
            && $taskState($lifecycleOwner) === $afterRename,
            'Изменение непоискового поля Tasks увеличило поисковую ревизию');

        $archived = $taskMutationService->mutateOwned(
            $lifecycleOwner, $taskMutationUid, 3, 'task-search-archive-0001', 'task.archive',
            ['archived_at' => '2026-12-17 00:00:00']
        );
        $afterArchive = $taskState($lifecycleOwner);
        checkUpgrade(($archived['success'] ?? false) === true
            && (int) ($archived['version'] ?? 0) === 4
            && (int) ($afterArchive['revision'] ?? 0) === 2
            && $taskSearch->searchCandidateIds($lifecycleOwner, 'К07 переименованная', 50) === [],
            'Архивирование личной задачи не исключило её из поиска с одной ревизией');

        $restored = $taskMutationService->mutateOwned(
            $lifecycleOwner, $taskMutationUid, 4, 'task-search-restore-0001', 'task.restore',
            ['archived_at' => null]
        );
        $afterRestore = $taskState($lifecycleOwner);
        checkUpgrade(($restored['success'] ?? false) === true
            && (int) ($restored['version'] ?? 0) === 5
            && (int) ($afterRestore['revision'] ?? 0) === 3
            && $taskSearch->searchCandidateIds($lifecycleOwner, 'К07 переименованная', 50) === [$taskMutationUid],
            'Восстановление личной задачи не вернуло её в поиск с одной ревизией');

        $deleted = $taskMutationService->mutateOwned(
            $lifecycleOwner, $taskMutationUid, 5, 'task-search-delete-0001', 'task.delete',
            ['is_deleted' => 1, 'deleted_at' => '2026-12-17 00:00:01']
        );
        $beforeRollback = $taskState($lifecycleOwner);
        checkUpgrade(($deleted['success'] ?? false) === true
            && (int) ($deleted['version'] ?? 0) === 6
            && (int) ($beforeRollback['revision'] ?? 0) === 4
            && $taskSearch->searchCandidateIds($lifecycleOwner, 'К07 переименованная', 50) === [],
            'Мягкое удаление личной задачи не исключило её из поиска с одной ревизией');

        $raw->query('CREATE TRIGGER ' . chr(96) . $taskRevisionTrigger . chr(96)
            . ' BEFORE UPDATE ON ' . chr(96) . $prefix . 'workspace_search_generation_state' . chr(96)
            . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='tasks revision rollback probe'");
        $taskRevisionTriggerCreated = true;
        try {
            $taskMutationService->mutateOwned(
                $lifecycleOwner, $taskRollbackUid, 1, 'task-search-rollback-0001', 'task.update',
                ['title' => 'К07 название, которое не должно сохраниться']
            );
            checkUpgrade(false, 'Отказ обновления ревизии не прервал изменение личной задачи');
        } catch (PDOException $error) {
            checkUpgrade((string) ($error->errorInfo[0] ?? $error->getCode()) === '45000',
                'Ожидался контролируемый отказ обновления ревизии Tasks');
        } finally {
            $raw->query('DROP TRIGGER ' . chr(96) . $taskRevisionTrigger . chr(96));
            $taskRevisionTriggerCreated = false;
        }
        $rollbackTask = $indexDb->fetchOne('SELECT title,version FROM tasks WHERE uid=:uid AND user_id=:owner',
            [':uid' => $taskRollbackUid, ':owner' => $lifecycleOwner]);
        $rollbackReceipt = (int) $indexDb->fetchValue(
            'SELECT COUNT(*) FROM mutation_commands WHERE actor_key=:actor AND command_id=:command',
            [':actor' => 'user:' . $lifecycleOwner, ':command' => 'task-search-rollback-0001']
        );
        checkUpgrade($rollbackTask['title'] === 'К07 задача для проверки отката'
            && (int) $rollbackTask['version'] === 1
            && $taskState($lifecycleOwner) === $beforeRollback
            && $rollbackReceipt === 0 && !$indexDb->inTransaction(),
            'Отказ ревизии Tasks не откатил источник, версию и квитанцию одной транзакцией');
    } finally {
        if ($taskRevisionTriggerCreated) {
            $raw->query('DROP TRIGGER ' . chr(96) . $taskRevisionTrigger . chr(96));
        }
        if ($indexDb->inTransaction()) {
            $indexDb->endTransaction(false);
        }
        $indexDb->execute('DELETE FROM mutation_commands WHERE actor_key=:actor AND command_id LIKE :command_prefix',
            [':actor' => 'user:' . $lifecycleOwner, ':command_prefix' => 'task-search-%']);
        $indexDb->execute('DELETE FROM tasks WHERE uid IN (:uid,:rollback_uid)',
            [':uid' => $taskMutationUid, ':rollback_uid' => $taskRollbackUid]);
        $indexDb->execute('DELETE FROM workspace_search_generation_state WHERE owner_user_id=:owner AND module_id=:module',
            [':owner' => $lifecycleOwner, ':module' => 'tasks']);
    }
    echo "Tasks: версионные изменения источника, ревизии, повторы, конфликты и откат подтверждены\n";

    // Повторно используем отдельное соединение с коротким таймаутом блокировки.
    $taskGrant = $noteAclDb->fetchOne('SELECT rp.role_id,rp.permission_id,rp.granted_at
        FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id
        JOIN permissions p ON p.id=rp.permission_id WHERE ur.user_id=:owner AND p.code=:code',
        [':owner' => $lifecycleOwner, ':code' => 'tasks.use']);
    checkUpgrade($taskGrant !== null, 'Нет исходной выдачи Tasks');
    $taskGrantParams = [':role' => $taskGrant['role_id'], ':permission' => $taskGrant['permission_id']];
    $revokeTaskGrant = static fn () => $noteAclDb->execute(
        'DELETE FROM role_permissions WHERE role_id=:role AND permission_id=:permission', $taskGrantParams);
    $taskPermissions = new App\Services\PermissionService($indexDb);
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $indexDb->beginTransaction();
    $taskRevoked = false;
    try {
        checkUpgrade($taskPermissions->hasPermission($lifecycleOwner, 'tasks.use'), 'Нет исходного права Tasks');
        $taskRevoked = $revokeTaskGrant() === 1;
        checkUpgrade($taskRevoked && $taskPermissions->hasPermission($lifecycleOwner, 'tasks.use'),
            'Не воспроизведён прежний снимок Tasks');
        foreach ([
            fn () => $taskSearch->readSearchDraftPage($lifecycleOwner),
            fn () => $taskSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 33),
        ] as $operation) {
            try {
                $operation();
                checkUpgrade(false, 'Черновик Tasks использовал право из прежнего снимка');
            } catch (DomainException $error) {
                checkUpgrade($error->getCode() === 403, 'Неверный отказ черновика Tasks');
            }
        }
    } finally {
        $indexDb->endTransaction(false);
        if ($taskRevoked) {
            $noteAclDb->execute('INSERT INTO role_permissions (role_id,permission_id,granted_at)
                VALUES (:role,:permission,:granted_at)', $taskGrantParams + [':granted_at' => $taskGrant['granted_at']]);
        }
    }
    $indexDb->beginTransaction();
    try {
        checkUpgrade($taskSearch->readSearchDraftPage($lifecycleOwner) === []
            && $taskState($lifecycleOwner) === null && $taskState($lifecycleOther) === null
            && $taskProjection($lifecycleOwner, 31) === [] && $taskProjection($lifecycleOther, 31) === []
            && $taskProjection($lifecycleOwner, 32) === [] && $taskProjection($lifecycleOwner, 33) === [],
            'Откат оставил тестовые задачи или черновик');
        $noteAclDb->beginTransaction();
        try {
            $revokeTaskGrant();
            checkUpgrade(false, 'Отзыв права Tasks обошёл блокировку источника');
        } catch (PDOException $error) {
            checkUpgrade((int) ($error->errorInfo[1] ?? 0) === 1205, 'Ожидался таймаут блокировки Tasks');
        } finally {
            $noteAclDb->endTransaction(false);
        }
    } finally {
        $indexDb->endTransaction(false);
    }
    foreach ([
        fn () => $taskSearch->readSearchDraftPage($lifecycleOwner),
        fn () => $taskSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 33),
    ] as $operation) {
        try {
            $operation();
            checkUpgrade(false, 'Черновик Tasks допустил чтение без транзакции');
        } catch (LogicException $error) {
            checkUpgrade(!$indexDb->inTransaction(), 'Отказ черновика Tasks оставил транзакцию');
        }
    }
    echo "Tasks: источник черновика, текущая ACL и блокировка отзыва подтверждены\n";
    echo "Tasks: непубличная запись страниц, изоляция, повтор и откат подтверждены\n";
    echo "Tasks: обратный проход, удаление, курсор и повтор подтверждены\n";

    // Tasks: изолированный индексный поиск, безопасные границы и прямой резервный путь.
    $taskIndexDirect = new Modules\Tasks\TasksCalendarLinkProvider($indexDb);
    $taskIndexEnabled = new Modules\Tasks\TasksCalendarLinkProvider($indexDb, usePublishedSearchIndex: true);
    $taskIndexProbe = new ReflectionMethod(Modules\Tasks\TasksCalendarLinkProvider::class, 'indexedSearchCandidates');
    $taskIndexGeneration = 41;
    $taskIndexUids = [];
    $taskIndexWideUids = [];
    $indexDb->beginTransaction();
    try {
        for ($i = 1; $i <= 501; $i++) {
            $uid = sprintf('c%031x', $i);
            $title = $i <= 2
                ? sprintf('Широкий запрос %02d · Узкий индекс %%_', $i) . ($i === 1 ? ' · Редкий маркер Tasks' : '')
                : ($i <= 51 ? sprintf('Широкий запрос %02d', $i) : sprintf('Контрольная задача %03d', $i));
            Core\ORM::insertRow($indexDb, 'tasks', [
                'uid' => $uid, 'user_id' => $lifecycleOwner, 'title' => $title,
                'description' => 'Не индексировать описание',
            ]);
            $taskIndexUids[] = $uid;
            if ($i <= 51) $taskIndexWideUids[] = $uid;
        }
        $after = 0;
        do {
            $page = $taskIndexDirect->saveSearchDraftPage($lifecycleOwner, $taskIndexGeneration, $after);
            $after = $page['next'] ?? null;
        } while ($after !== null);
        $indexDb->endTransaction(true);
    } catch (Throwable $error) {
        $indexDb->endTransaction(false);
        throw $error;
    }
    $taskIndexVerification = $taskIndexDirect->verifySearchMetadataDraftSnapshotWithRevision(
        $lifecycleOwner, $taskIndexGeneration
    );
    checkUpgrade($taskIndexVerification['status'] === 'matched' && $taskIndexVerification['revision'] !== null,
        'Изолированный черновик Tasks не прошёл полную сверку');
    checkUpgrade($taskIndexProbe->invoke($taskIndexEnabled, $lifecycleOwner, 'Узкий индекс', 50) === null
        && $taskIndexEnabled->searchCandidateIds($lifecycleOwner, 'Узкий индекс', 50)
            === $taskIndexDirect->searchCandidateIds($lifecycleOwner, 'Узкий индекс', 50),
        'Неопубликованный индекс Tasks использован вместо прямого поиска');
    $indexDb->beginTransaction();
    try {
        Core\WorkspaceSearchDraftStorage::lockState($indexDb, $lifecycleOwner, 'tasks', true);
        checkUpgrade(Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'tasks')
            ->updateMatchingRows([
                'published_generation' => $taskIndexGeneration,
                'published_revision' => $taskIndexVerification['revision'],
            ]) === 1, 'Не установлен изолированный указатель Tasks');
        $indexDb->endTransaction(true);
    } catch (Throwable $error) {
        $indexDb->endTransaction(false);
        throw $error;
    }
    foreach (['Узкий индекс', 'узкий индекс', '%_', '%', '_', 'несуществующий маркер'] as $term) {
        foreach ([1, 50] as $limit) {
            $expected = $taskIndexDirect->searchCandidateIds($lifecycleOwner, $term, $limit);
            $indexedRows = $taskIndexProbe->invoke($taskIndexEnabled, $lifecycleOwner, $term, $limit);
            checkUpgrade(is_array($indexedRows) && array_column($indexedRows, 'uid') === $expected
                && $taskIndexEnabled->searchCandidateIds($lifecycleOwner, $term, $limit) === $expected
                && $taskIndexEnabled->resolveSearchResults($lifecycleOwner, $expected)
                    === $taskIndexDirect->resolveSearchResults($lifecycleOwner, $expected)
                && !$indexDb->inTransaction(),
                'Индекс Tasks расходится с прямым поиском: ' . $term . '/' . $limit);
        }
    }
    checkUpgrade($taskIndexEnabled->searchCandidateIds($lifecycleOwner, 'Узкий индекс', 50)
        === [$taskIndexUids[1], $taskIndexUids[0]],
        'Индекс Tasks нарушил точный порядок id DESC');
    $wideExpected = $taskIndexDirect->searchCandidateIds($lifecycleOwner, 'Широкий запрос', 50);
    checkUpgrade($taskIndexProbe->invoke($taskIndexEnabled, $lifecycleOwner, 'Широкий запрос', 50) === null
        && count($wideExpected) === 50
        && $wideExpected === array_slice(array_reverse($taskIndexWideUids), 0, 50)
        && $taskIndexEnabled->searchCandidateIds($lifecycleOwner, 'Широкий запрос', 50) === $wideExpected
        && $taskIndexEnabled->resolveSearchResults($lifecycleOwner, $wideExpected)
            === $taskIndexDirect->resolveSearchResults($lifecycleOwner, $wideExpected),
        'Широкий индекс Tasks не перешёл на полный прямой поиск');
    $literalTaskUids = $taskIndexDirect->searchCandidateIds($lifecycleOwner, '%_', 50);
    $rareTaskUids = $taskIndexDirect->searchCandidateIds($lifecycleOwner, 'Редкий маркер Tasks', 50);
    $missingTaskUids = $taskIndexDirect->searchCandidateIds($lifecycleOwner, 'несуществующий маркер', 50);
    checkUpgrade(count($literalTaskUids) === 2 && $rareTaskUids === [$taskIndexUids[0]] && $missingTaskUids === [],
        'Фикстура профиля Tasks не содержит буквальный, редкий и отсутствующий сценарии');
    $tasksProfile = profileWorkspaceSearch($pdo, $indexDb, $lifecycleOwner, $taskIndexDirect, $taskIndexEnabled,
        fn (string $term, int $limit): ?array => $taskIndexProbe->invoke($taskIndexEnabled, $lifecycleOwner, $term, $limit),
        ['wide' => 'Широкий запрос', 'literal' => '%_', 'rare' => 'Редкий маркер Tasks',
            'miss' => 'несуществующий маркер'],
        ['wide']);
    echo 'TASKS_SEARCH_PROFILE ' . json_encode([
        'schema' => 1, 'db' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
        'php' => PHP_VERSION, 'prefix' => $prefix, 'composition' => getenv('UPGRADE_COMPOSITION'),
        'active_tasks' => 501, 'warmups_per_mode' => 4,
        'scope' => 'provider_candidates_and_resolution_without_http',
        'results' => $tasksProfile,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    $publishedTaskState = $taskState($lifecycleOwner);
    $publishedTaskProjection = $taskProjection($lifecycleOwner, $taskIndexGeneration);
    $staleTaskUid = $taskIndexUids[500];
    $indexDb->beginTransaction();
    try {
        Core\WorkspaceSearchDraftStorage::lockState($indexDb, $lifecycleOwner, 'tasks', true);
        checkUpgrade(Core\ORM::fromTable($indexDb, 'tasks', 't')->where('t.user_id', '=', $lifecycleOwner)
            ->where('t.uid', '=', $staleTaskUid)->updateMatchingRows(['title' => 'Уникальный после публикации']) === 1,
            'Не изменён источник для проверки устаревшего указателя Tasks');
        Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $lifecycleOwner, 'tasks');
        $indexDb->endTransaction(true);
    } catch (Throwable $error) {
        $indexDb->endTransaction(false);
        throw $error;
    }
    $staleTaskState = $taskState($lifecycleOwner);
    checkUpgrade((int) $staleTaskState['revision'] === (int) $publishedTaskState['revision'] + 1
        && $staleTaskState['published_generation'] === $publishedTaskState['published_generation']
        && $staleTaskState['published_revision'] === $publishedTaskState['published_revision']
        && $taskIndexProbe->invoke($taskIndexEnabled, $lifecycleOwner, 'Широкий запрос', 50) === null
        && $taskIndexEnabled->searchCandidateIds($lifecycleOwner, 'Широкий запрос', 50)
            === $taskIndexDirect->searchCandidateIds($lifecycleOwner, 'Широкий запрос', 50)
        && $taskIndexEnabled->searchCandidateIds($lifecycleOwner, 'Уникальный после публикации', 50) === [$staleTaskUid]
        && $taskIndexEnabled->resolveSearchResults($lifecycleOwner, [$staleTaskUid]) ===
            $taskIndexDirect->resolveSearchResults($lifecycleOwner, [$staleTaskUid])
        && $taskProjection($lifecycleOwner, $taskIndexGeneration) === $publishedTaskProjection,
        'Устаревший индекс Tasks не вернул прямую актуальную выдачу');
    $taskIndexRevoked = $revokeTaskGrant() === 1;
    checkUpgrade($taskIndexRevoked, 'Не удалось отозвать tasks.use для проверки индексной ACL');
    try {
        foreach ([
            fn () => $taskIndexEnabled->searchCandidateIds($lifecycleOwner, 'Широкий запрос', 50),
            fn () => $taskIndexEnabled->resolveSearchResults($lifecycleOwner, [$staleTaskUid]),
        ] as $denied) {
            try {
                $denied();
                checkUpgrade(false, 'Индекс Tasks обошёл отзыв доступа');
            } catch (DomainException $error) {
                checkUpgrade($error->getCode() === 403, 'Неверный отказ индексного поиска Tasks');
            }
        }
    } finally {
        $noteAclDb->execute('INSERT INTO role_permissions (role_id,permission_id,granted_at)
            VALUES (:role,:permission,:granted_at)', $taskGrantParams + [':granted_at' => $taskGrant['granted_at']]);
    }
    $indexDb->beginTransaction();
    try {
        $deletedTasks = Core\ORM::fromTable($indexDb, 'tasks', 't')->where('t.user_id', '=', $lifecycleOwner)
            ->whereGroup(static function (Core\ORM $uids) use ($taskIndexUids): void {
                foreach ($taskIndexUids as $uid) $uids->whereOR('t.uid', '=', $uid);
            })->deleteMatchingRows();
        $deletedMetadata = Core\ORM::fromTable($indexDb, 'workspace_search_metadata', 'i')
            ->where('i.owner_user_id', '=', $lifecycleOwner)->where('i.module_id', '=', 'tasks')
            ->where('i.generation', '=', $taskIndexGeneration)->deleteMatchingRows();
        $deletedState = Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $lifecycleOwner, 'tasks')
            ->deleteMatchingRows();
        checkUpgrade($deletedTasks === count($taskIndexUids) && $deletedMetadata === count($taskIndexUids) && $deletedState === 1,
            'Не удалены тестовые данные индексного поиска Tasks');
        $indexDb->endTransaction(true);
    } catch (Throwable $error) {
        $indexDb->endTransaction(false);
        throw $error;
    }
    checkUpgrade($taskState($lifecycleOwner) === null && $taskProjection($lifecycleOwner, $taskIndexGeneration) === [],
        'Изолированный тест оставил состояние или метаданные Tasks');
    echo "Tasks: изолированный индексный поиск, порядок, широкий запрос, устаревание и ACL подтверждены\n";

    // Files: недоступный предок должен скрыть даже сохранившуюся активную запись файла.
    require_once $root . '/modules/files/services/FileShareService.php';
    $fileSearch = new App\Services\FileShareService($indexDb);
    $indexDb->beginTransaction();
    try {
        $insertFile = static function (array $data) use ($indexDb, $lifecycleOwner): int {
            Core\ORM::insertRow($indexDb, 'user_files', $data + ['user_id' => $lifecycleOwner]);
            return (int) $indexDb->lastInsertId();
        };
        $rootFolder = $insertFile(['uid' => 'acl-search-root-13', 'name' => 'Корневая папка', 'type' => 'folder']);
        $nestedFolder = $insertFile(['uid' => 'acl-search-nested-13', 'name' => 'Вложенная папка',
            'type' => 'folder', 'parent_id' => $rootFolder]);
        $hiddenUid = 'acl-search-nested-file-13';
        $hiddenId = $insertFile(['uid' => $hiddenUid, 'name' => 'ACL поиск вложенный',
            'type' => 'file', 'extension' => 'txt', 'parent_id' => $nestedFolder]);
        $controlUid = 'acl-search-control-file-13';
        $controlId = $insertFile(['uid' => $controlUid, 'name' => 'ACL поиск независимый',
            'type' => 'file', 'extension' => 'txt']);
        Core\ORM::insertRow($indexDb, 'user_files', ['uid' => 'acl-search-foreign-file-13',
            'name' => 'ACL поиск чужой', 'type' => 'file', 'user_id' => $lifecycleOther]);
        $foreignId = (int) $indexDb->lastInsertId();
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

        $draftHidden = ['id' => $hiddenId, 'uid' => $hiddenUid, 'name' => 'ACL поиск вложенный'];
        $draftControl = ['id' => $controlId, 'uid' => $controlUid, 'name' => 'ACL поиск независимый'];
        checkUpgrade($fileSearch->readSearchDraftPage($lifecycleOwner, 0, 50, $foreignId)
                === ['items' => [$draftHidden, $draftControl], 'next' => null]
            && $fileSearch->readSearchDraftPage($lifecycleOwner, 0, 1, $foreignId)
                === ['items' => [$draftHidden], 'next' => $hiddenId]
            && $fileSearch->readSearchDraftPage($lifecycleOwner, $hiddenId, 1, $foreignId)
                === ['items' => [$draftControl], 'next' => $controlId]
            && $fileSearch->readSearchDraftPage($lifecycleOwner, $controlId, 1, $foreignId)
                === ['items' => [], 'next' => null],
            'Черновик Files нарушил границы, порядок или область метаданных');

        $rootRow = Core\ORM::fromTable($indexDb, 'user_files', 'f')
            ->where('f.id', '=', $rootFolder)->where('f.user_id', '=', $lifecycleOwner);
        checkUpgrade($rootRow->updateMatchingRows(['is_deleted' => 1]) === 1,
            'Не выполнено удаление верхней папки');
        checkUpgrade((int) $indexDb->fetchValue('SELECT is_deleted FROM user_files WHERE id=:id',
            [':id' => $hiddenId]) === 0, 'Сценарий должен сохранить активную запись дочернего файла');
        checkUpgrade($fileSearch->resolveSearchResults($lifecycleOwner, $fileCandidates) === [
                $controlUid => $expectedControl,
            ] && $fileSearch->searchCandidateIds($lifecycleOwner, 'ACL поиск', 50) === [$controlUid]
            && $fileSearch->personalFileCard($lifecycleOwner, $hiddenUid) === null,
            'Недоступный предок раскрыл название, ссылку или карточку файла');
        checkUpgrade($fileSearch->readSearchDraftPage($lifecycleOwner, 0, 1, $foreignId)
                === ['items' => [], 'next' => $hiddenId]
            && $fileSearch->readSearchDraftPage($lifecycleOwner, $hiddenId, 50, $foreignId)
                === ['items' => [$draftControl], 'next' => null],
            'Скрытая страница Files остановила курсор или раскрыла метаданные');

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
            checkUpgrade(Core\ORM::fromTable($indexDb, 'user_files', 'f')->where('f.id', '=', $rowId)
                ->where('f.user_id', '=', $lifecycleOwner)->deleteMatchingRows() === 1,
                'Не удалена временная фикстура узкого окна поиска Files');
        }

        $fileState = static fn (int $owner): ?array => Core\WorkspaceSearchDraftStorage::revisionRow($indexDb, $owner, 'files')->firstRow();
        $fileProjection = static fn (int $owner, int $generation): array => Core\ORM::fromTable(
            $indexDb, 'workspace_search_metadata', 'i', 'i.resource_uid', 'i.title')
            ->where('i.owner_user_id', '=', $owner)->where('i.module_id', '=', 'files')
            ->where('i.generation', '=', $generation)->orderBy('i.resource_uid', 'ASC')->rows();
        checkUpgrade($fileSearch->saveSearchDraftPage($lifecycleOwner, 41, 0, 1, $foreignId)
                === ['written' => 0, 'unchanged' => 0, 'next' => $hiddenId]
            && $fileProjection($lifecycleOwner, 41) === [] && (int) $fileState($lifecycleOwner)['revision'] === 0,
            'Сохранение скрытой страницы Files потеряло курсор или изменило проекцию');
        $savedFile = ['resource_uid' => $controlUid, 'title' => 'ACL поиск независимый'];
        checkUpgrade($fileSearch->saveSearchDraftPage($lifecycleOwner, 41, $hiddenId, 50, $foreignId)
                === ['written' => 1, 'unchanged' => 0, 'next' => null]
            && $fileSearch->saveSearchDraftPage($lifecycleOwner, 41, $hiddenId, 50, $foreignId)
                === ['written' => 0, 'unchanged' => 1, 'next' => null]
            && $fileProjection($lifecycleOwner, 41) === [$savedFile]
            && (int) $fileState($lifecycleOwner)['revision'] === 1,
            'Запись и повтор Files нарушили метаданные или ревизию');
        checkUpgrade($fileSearch->saveSearchDraftPage($lifecycleOther, 41)['written'] === 1
            && $fileSearch->saveSearchDraftPage($lifecycleOwner, 42)['written'] === 1
            && $fileProjection($lifecycleOther, 41) === [
                ['resource_uid' => 'acl-search-foreign-file-13', 'title' => 'ACL поиск чужой']]
            && $fileProjection($lifecycleOwner, 41) === [$savedFile]
            && $fileProjection($lifecycleOwner, 42) === [$savedFile],
            'Черновики Files нарушили изоляцию владельцев или поколений');
        $beforePublication = $fileState($lifecycleOwner);
        try {
            $indexDb->execute("UPDATE workspace_search_generation_state SET published_generation=41, published_revision=revision
                WHERE owner_user_id=:owner AND module_id='files'", [':owner' => $lifecycleOwner]);
            checkUpgrade(false, 'Схема разрешила публикацию Files');
        } catch (PDOException) {
            // До отдельной задачи публикация запрещена даже при согласованной паре.
        }
        checkUpgrade($fileState($lifecycleOwner) === $beforePublication, 'Запрещённая публикация изменила состояние');

        checkUpgrade($rootRow->updateMatchingRows(['is_deleted' => 0]) === 1,
            'Не восстановлена верхняя папка');
        $restored = $fileSearch->resolveSearchResults($lifecycleOwner, $fileCandidates);
        checkUpgrade($fileSearch->searchCandidateIds($lifecycleOwner, 'ACL поиск', 50) === $fileCandidates
            && $restored == $before && $fileSearch->personalFileCard($lifecycleOwner, $hiddenUid) !== null,
            'Files не восстановил разрешённый доступ после восстановления папки');
        checkUpgrade($fileSearch->readSearchDraftPage($lifecycleOwner, 0, 50, $foreignId)
            === ['items' => [$draftHidden, $draftControl], 'next' => null],
            'Черновик Files не восстановил доступ после восстановления папки');
        checkUpgrade($fileSearch->saveSearchDraftPage($lifecycleOwner, 41)['written'] === 1
            && count($fileProjection($lifecycleOwner, 41)) === 2
            && $fileProjection($lifecycleOwner, 42) === [$savedFile]
            && (int) $fileState($lifecycleOwner)['revision'] === 3,
            'Восстановление папки не обновило только выбранный черновик Files');

        // Сверка уже сохранённых UID, включая исчезнувшие из источника.
        $goneUid = 'acl-search-gone-file-13';
        $goneId = $insertFile(['uid' => $goneUid, 'name' => 'Удаляемый файл', 'type' => 'file']);
        $staleUids = [strtoupper($controlUid), 'acl-search-foreign-file-13', 'acl-search-root-13', 'bad uid', $goneUid];
        for ($i = 0; $i < 51; $i++) {
            $staleUids[] = sprintf('zz-files-stale-%02d', $i);
        }
        foreach ($staleUids as $uid) {
            Core\WorkspaceSearchDraftStorage::writeMetadata($indexDb, $lifecycleOwner, 'files', 41, $uid, 'Старая запись');
        }
        Core\ORM::fromTable($indexDb, 'user_files', 'f')->where('f.id', '=', $goneId)->deleteMatchingRows();
        $rootRow->updateMatchingRows(['is_deleted' => 1]);
        $draftControl['name'] = 'ACL поиск переименованный';
        Core\ORM::fromTable($indexDb, 'user_files', 'f')->where('f.id', '=', $controlId)
            ->updateMatchingRows(['name' => $draftControl['name']]);
        $oldOther = $fileProjection($lifecycleOther, 41);
        $oldNeighbor = $fileProjection($lifecycleOwner, 42);
        $cursor = $fileProjection($lifecycleOwner, 41)[49]['resource_uid'];
        $sweep = $fileSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 41);
        checkUpgrade($sweep === ['written' => 1, 'removed' => 49, 'unchanged' => 0, 'next' => $cursor]
            && (int) $fileState($lifecycleOwner)['revision'] === 4,
            'Обратный проход Files неверно обновил страницу или курсор');
        checkUpgrade($fileSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 41, $cursor)
                === ['written' => 0, 'removed' => 8, 'unchanged' => 0, 'next' => null]
            && (int) $fileState($lifecycleOwner)['revision'] === 5,
            'Обратный проход Files потерял остаток после удаления курсорной строки');
        $renamedFile = ['resource_uid' => $controlUid, 'title' => $draftControl['name']];
        checkUpgrade($fileProjection($lifecycleOwner, 41) === [$renamedFile]
            && $fileProjection($lifecycleOwner, 42) === $oldNeighbor
            && $fileProjection($lifecycleOther, 41) === $oldOther,
            'Обратный проход Files нарушил ACL или изоляцию поколения');
        checkUpgrade($fileSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 41)
                === ['written' => 0, 'removed' => 0, 'unchanged' => 1, 'next' => null]
            && (int) $fileState($lifecycleOwner)['revision'] === 5,
            'Повтор обратного прохода Files изменил неизменную ревизию');
        $rootRow->updateMatchingRows(['is_deleted' => 0]);
        checkUpgrade($fileSearch->saveSearchDraftPage($lifecycleOwner, 41)['written'] === 1
            && (int) $fileState($lifecycleOwner)['revision'] === 6,
            'Восстановление предка не вернуло файл в черновик');
        Core\ORM::fromTable($indexDb, 'user_files', 'f')->where('f.id', '=', $hiddenId)
            ->updateMatchingRows(['is_deleted' => 1]);
        checkUpgrade($fileSearch->readSearchDraftPage($lifecycleOwner, 0, 50, $foreignId)
            === ['items' => [$draftControl], 'next' => null], 'Черновик Files выдал удалённый файл');
        checkUpgrade($fileSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 41)
                === ['written' => 0, 'removed' => 1, 'unchanged' => 1, 'next' => null]
            && $fileProjection($lifecycleOwner, 41) === [$renamedFile]
            && (int) $fileState($lifecycleOwner)['revision'] === 7,
            'Обратный проход Files оставил мягко удалённый файл');
        Core\ORM::fromTable($indexDb, 'user_roles', 'ur')->where('ur.user_id', '=', $lifecycleOwner)->deleteMatchingRows();
        try {
            $fileSearch->readSearchDraftPage($lifecycleOwner, 0, 50, $foreignId);
            checkUpgrade(false, 'Черновик Files принял отозванное право');
        } catch (DomainException $error) {
            checkUpgrade($error->getCode() === 403, 'Черновик Files неверно отклонил отзыв права');
        }
        try {
            $fileSearch->reconcileSearchMetadataDraftPage($lifecycleOwner, 41);
            checkUpgrade(false, 'Обратный проход Files принял отозванное право');
        } catch (DomainException $error) {
            checkUpgrade($error->getCode() === 403, 'Обратный проход Files неверно отклонил отзыв права');
        }
        checkUpgrade($fileProjection($lifecycleOwner, 41) === [$renamedFile]
            && (int) $fileState($lifecycleOwner)['revision'] === 7,
            'Отказ обратного прохода Files изменил черновик');
    } finally {
        $indexDb->endTransaction(false);
    }
    try {
        $fileSearch->readSearchDraftPage($lifecycleOwner);
        checkUpgrade(false, 'Черновик Files принял чтение без транзакции');
    } catch (LogicException) {
        // Блокирующее чтение допускается только в транзакции.
    }
    checkUpgrade($fileState($lifecycleOwner) === null && $fileState($lifecycleOther) === null
        && $fileProjection($lifecycleOwner, 41) === [] && $fileProjection($lifecycleOwner, 42) === []
        && $fileProjection($lifecycleOther, 41) === [], 'Откат оставил проекцию или ревизию Files');
    echo "Files: источник, запись и обратный проход черновика, курсор, ACL, изоляция и откат подтверждены\n";

    $events = new Modules\Calendar\Services\CalendarEventService($indexDb);
    $payload = ['title' => 'Исходный заголовок', 'description' => 'Не копировать', 'location' => 'Не копировать',
        'starts_at' => '2026-12-01T10:00', 'timezone' => 'UTC', 'all_day' => false, 'reminder_offsets' => []];
    $draft = static fn (int $owner, int $gen): array =>
        Core\ORM::fromTable($indexDb, 'workspace_search_metadata', 'i', 'i.resource_uid', 'i.title')
            ->where('i.owner_user_id', '=', $owner)->where('i.module_id', '=', 'calendar')
            ->where('i.generation', '=', $gen)->orderBy('i.resource_uid', 'ASC')->rows();
    $readRevision = static fn (int $owner): ?array =>
        Core\ORM::fromTable($indexDb, 'workspace_search_generation_state', 's',
            's.revision', 's.published_generation', 's.published_revision')
            ->where('s.owner_user_id', '=', $owner)->where('s.module_id', '=', 'calendar')->firstRow();
    $revision = static fn (int $owner): int => (int) ($readRevision($owner)['revision'] ?? 0);
    $directSearch = new Modules\Calendar\CalendarCapability(searchDb: $indexDb);
    $indexedSearch = new Modules\Calendar\CalendarCapability(searchDb: $indexDb, usePublishedSearchIndex: true);
    putenv($draftEnv);
    checkUpgrade($directSearch->searchCandidateIds($lifecycleOwner, 'заголовок', 50) === []
        && $indexedSearch->searchCandidateIds($lifecycleOwner, 'заголовок', 50) === []
        && !$indexDb->inTransaction(), 'Отсутствующее состояние не переключилось на прямой поиск');
    checkUpgrade($readRevision($lifecycleOwner) === null, 'У нового владельца уже есть состояние индекса');
    checkUpgrade($calendar->verifySearchMetadataDraftSnapshotWithRevision($indexDb, $lifecycleOwner, 7)
        === ['status' => 'matched', 'revision' => null] && $readRevision($lifecycleOwner) === null,
        'Снимок без состояния выдал ревизию или создал строку');
    checkUpgrade($calendar->publishSearchMetadataDraft($indexDb, $lifecycleOwner, 7) === 'no_state'
        && $readRevision($lifecycleOwner) === null, 'Публикация создала отсутствующее состояние');
    $oldEvent = $events->createForUser($lifecycleOwner, $payload);
    checkUpgrade($revision($lifecycleOwner) === 1, 'Создание без пилота не увеличило ревизию');
    checkUpgrade($indexedSearch->searchCandidateIds($lifecycleOwner, 'заголовок', 50) === [$oldEvent['uid']],
        'Неопубликованный источник пропал из резервного поиска');
    checkUpgrade($draft($lifecycleOwner, 7) === [], 'Выключенный пилот создал проекцию');
    $events->cancelForUser($lifecycleOwner, $oldEvent['uid']);
    checkUpgrade($revision($lifecycleOwner) === 2, 'Отмена без пилота не увеличила ревизию');
    putenv($draftEnv . '=7');
    $event = $events->createForUser($lifecycleOwner, $payload);
    $uid = $event['uid'];
    checkUpgrade($revision($lifecycleOwner) === 4, 'Источник и проекция не увеличили общую ревизию');
    checkUpgrade($draft($lifecycleOwner, 7) === [['resource_uid' => $uid, 'title' => $payload['title']]]
        && $calendar->verifySearchMetadataDraft($indexDb, $lifecycleOwner, 7) === 'matched',
        'Создание события не обновило черновик');
    $indexDb->beginTransaction();
    try {
        $calendar->refreshSearchMetadata($indexDb, $lifecycleOwner, $uid, 8);
        checkUpgrade($revision($lifecycleOwner) === 5
            && $calendar->refreshSearchMetadata($indexDb, $lifecycleOwner, $uid, 8) === 'unchanged'
            && $revision($lifecycleOwner) === 5, 'Повтор проекции изменил ревизию');
        $indexDb->endTransaction(true);
    } catch (Throwable $e) {
        $indexDb->endTransaction(false);
        throw $e;
    }
    try {
        $events->updateForUser($lifecycleOther, $uid, array_replace($payload, ['title' => 'Чужое']));
        checkUpgrade(false, 'Допустили изменение чужого события');
    } catch (DomainException $error) {
        checkUpgrade($error->getCode() === 404 && $draft($lifecycleOther, 7) === []
            && $readRevision($lifecycleOther) === null, 'Изменили чужой черновик или оставили ревизию отказа');
    }
    $new = array_replace($payload, ['title' => 'Новое название']);
    $events->updateForUser($lifecycleOwner, $uid, $new);
    checkUpgrade($revision($lifecycleOwner) === 7, 'Переименование не изменило обе ревизии');
    checkUpgrade($draft($lifecycleOwner, 7) === [['resource_uid' => $uid, 'title' => $new['title']]]
        && $draft($lifecycleOwner, 8) === [['resource_uid' => $uid, 'title' => $payload['title']]],
        'Переименование не сохранило изоляцию поколений');


    // Право Calendar может исчезнуть между обычным снимком и записью индекса.
    // Два соединения, реальные строки RBAC; настройки роли восстанавливаются точно.
    $aclPdo = (new InstallerDatabaseService())->connect($host, $port, $dbName, $user, $password);
    $aclPdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $aclDb = Core\DatabaseManager::forConnection($aclPdo);
    $aclGrants = $aclDb->fetchAll('SELECT rp.role_id,rp.permission_id,rp.granted_at
        FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id
        JOIN permissions p ON p.id=rp.permission_id
        WHERE ur.user_id=:owner AND p.code=:code',
        [':owner' => $lifecycleOwner, ':code' => 'calendar.use']);
    checkUpgrade(count($aclGrants) === 1, 'Нужна единственная выдача Calendar тестовому владельцу');
    $aclGrant = $aclGrants[0];
    $aclParams = [':role' => $aclGrant['role_id'], ':permission' => $aclGrant['permission_id']];
    $revokeGrant = static fn () => $aclDb->execute(
        'DELETE FROM role_permissions WHERE role_id=:role AND permission_id=:permission', $aclParams);
    $aclEventId = (int) $indexDb->fetchValue('SELECT id FROM calendar_events WHERE uid=:uid', [':uid' => $uid]);
    $aclState = $readRevision($lifecycleOwner);
    $aclPermission = new App\Services\PermissionService($indexDb);
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $indexDb->beginTransaction();
    $revoked = false;
    try {
        checkUpgrade($aclPermission->hasPermission($lifecycleOwner, 'calendar.use'), 'Нет исходного права Calendar');
        $revoked = $revokeGrant() === 1;
        checkUpgrade($revoked && $aclPermission->hasPermission($lifecycleOwner, 'calendar.use'),
            'Не воспроизведён прежний снимок после коммита отзыва');
        foreach ([
            fn () => $calendar->refreshSearchMetadata($indexDb, $lifecycleOwner, $uid, 101),
            fn () => $calendar->seedSearchMetadataRange($indexDb, $lifecycleOwner, 101, $aclEventId - 1, $aclEventId),
            fn () => $calendar->reconcileSearchMetadataDraftPage($indexDb, $lifecycleOwner, 101),
            fn () => $calendar->advanceSearchMetadataDraft($indexDb, $lifecycleOwner, 101, []),
            fn () => $calendar->verifySearchMetadataDraft($indexDb, $lifecycleOwner, 7),
        ] as $denied) {
            try {
                $denied();
                checkUpgrade(false, 'Операция индекса использовала право из устаревшего снимка');
            } catch (DomainException $error) {
                checkUpgrade($error->getCode() === 403, 'Неверный отказ после параллельного отзыва права');
            }
        }
        try {
            $calendar->verifySearchMetadataDraftSnapshot($aclDb, $lifecycleOwner, 7);
            checkUpgrade(false, 'Полная сверка допустила пользователя после отзыва права');
        } catch (DomainException $error) {
            checkUpgrade($error->getCode() === 403 && !$aclDb->inTransaction(),
                'Полная сверка вернула неверный отказ или оставила снимок');
        }
        checkUpgrade($draft($lifecycleOwner, 101) === [] && $readRevision($lifecycleOwner) === $aclState,
            'Отказ изменил проекцию или ревизию');
    } finally {
        $indexDb->endTransaction(false);
        if ($revoked) {
            $aclDb->execute('INSERT INTO role_permissions (role_id,permission_id,granted_at)
                VALUES (:role,:permission,:granted_at)', $aclParams + [':granted_at' => $aclGrant['granted_at']]);
        }
    }
    checkUpgrade($aclPermission->hasPermission($lifecycleOwner, 'calendar.use')
        && $readRevision($lifecycleOwner) === $aclState && $draft($lifecycleOwner, 101) === [],
        'Отзыв или его восстановление изменили сохранённые данные');
    $indexDb->beginTransaction();
    try {
        checkUpgrade($calendar->refreshSearchMetadata($indexDb, $lifecycleOwner, $uid, 101) === 'written',
            'После восстановления разрешения индексирование не работает');
        $aclDb->beginTransaction();
        try {
            $revokeGrant();
            checkUpgrade(false, 'Параллельный отзыв обошёл разделяемый замок выдачи');
        } catch (PDOException $error) {
            checkUpgrade((int) ($error->errorInfo[1] ?? 0) === 1205, 'Ожидался таймаут блокировки выдачи');
        } finally {
            $aclDb->endTransaction(false);
        }
    } finally {
        $indexDb->endTransaction(false);
    }
    checkUpgrade($aclPermission->hasPermission($lifecycleOwner, 'calendar.use')
        && $draft($lifecycleOwner, 101) === [] && $readRevision($lifecycleOwner) === $aclState,
        'Проверка блокировки оставила изменения');
    echo "Calendar: актуальные выдачи ACL и блокировка отзыва при индексации подтверждены\n";
    echo "Calendar: запрет сверки после отзыва права подтверждён\n";

    $raw->query("CREATE TRIGGER `{$testTrigger}` BEFORE INSERT ON `{$prefix}workspace_search_metadata`
        FOR EACH ROW BEGIN IF NEW.title = 'index rollback probe' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'index rollback probe'; END IF; END");
    $triggerCreated = true;
    try {
        $events->updateForUser($lifecycleOwner, $uid, array_replace($payload, ['title' => 'index rollback probe']));
        checkUpgrade(false, 'Тестовый отказ индекса не прервал запись события');
    } catch (PDOException $error) {
        checkUpgrade((string) $error->getCode() === '45000', 'Не подтверждён контролируемый отказ черновика');
    }
    checkUpgrade($revision($lifecycleOwner) === 7, 'Откат оставил изменение ревизии');
    checkUpgrade($events->detailForUser($lifecycleOwner, $uid)['title'] === $new['title']
        && $draft($lifecycleOwner, 7) === [['resource_uid' => $uid, 'title' => $new['title']]],
        'Откат не восстановил событие и проекцию вместе');
    $events->cancelForUser($lifecycleOwner, $uid);
    checkUpgrade($revision($lifecycleOwner) === 9, 'Отмена не изменила обе ревизии');
    checkUpgrade($draft($lifecycleOwner, 7) === []
        && $calendar->verifySearchMetadataDraft($indexDb, $lifecycleOwner, 7) === 'matched',
        'Отмена не убрала событие из настроенного черновика');
    // Два соединения: незавершённое первое создание строки состояния не может
    // быть обойдено вторым писателем; rollback освобождает барьер и не тратит ревизию.
    $revisionPdo = (new InstallerDatabaseService())->connect($host, $port, $dbName, $user, $password);
    $revisionPdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $revisionDb = Core\DatabaseManager::forConnection($revisionPdo);
    $indexDb->beginTransaction();
    try {
        $calendar->advanceSearchRevision($indexDb, $lifecycleOther);
        $revisionDb->beginTransaction();
        try {
            $calendar->advanceSearchRevision($revisionDb, $lifecycleOther);
            checkUpgrade(false, 'Второй писатель обошёл блокировку владельца');
        } catch (PDOException $error) {
            checkUpgrade((int) ($error->errorInfo[1] ?? 0) === 1205, 'Ожидался таймаут блокировки');
        } finally {
            $revisionDb->endTransaction(false);
        }
    } finally {
        $indexDb->endTransaction(false);
    }
    checkUpgrade($readRevision($lifecycleOther) === null, 'Откат оставил первую строку состояния');
    $revisionDb->beginTransaction();
    try {
        $calendar->advanceSearchRevision($revisionDb, $lifecycleOther);
        $revisionDb->endTransaction(true);
    } catch (Throwable $e) {
        $revisionDb->endTransaction(false);
        throw $e;
    }
    checkUpgrade($revision($lifecycleOther) === 1 && $revision($lifecycleOwner) === 9,
        'Повтор после отката не сохранил независимые ревизии владельцев');
    $large = static fn (int $i): string => sprintf('20000000-0000-4000-8000-%012d', $i);
    $largeCount = 8000;
    $lastUid = $large($largeCount);
    $largeTitle = 'Город %_ Case';
    $indexDb->beginTransaction();
    try {
        for ($i = 1; $i <= $largeCount; $i++) {
            $largeUid = $large($i);
            $title = $i > $largeCount - 100 || $i % 100 === 0 ? $largeTitle : 'Город обычный';
            if ($i < $largeCount - 100 && $i % 1000 === 0) $title .= ' редкий';
            if ($i <= 51) $title .= ' граница51';
            if ($i <= 50) $title .= ' граница50';
            Core\ORM::insertRow($indexDb, 'calendar_events', [
                'uid' => $largeUid, 'owner_user_id' => $lifecycleOwner, 'title' => $title,
                'starts_at_utc' => '2027-01-08 10:00:00',
            ]);
            Core\ORM::insertRow($indexDb, 'workspace_search_metadata', [
                'owner_user_id' => $lifecycleOwner, 'module_id' => 'calendar', 'generation' => 9,
                'resource_uid' => $largeUid, 'title' => $title,
                'source_fingerprint' => hash('sha256', $largeUid . ':' . $title, true),
            ]);
        }
        $indexDb->endTransaction(true);
    } catch (Throwable $e) {
        $indexDb->endTransaction(false);
        throw $e;
    }
    checkUpgrade($calendar->verifySearchMetadataDraft($indexDb, $lifecycleOwner, 9) === 'too_large'
        && $calendar->verifySearchMetadataDraftSnapshot($indexDb, $lifecycleOwner, 9) === 'matched'
        && $calendar->verifySearchMetadataDraftSnapshotWithRevision($indexDb, $lifecycleOwner, 9)
            === ['status' => 'matched', 'revision' => 9]
        && $calendar->verifySearchMetadataDraftSnapshotWithRevision($indexDb, $lifecycleOther, 9)
            === ['status' => 'matched', 'revision' => 1]
        && !$indexDb->inTransaction(), 'Полная сверка не обработала 8000 событий или оставила транзакцию');
    $snapshotPdo = (new InstallerDatabaseService())->connect($host, $port, $dbName, $user, $password);
    $snapshotPdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $snapshotDb = Core\DatabaseManager::forConnection($snapshotPdo);
    $readLast = static fn (): string => (string) $snapshotDb->fetchValue(
        'SELECT title FROM calendar_events WHERE uid = :uid', [':uid' => $lastUid]);
    $snapshotDb->beginReadSnapshot();
    try {
        checkUpgrade($readLast() === $largeTitle, 'Не удалось прочитать начало снимка');
        $indexDb->execute('UPDATE calendar_events SET title = :title WHERE uid = :uid',
            [':title' => 'город %_ case', ':uid' => $lastUid]);
        checkUpgrade($readLast() === $largeTitle, 'Снимок перечитал данные после параллельного коммита');
    } finally {
        $snapshotDb->endTransaction(false);
    }
    checkUpgrade($readLast() !== $largeTitle
        && $calendar->verifySearchMetadataDraftSnapshotWithRevision($indexDb, $lifecycleOwner, 9)
            === ['status' => 'different', 'revision' => null]
        && !$indexDb->inTransaction(),
        'Свежая сверка пропустила изменение в последней странице');
    $indexDb->execute('UPDATE calendar_events SET title = :title WHERE uid = :uid',
        [':title' => $largeTitle, ':uid' => $lastUid]);
    $indexDb->execute('DELETE FROM workspace_search_metadata WHERE resource_uid = :uid AND generation = 9',
        [':uid' => $lastUid]);
    checkUpgrade($calendar->verifySearchMetadataDraftSnapshot($indexDb, $lifecycleOwner, 9) === 'different',
        'Полная сверка пропустила отсутствие последней строки');

    // Публикация проверяет снимок самостоятельно; тест подменяет только лицензионное решение.
    putenv($draftEnv . '=7');
    $protectedEvent = $events->createForUser($lifecycleOther, $payload);
    $protectedUid = $protectedEvent['uid'];
    $entitlements = new class implements Core\ModuleEntitlementResolver {
        public bool $allowed = true;
        public ?Closure $before = null;
        public function decision(Core\ModuleManifest $manifest): array
        {
            if ($this->before !== null) {
                $callback = $this->before;
                $this->before = null;
                $callback();
            }
            return ['entitled' => $this->allowed, 'feature' => $manifest->licenseFeature(), 'reason' => null];
        }
    };
    $publisher = new Modules\Calendar\CalendarCapability(searchEntitlements: $entitlements);
    $beforePublication = $readRevision($lifecycleOther);
    $lifecycleState = $indexDb->fetchValue("SELECT effective_state FROM module_lifecycle WHERE module_id='calendar'");
    checkUpgrade(is_string($lifecycleState), 'Нет состояния модуля для теста публикации');
    $publicationTrigger = $prefix . 'search_publication_rollback_probe';
    $publicationTriggerCreated = false;
    try {
        $indexDb->execute("UPDATE module_lifecycle SET effective_state='disabled', updated_at=updated_at WHERE module_id='calendar'");
        try {
            $publisher->publishSearchMetadataDraft($indexDb, $lifecycleOther, 7);
            checkUpgrade(false, 'Опубликовали отключённый Calendar');
        } catch (DomainException $error) {
            checkUpgrade($error->getCode() === 403, 'Неверный отказ отключённого Calendar');
        }
        $indexDb->execute("UPDATE module_lifecycle SET effective_state='enabled', updated_at=updated_at WHERE module_id='calendar'");
        $entitlements->allowed = false;
        try {
            $publisher->publishSearchMetadataDraft($indexDb, $lifecycleOther, 7);
            checkUpgrade(false, 'Опубликовали без лицензии');
        } catch (DomainException $error) {
            checkUpgrade($error->getCode() === 403, 'Неверный отказ лицензии');
        }
        $entitlements->allowed = true;
        checkUpgrade($publisher->publishSearchMetadataDraft($indexDb, $lifecycleOther, 8) === 'different'
            && $readRevision($lifecycleOther) === $beforePublication, 'Отказ изменил указатель');
        // Другое соединение меняет ревизию после сверки, до захвата барьера.
        $entitlements->before = static function () use ($calendar, $revisionDb, $lifecycleOther): void {
            $revisionDb->beginTransaction();
            try {
                $calendar->advanceSearchRevision($revisionDb, $lifecycleOther);
                $revisionDb->endTransaction(true);
            } catch (Throwable $e) {
                $revisionDb->endTransaction(false);
                throw $e;
            }
        };
        checkUpgrade($publisher->publishSearchMetadataDraft($indexDb, $lifecycleOther, 7) === 'stale'
            && $readRevision($lifecycleOther)['published_generation'] === null
            && !$indexDb->inTransaction(), 'Изменившаяся ревизия прошла публикацию');
        $publishedRevision = $revision($lifecycleOther);
        $beforePublication = $readRevision($lifecycleOther);
        // Отзыв доступа после снимка должен проверяться заново.
        $entitlements->before = static function () use ($revisionDb, $lifecycleOther): void {
            $revisionDb->execute("UPDATE users SET is_active=0, account_status='inactive' WHERE id=:id",
                [':id' => $lifecycleOther]);
        };
        try {
            $publisher->publishSearchMetadataDraft($indexDb, $lifecycleOther, 7);
            checkUpgrade(false, 'Опубликовали после деактивации владельца');
        } catch (DomainException $error) {
            checkUpgrade($error->getCode() === 403, 'Неверный отказ после деактивации');
        } finally {
            $indexDb->execute("UPDATE users SET is_active=1, account_status='active' WHERE id=:id",
                [':id' => $lifecycleOther]);
        }
        $raw->query('CREATE TRIGGER ' . chr(96) . $publicationTrigger . chr(96)
            . ' BEFORE UPDATE ON ' . chr(96) . $prefix . 'workspace_search_generation_state' . chr(96)
            . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='search publication rollback probe'");
        $publicationTriggerCreated = true;
        try {
            $publisher->publishSearchMetadataDraft($indexDb, $lifecycleOther, 7);
            checkUpgrade(false, 'Отказ БД не прервал публикацию');
        } catch (PDOException $error) {
            checkUpgrade((string) $error->getCode() === '45000', 'Не подтверждён контролируемый отказ публикации');
        }
        checkUpgrade($readRevision($lifecycleOther) === $beforePublication && !$indexDb->inTransaction(),
            'Отказ публикации изменил указатель или оставил транзакцию');
        $raw->query('DROP TRIGGER ' . chr(96) . $publicationTrigger . chr(96));
        $publicationTriggerCreated = false;
        checkUpgrade($publisher->publishSearchMetadataDraft($indexDb, $lifecycleOther, 7) === 'published'
            && $publisher->publishSearchMetadataDraft($indexDb, $lifecycleOther, 7) === 'unchanged',
            'Публикация или её повтор не идемпотентны');
        $publishedState = $readRevision($lifecycleOther);
        checkUpgrade((int) $publishedState['published_generation'] === 7
            && (int) $publishedState['published_revision'] === $publishedRevision
            && $revision($lifecycleOther) === $publishedRevision && !$indexDb->inTransaction(),
            'Публикация не сохранила обе части указателя атомарно');

        // Восстановить последнюю строку большого черновика и проверить порядок и LIMIT
        // на существующих 8000 событиях, не меняя схему или исходные данные.
        $indexDb->beginTransaction();
        try {
            checkUpgrade($calendar->refreshSearchMetadata($indexDb, $lifecycleOwner, $lastUid, 9) === 'written',
                'Не восстановлена последняя строка большого черновика');
            $indexDb->endTransaction(true);
        } catch (Throwable $e) {
            $indexDb->endTransaction(false);
            throw $e;
        }
        checkUpgrade($publisher->publishSearchMetadataDraft($indexDb, $lifecycleOwner, 9) === 'published',
            'Не опубликован большой черновик для проверки поиска');
        $readIndexed = new ReflectionMethod(Modules\Calendar\CalendarCapability::class, 'indexedSearchCandidates');
        $wideTerms = ['Город', 'город', '%_', '%', '_', 'case', 'граница51'];
        foreach ([...$wideTerms, 'граница50', 'редкий', 'несуществующий маркер'] as $term) {
            foreach ([1, 50] as $limit) {
                $expected = $directSearch->searchCandidateIds($lifecycleOwner, $term, $limit);
                $actualRows = $readIndexed->invoke($indexedSearch, $indexDb, $lifecycleOwner, $term, $limit);
                $expectedPath = in_array($term, $wideTerms, true)
                    ? $actualRows === null
                    : is_array($actualRows) && array_column($actualRows, 'uid') === $expected;
                checkUpgrade($expectedPath
                    && $indexedSearch->searchCandidateIds($lifecycleOwner, $term, $limit) === $expected
                    && !$indexDb->inTransaction(), 'Индекс и прямой поиск расходятся: ' . $term . '/' . $limit);
            }
        }
        checkUpgrade($indexedSearch->searchCandidateIds($lifecycleOwner, '%_', 50)
            === array_map($large, range($largeCount, $largeCount - 49)), 'Индекс нарушил исходный порядок или LIMIT');
        checkUpgrade($indexedSearch->searchCandidateIds($lifecycleOther, '%_', 50) === []
            && $indexedSearch->searchCandidateIds($lifecycleOther, 'заголовок', 50) === [$protectedUid]
            && $indexedSearch->searchCandidateIds($lifecycleOwner, 'заголовок', 50) === [],
            'Индекс раскрыл чужих кандидатов');
        $profileResults = profileWorkspaceSearch($pdo, $indexDb, $lifecycleOwner, $directSearch, $indexedSearch,
            fn (string $term, int $limit): ?array => $readIndexed->invoke($indexedSearch, $indexDb, $lifecycleOwner, $term, $limit),
            ['wide' => 'Город', 'literal' => '%_', 'rare' => 'редкий', 'miss' => 'несуществующий маркер'],
            ['wide', 'literal']);
        echo 'CALENDAR_SEARCH_PROFILE ' . json_encode([
            'schema' => 1, 'db' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
            'php' => PHP_VERSION, 'prefix' => $prefix, 'composition' => getenv('UPGRADE_COMPOSITION'),
            'active_events' => $largeCount, 'warmups_per_mode' => 4,
            'scope' => 'provider_candidates_and_resolution_without_http',
            'results' => $profileResults,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . PHP_EOL;

        $resolved = $indexedSearch->resolveSearchResults($lifecycleOther, [$lastUid, $protectedUid]);
        checkUpgrade(array_keys($resolved) === [$protectedUid] && $resolved[$protectedUid]['title'] === $payload['title'],
            'Повторная проверка не исключила чужое событие');
        // Занятая транзакция не должна закрываться резервным поиском.
        $indexDb->beginTransaction();
        try {
            checkUpgrade($readIndexed->invoke($indexedSearch, $indexDb, $lifecycleOther, 'заголовок', 50) === null
                && $indexedSearch->searchCandidateIds($lifecycleOther, 'заголовок', 50) === [$protectedUid]
                && $indexDb->inTransaction(), 'Резервный поиск изменил чужую транзакцию');
        } finally {
            $indexDb->endTransaction(false);
        }
        // Имитируем недоступную таблицу только в одноразовой БД и возвращаем её до дальнейших тестов.
        $indexTable = chr(96) . $prefix . 'workspace_search_metadata' . chr(96);
        $hiddenTable = chr(96) . $prefix . 'workspace_search_metadata_test_hidden' . chr(96);
        $raw->query('RENAME TABLE ' . $indexTable . ' TO ' . $hiddenTable);
        try {
            checkUpgrade($readIndexed->invoke($indexedSearch, $indexDb, $lifecycleOther, 'заголовок', 50) === null
                && $indexedSearch->searchCandidateIds($lifecycleOther, 'заголовок', 50) === [$protectedUid]
                && !$indexDb->inTransaction(), 'Ошибка индекса не переключила поиск на источник');
        } finally {
            $raw->query('RENAME TABLE ' . $hiddenTable . ' TO ' . $indexTable);
        }
        $indexDb->execute("UPDATE users SET is_active=0, account_status='inactive', updated_at=updated_at WHERE id=:id",
            [':id' => $lifecycleOther]);
        try {
            foreach ([
                fn () => $indexedSearch->searchCandidateIds($lifecycleOther, 'заголовок', 50),
                fn () => $indexedSearch->resolveSearchResults($lifecycleOther, [$protectedUid]),
            ] as $denied) {
                try {
                    $denied();
                    checkUpgrade(false, 'Поиск обошёл отзыв доступа');
                } catch (DomainException $error) {
                    checkUpgrade($error->getCode() === 403, 'Неверный отказ после отзыва доступа');
                }
            }
        } finally {
            $indexDb->execute("UPDATE users SET is_active=1, account_status='active', updated_at=updated_at WHERE id=:id",
                [':id' => $lifecycleOther]);
        }
    } finally {
        if ($publicationTriggerCreated) $raw->query('DROP TRIGGER ' . chr(96) . $publicationTrigger . chr(96));
        $indexDb->execute("UPDATE module_lifecycle SET effective_state=:state, updated_at=updated_at WHERE module_id='calendar'",
            [':state' => $lifecycleState]);
    }
    $protectedRows = $draft($lifecycleOther, 7);
    $protectedState = $readRevision($lifecycleOther);
    $protectedId = (int) $indexDb->fetchValue('SELECT id FROM calendar_events WHERE uid = :uid', [':uid' => $protectedUid]);
    $blocked = [
        fn () => $calendar->refreshSearchMetadata($indexDb, $lifecycleOther, $protectedUid, 7),
        fn () => $calendar->seedSearchMetadataRange($indexDb, $lifecycleOther, 7, $protectedId - 1, $protectedId),
        fn () => $calendar->reconcileSearchMetadataDraftPage($indexDb, $lifecycleOther, 7),
        fn () => $calendar->advanceSearchMetadataDraft($indexDb, $lifecycleOther, 7, []),
    ];
    foreach ($blocked as $operation) {
        $indexDb->beginTransaction();
        try {
            $operation();
            checkUpgrade(false, 'Оператор изменил опубликованное поколение');
        } catch (DomainException $error) {
            checkUpgrade($error->getCode() === 409, 'Неверный отказ для опубликованного поколения');
        } finally {
            $indexDb->endTransaction(false);
        }
    }
    checkUpgrade($readRevision($lifecycleOther) === $protectedState
        && $draft($lifecycleOther, 7) === $protectedRows, 'Отказ изменил указатель или проекцию');
    $events->updateForUser($lifecycleOther, $protectedUid, $new);
    checkUpgrade($directSearch->resolveSearchResults($lifecycleOther, [$protectedUid], $payload['title']) === []
        && isset($directSearch->resolveSearchResults($lifecycleOther, [$protectedUid], $new['title'])[$protectedUid]),
        'Старый запрос исключает уже переименованное событие');
    checkUpgrade($events->detailForUser($lifecycleOther, $protectedUid)['title'] === $new['title']
        && $revision($lifecycleOther) === $publishedRevision + 1
        && $draft($lifecycleOther, 7) === $protectedRows, 'CRUD не инвалидировал опубликованный индекс без его изменения');
    checkUpgrade($readIndexed->invoke($indexedSearch, $indexDb, $lifecycleOther, $new['title'], 50) === null
        && $indexedSearch->searchCandidateIds($lifecycleOther, $new['title'], 50) === [$protectedUid]
        && $indexedSearch->searchCandidateIds($lifecycleOther, $payload['title'], 50) === [],
        'Устаревший указатель скрыл новое название или вернул старое');
    $indexDb->beginTransaction();
    try {
        checkUpgrade($calendar->refreshSearchMetadata($indexDb, $lifecycleOther, $protectedUid, 7, skipPublished: true) === 'unchanged',
            'Защищённое поколение не пропущено');
        checkUpgrade($calendar->refreshSearchMetadata($indexDb, $lifecycleOther, $protectedUid, 8) === 'written',
            'Запрет опубликованного поколения затронул независимый черновик');
        try {
            $calendar->reconcileSearchMetadataDraftPage($indexDb, $lifecycleOther, 7);
            checkUpgrade(false, 'Устаревшее опубликованное поколение разрешили менять');
        } catch (DomainException $error) {
            checkUpgrade($error->getCode() === 409, 'Неверный отказ для устаревшего поколения');
        }
        $indexDb->endTransaction(true);
    } catch (Throwable $e) {
        $indexDb->endTransaction(false);
        throw $e;
    }
    $events->cancelForUser($lifecycleOther, $protectedUid);
    $protectedAfter = $readRevision($lifecycleOther);
    checkUpgrade($revision($lifecycleOther) === $publishedRevision + 3
        && (int) $protectedAfter['published_generation'] === 7
        && (int) $protectedAfter['published_revision'] === $publishedRevision
        && $draft($lifecycleOther, 7) === $protectedRows,
        'Отмена изменила опубликованный снимок или не инвалидировала его');
    checkUpgrade($indexedSearch->searchCandidateIds($lifecycleOther, $new['title'], 50) === []
        && $indexedSearch->resolveSearchResults($lifecycleOther, [$protectedUid]) === [],
        'Поиск вернул отменённое событие');

    // Настоящий bin/control.php и БД в дочернем PHP-процессе. Подменено только
    // решение лицензии в одноразовом тесте, без изменения ключей или пакета.
    $cliOwner = $makeOwner('3');
    $cliStorage = $storage . '/calendar-publish-cli';
    $cliDraftEnv = getenv($draftEnv);
    $notesLifecycle = $indexDb->fetchValue("SELECT effective_state FROM module_lifecycle WHERE module_id='notes'");
    $tasksLifecycle = $indexDb->fetchValue("SELECT effective_state FROM module_lifecycle WHERE module_id='tasks'");
    $filesLifecycle = $indexDb->fetchValue("SELECT effective_state FROM module_lifecycle WHERE module_id='files'");
    try {
        checkUpgrade(mkdir($cliStorage, 0700), 'Не удалось создать хранилище тестового CLI');
        putenv($draftEnv);
        $cliEvent = $events->createForUser($cliOwner, $payload);
        $cliUid = $cliEvent['uid'];
        $bootstrap = <<<'PHPCLI'
namespace App\Services {
    final class LicenseModuleEntitlementService {
        public function isEntitled(\Core\ModuleManifest $manifest): bool {
            return getenv('CALENDAR_CLI_TEST_LICENSE') === 'allowed';
        }
        public function decision(\Core\ModuleManifest $manifest): array {
            return ['entitled' => $this->isEntitled($manifest), 'feature' => $manifest->licenseFeature(), 'reason' => null];
        }
    }
}
namespace {
    array_shift($argv);
    require $argv[0];
}
PHPCLI;
        $calendarCli = static function (string $action, int $gen, bool $yes = true, bool $licensed = true, bool $restart = false)
            use ($root, $cliStorage, $cliOwner, $bootstrap): array {
            $command = [PHP_BINARY, '-r', $bootstrap, $root . '/bin/control.php', 'search', $action,
                '--owner=' . $cliOwner, '--generation=' . $gen, '--json'];
            if ($yes) $command[] = '--yes';
            if ($restart) $command[] = '--restart';
            $env = array_replace(getenv(), ['PRIVATE_STORAGE_PATH' => $cliStorage,
                'UPDATE_STATE_PATH' => $cliStorage, 'CALENDAR_CLI_TEST_LICENSE' => $licensed ? 'allowed' : 'denied']);
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
            checkUpgrade(is_resource($process), 'Не удалось запустить CLI публикации Calendar');
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $code = proc_close($process);
            $result = json_decode($stdout, true);
            checkUpgrade(is_array($result) && is_string($result['status'] ?? null), 'Некорректный JSON CLI Calendar: ' . $stderr);
            echo 'Calendar CLI ' . $action . ': ' . $code . ' ' . $result['status']
                . (isset($result['message']) ? ' — ' . $result['message'] : '') . PHP_EOL;
            return [$code, $result['status']];
        };
        $completeDraft = static function (int $gen) use ($calendarCli): void {
            for ($step = 0; $step < 10; $step++) {
                $result = $calendarCli('calendar-draft', $gen);
                if ($result === [0, 'matched']) return;
                checkUpgrade($result === [0, 'continue'], 'Не удалось продвинуть черновик CLI Calendar');
            }
            checkUpgrade(false, 'Черновик CLI не завершился в пределах тестового окна');
        };
        $initialCliState = $readRevision($cliOwner);
        // Исходный r2 специально содержит отключённый Calendar. Не обходить
        // lifecycle в CLI: сначала проверить отказ, затем временно включить модуль.
        $indexDb->execute("UPDATE module_lifecycle SET effective_state='disabled', updated_at=updated_at WHERE module_id='calendar'");
        checkUpgrade($calendarCli('calendar-publish', 101) === [1, 'fail']
            && $readRevision($cliOwner) === $initialCliState, 'CLI допустил публикацию отключённого Calendar');
        $indexDb->execute("UPDATE module_lifecycle SET effective_state='enabled', updated_at=updated_at WHERE module_id='calendar'");
        checkUpgrade($calendarCli('calendar-publish', 101, false) === [1, 'fail']
            && $calendarCli('calendar-publish', 101) === [4, 'not_ready']
            && $readRevision($cliOwner) === $initialCliState,
            'CLI допустил публикацию без подтверждения или законченного прохода');
        $completeDraft(101);
        $beforeCliPublish = $readRevision($cliOwner);
        checkUpgrade($calendarCli('calendar-publish', 101, true, false) === [1, 'fail']
            && $readRevision($cliOwner) === $beforeCliPublish, 'CLI допустил публикацию без лицензии');
        checkUpgrade($calendarCli('calendar-publish', 101) === [0, 'published']
            && $calendarCli('calendar-publish', 101) === [0, 'unchanged'], 'Публикация CLI или её повтор не сработали');
        $cliPublished = $readRevision($cliOwner);
        checkUpgrade((int) $cliPublished['published_generation'] === 101
            && (int) $cliPublished['published_revision'] === (int) $beforeCliPublish['revision']
            && $draft($cliOwner, 101) === [['resource_uid' => $cliUid, 'title' => $payload['title']]],
            'CLI не сохранил атомарный указатель на проверенную проекцию');
        $cancelled = $events->createForUser($cliOwner, array_replace($payload, ['title' => 'Отменяемое событие CLI']));
        $deleted = $events->createForUser($cliOwner, array_replace($payload, ['title' => 'Удаляемое событие CLI']));
        $completeDraft(102);
        $events->updateForUser($cliOwner, $cliUid, array_replace($payload, ['title' => 'Изменено после сверки CLI']));
        $events->cancelForUser($cliOwner, $cancelled['uid']);
        // Имитируем физическое удаление источника с действующим барьером писателей.
        $indexDb->beginTransaction();
        try {
            $calendar->advanceSearchRevision($indexDb, $cliOwner);
            Core\ORM::fromTable($indexDb, 'calendar_events', 'e', 'e.uid')
                ->where('e.owner_user_id', '=', $cliOwner)->where('e.uid', '=', $deleted['uid'])->deleteMatchingRows();
            $indexDb->endTransaction(true);
        } catch (Throwable $e) {
            $indexDb->endTransaction(false);
            throw $e;
        }
        $cliStale = $readRevision($cliOwner);
        checkUpgrade($calendarCli('calendar-publish', 102) === [4, 'different']
            && $readRevision($cliOwner) === $cliStale, 'CLI доверился старой сверке или изменил указатель при отказе');
        // Повторная сверка не исправляет устаревший черновик. Явный перезапуск
        // заново фиксирует диапазон и использует существующие seed/sweep.
        $oldPublishedRows = $draft($cliOwner, 101);
        checkUpgrade($calendarCli('calendar-draft', 101, true, true, true) === [1, 'fail']
            && $calendarCli('calendar-publish', 102, true, true, true) === [1, 'fail']
            && $readRevision($cliOwner) === $cliStale
            && $draft($cliOwner, 101) === $oldPublishedRows,
            'Перезапуск изменил опубликованное поколение или допущен при публикации');
        $extra = $events->createForUser($cliOwner, array_replace($payload, ['title' => 'Новое событие после сверки']));
        $beforeRestart = $readRevision($cliOwner);
        $oldDraftRows = $draft($cliOwner, 102);
        $oldDraftTitles = array_column($oldDraftRows, 'title', 'resource_uid');
        checkUpgrade(count($oldDraftTitles) === 3
            && isset($oldDraftTitles[$cancelled['uid']], $oldDraftTitles[$deleted['uid']])
            && !isset($oldDraftTitles[$extra['uid']]), 'Не подготовлены устаревшие строки для повторного прохода');
        checkUpgrade($calendarCli('calendar-draft', 102) === [4, 'different']
            && $calendarCli('calendar-draft', 102, true, false, true) === [1, 'fail']
            && $calendarCli('calendar-draft', 102, true, true, true) === [0, 'continue']
            && $readRevision($cliOwner) === $beforeRestart
            && $draft($cliOwner, 102) === $oldDraftRows,
            'Явный перезапуск не должен сразу менять строки или указатель');
        checkUpgrade($calendarCli('calendar-publish', 102) === [4, 'not_ready'],
            'Перезапуск не сбросил контрольную точку сверки');
        $completeDraft(102);
        $rebuilt = array_column($draft($cliOwner, 102), 'title', 'resource_uid');
        checkUpgrade(count($rebuilt) === 2
            && ($rebuilt[$cliUid] ?? null) === 'Изменено после сверки CLI'
            && ($rebuilt[$extra['uid']] ?? null) === 'Новое событие после сверки'
            && !isset($rebuilt[$cancelled['uid']]) && !isset($rebuilt[$deleted['uid']])
            && $draft($cliOwner, 101) === $oldPublishedRows
            && $calendarCli('calendar-publish', 102) === [0, 'published'],
            'Повторный проход не восстановил актуальный черновик после создания, изменения, отмены и удаления');
        $rebuiltState = $readRevision($cliOwner);
        checkUpgrade($calendarCli('calendar-publish', 102) === [0, 'unchanged']
            && $readRevision($cliOwner) === $rebuiltState
            && array_column($draft($cliOwner, 102), 'title', 'resource_uid') === $rebuilt
            && $draft($cliOwner, 101) === $oldPublishedRows,
            'Повтор публикации восстановленного поколения изменил состояние или строки');
        echo "Calendar: CLI повторное перестроение после создания, изменения, отмены и удаления подтверждено\n";
        $completeDraft(103);
        // Тот же оператор, поколение и хранилище, но отдельные Notes и Calendar.
        if ($notesLifecycle === null) {
            $manifest = Core\ModuleManifest::fromFile($root . '/modules/notes/module.json', 'notes');
            $indexDb->execute("INSERT INTO module_lifecycle (module_id,installed_version,manifest_hash,configured_state,effective_state)
                VALUES ('notes',:version,:hash,'enabled','enabled')",
                [':version' => $manifest->version(), ':hash' => $manifest->integrityHash()]);
        } else {
            $indexDb->execute("UPDATE module_lifecycle SET effective_state='enabled', updated_at=updated_at WHERE module_id='notes'");
        }
        $notesGen = 102;
        $firstNote = 'notes-cli-first-13';
        $removedNote = 'notes-cli-removed-13';
        $newNote = 'notes-cli-new-13';
        $indexDb->beginTransaction();
        try {
            Core\WorkspaceSearchDraftStorage::lockState($indexDb, $cliOwner, 'notes', true);
            foreach ([$firstNote => 'Первая', $removedNote => 'Удаляемая'] as $uid => $title) {
                Core\ORM::insertRow($indexDb, 'notes', ['uid' => $uid, 'user_id' => $cliOwner, 'notename' => $title]);
            }
            Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $cliOwner, 'notes');
            $indexDb->endTransaction(true);
        } finally {
            $indexDb->endTransaction(false);
        }
        $noteBefore = $noteState($cliOwner);
        $calendarBefore = $readRevision($cliOwner);
        $calendarRows = $draft($cliOwner, $notesGen);
        $notesCli = static fn (bool $restart = false, bool $licensed = true): array =>
            $calendarCli('notes-draft', $notesGen, true, $licensed, $restart);
        $completeNotes = static function () use ($notesCli): void {
            for ($step = 0; $step < 12; $step++) {
                $result = $notesCli();
                if ($result === [0, 'matched']) return;
                checkUpgrade($result === [0, 'continue'], 'Не удалось продвинуть черновик CLI Notes');
            }
            checkUpgrade(false, 'Черновик CLI Notes не завершился в тестовом окне');
        };
        checkUpgrade($notesCli(false, false) === [1, 'fail']
            && $calendarCli('notes-publish', $notesGen, false) === [1, 'fail']
            && $calendarCli('notes-publish', $notesGen, true, false) === [1, 'fail']
            && $calendarCli('notes-publish', $notesGen, true, true, true) === [1, 'fail']
            && $calendarCli('notes-publish', $notesGen) === [4, 'not_ready']
            && $noteState($cliOwner) === $noteBefore, 'CLI Notes обошёл лицензию, подтверждение или готовность');
        checkUpgrade($notesCli() === [0, 'continue'], 'CLI Notes не инициализировал черновик');
        $checkpoints = glob($cliStorage . '/notes-draft-*.json');
        checkUpgrade(is_array($checkpoints) && count($checkpoints) === 1, 'Нет отдельной контрольной точки Notes');
        $checkpointPath = $checkpoints[0];
        $initialCheckpoint = file_get_contents($checkpointPath);
        checkUpgrade(is_string($initialCheckpoint), 'Не прочитана контрольная точка Notes');
        checkUpgrade($notesCli() === [0, 'continue'], 'CLI Notes не записал страницу');
        $committedRows = $noteProjection($cliOwner, $notesGen);
        $committedState = $noteState($cliOwner);
        checkUpgrade(count($committedRows) > 0 && (int) $committedState['revision'] > (int) $noteBefore['revision'],
            'Страница Notes не зафиксирована');
        // Имитируем потерю новой контрольной точки после коммита.
        checkUpgrade(file_put_contents($checkpointPath, $initialCheckpoint) === strlen($initialCheckpoint), 'Не восстановлен курсор теста');
        checkUpgrade($notesCli() === [0, 'continue'] && $noteProjection($cliOwner, $notesGen) === $committedRows
            && $noteState($cliOwner) === $committedState, 'Повтор страницы создал дубли или увеличил ревизию');
        $completeNotes();
        $verifiedRows = $noteProjection($cliOwner, $notesGen);
        $verifiedState = $noteState($cliOwner);
        checkUpgrade(count($verifiedRows) === 2 && $notesCli() === [0, 'matched']
            && $noteState($cliOwner) === $verifiedState, 'Повтор сверки Notes изменил состояние');
        $indexDb->beginTransaction();
        try {
            Core\WorkspaceSearchDraftStorage::lockState($indexDb, $cliOwner, 'notes', true);
            $indexDb->execute('UPDATE notes SET notename=:title WHERE uid=:uid', [':title' => 'Изменена', ':uid' => $firstNote]);
            $indexDb->execute('UPDATE notes SET is_deleted=1,deleted_at=CURRENT_TIMESTAMP WHERE uid=:uid', [':uid' => $removedNote]);
            Core\ORM::insertRow($indexDb, 'notes', ['uid' => $newNote, 'user_id' => $cliOwner, 'notename' => 'Новая']);
            Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $cliOwner, 'notes');
            $indexDb->endTransaction(true);
        } finally {
            $indexDb->endTransaction(false);
        }
        $changed = $noteState($cliOwner);
        checkUpgrade($calendarCli('notes-publish', $notesGen) === [4, 'different']
            && $noteState($cliOwner) === $changed && $notesCli() === [4, 'different'] && $notesCli(true) === [0, 'continue']
            && $noteProjection($cliOwner, $notesGen) === $verifiedRows && $noteState($cliOwner) === $changed,
            'Сверка пропустила изменение источника или перезапуск изменил строки');
        $completeNotes();
        $rebuiltNotes = array_column($noteProjection($cliOwner, $notesGen), 'title', 'resource_uid');
        $notesState = $noteState($cliOwner);
        checkUpgrade($rebuiltNotes === [$firstNote => 'Изменена', $newNote => 'Новая'],
            'Перестроение Notes не восстановило источник');
        checkUpgrade($notesState['published_generation'] === null && $notesState['published_revision'] === null
            && $notesCli() === [0, 'matched'] && $noteState($cliOwner) === $notesState,
            'Повтор сверки Notes изменил указатель или ревизию');
        checkUpgrade($readRevision($cliOwner) === $calendarBefore && $draft($cliOwner, $notesGen) === $calendarRows,
            'Перестроение Notes затронуло Calendar');
        echo "Notes: CLI перестроение, потеря курсора, повтор и перезапуск подтверждены\n";
        // Повторно проверяем снимок и барьер публикации на настоящей БД.
        $notePublisher = new Modules\Notes\NotesCalendarLinkProvider($indexDb, $entitlements);
        $entitlements->allowed = true;
        $entitlements->before = static function () use ($revisionDb, $cliOwner): void {
            $revisionDb->beginTransaction();
            try {
                Core\WorkspaceSearchDraftStorage::advanceRevision($revisionDb, $cliOwner, 'notes');
                $revisionDb->endTransaction(true);
            } finally {
                $revisionDb->endTransaction(false);
            }
        };
        checkUpgrade($notePublisher->publishSearchMetadataDraft($cliOwner, $notesGen) === 'stale'
            && $noteState($cliOwner)['published_generation'] === null && !$indexDb->inTransaction(),
            'Публикация Notes приняла изменившуюся ревизию');
        $notesState = $noteState($cliOwner);
        $entitlements->before = static function () use ($revisionDb, $cliOwner): void {
            $revisionDb->execute("UPDATE users SET is_active=0, account_status='inactive' WHERE id=:id", [':id' => $cliOwner]);
        };
        try {
            $notePublisher->publishSearchMetadataDraft($cliOwner, $notesGen);
            checkUpgrade(false, 'Публикация Notes обошла деактивацию после снимка');
        } catch (DomainException $error) {
            checkUpgrade($error->getCode() === 403, 'Неверный отказ публикации Notes');
        } finally {
            $indexDb->execute("UPDATE users SET is_active=1, account_status='active' WHERE id=:id", [':id' => $cliOwner]);
        }
        $raw->query('CREATE TRIGGER ' . chr(96) . $publicationTrigger . chr(96)
            . ' BEFORE UPDATE ON ' . chr(96) . $prefix . 'workspace_search_generation_state' . chr(96)
            . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='notes publication rollback probe'");
        try {
            try {
                $notePublisher->publishSearchMetadataDraft($cliOwner, $notesGen);
                checkUpgrade(false, 'Не получен отказ БД при публикации Notes');
            } catch (PDOException $error) {
                checkUpgrade((string) $error->getCode() === '45000', 'Не подтверждён контролируемый отказ Notes');
            }
            checkUpgrade($noteState($cliOwner) === $notesState && !$indexDb->inTransaction(),
                'Отказ публикации Notes изменил состояние');
        } finally {
            $raw->query('DROP TRIGGER ' . chr(96) . $publicationTrigger . chr(96));
        }
        $liveBefore = $noteSearch->searchCandidateIds($cliOwner, 'Изменена', 50);
        $rowsBeforePublish = $noteProjection($cliOwner, $notesGen);
        $indexDb->execute("UPDATE module_lifecycle SET effective_state='disabled', updated_at=updated_at WHERE module_id='notes'");
        try {
            checkUpgrade($calendarCli('notes-publish', $notesGen) === [1, 'fail']
                && $noteState($cliOwner) === $notesState, 'CLI опубликовал отключённый Notes');
        } finally {
            $indexDb->execute("UPDATE module_lifecycle SET effective_state='enabled', updated_at=updated_at WHERE module_id='notes'");
        }
        checkUpgrade($calendarCli('notes-publish', $notesGen, true, false) === [1, 'fail']
            && $noteState($cliOwner) === $notesState, 'CLI опубликовал Notes без лицензии');
        checkUpgrade($calendarCli('notes-publish', $notesGen) === [0, 'published']
            && $calendarCli('notes-publish', $notesGen) === [0, 'unchanged'], 'Публикация Notes или повтор не сработали');
        $notesPublished = $noteState($cliOwner);
        checkUpgrade((int) $notesPublished['published_generation'] === $notesGen
            && (int) $notesPublished['published_revision'] === (int) $notesState['revision']
            && $notesPublished['revision'] === $notesState['revision']
            && $noteProjection($cliOwner, $notesGen) === $rowsBeforePublish
            && $readRevision($cliOwner) === $calendarBefore && $draft($cliOwner, $notesGen) === $calendarRows
            && $liveBefore === [$firstNote] && $noteSearch->searchCandidateIds($cliOwner, 'Изменена', 50) === $liveBefore,
            'Публикация Notes изменила ревизию, строки, Calendar или штатный поиск');
        $indexDb->beginTransaction();
        try {
            Core\WorkspaceSearchDraftStorage::lockState($indexDb, $cliOwner, 'notes', true);
            $indexDb->execute('UPDATE notes SET notename=:title WHERE uid=:uid', [':title' => 'После публикации', ':uid' => $firstNote]);
            Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $cliOwner, 'notes');
            $indexDb->endTransaction(true);
        } finally {
            $indexDb->endTransaction(false);
        }
        $notesState = $noteState($cliOwner);
        checkUpgrade((int) $notesState['revision'] === (int) $notesPublished['revision'] + 1
            && $notesState['published_revision'] === $notesPublished['published_revision']
            && $calendarCli('notes-publish', $notesGen) === [4, 'different']
            && $notesCli(true) === [1, 'fail'] && $noteState($cliOwner) === $notesState
            && $noteProjection($cliOwner, $notesGen) === $rowsBeforePublish
            && $noteSearch->searchCandidateIds($cliOwner, 'После публикации', 50) === [$firstNote]
            && $noteSearch->searchCandidateIds($cliOwner, 'Изменена', 50) === [],
            'Устаревшее опубликованное поколение Notes изменено или повлияло на прямой поиск');
        echo "Notes: операторская публикация, повтор, откат и устаревание подтверждены\n";
        // Tasks: отдельный непубличный проход в том же операторском хранилище.
        if ($tasksLifecycle === null) {
            $manifest = Core\ModuleManifest::fromFile($root . '/modules/tasks/module.json', 'tasks');
            $indexDb->execute("INSERT INTO module_lifecycle (module_id,installed_version,manifest_hash,configured_state,effective_state)
                VALUES ('tasks',:version,:hash,'enabled','enabled')",
                [':version' => $manifest->version(), ':hash' => $manifest->integrityHash()]);
        }
        $tasksGen = $notesGen;
        $tasksCli = static fn (bool $restart = false, bool $licensed = true): array =>
            $calendarCli('tasks-draft', $tasksGen, true, $licensed, $restart);
        $completeTasks = static function () use ($tasksCli): void {
            for ($step = 0; $step < 12; $step++) {
                $result = $tasksCli();
                if ($result === [0, 'matched']) return;
                checkUpgrade($result === [0, 'continue'], 'Не удалось продвинуть черновик CLI Tasks');
            }
            checkUpgrade(false, 'Черновик CLI Tasks не завершился в тестовом окне');
        };
        $expectedTasks = [];
        for ($i = 0; $i < 53; $i++) {
            $expectedTasks[sprintf('e%031x', $i)] = 'CLI Tasks ' . $i;
        }
        [$firstTask, $archivedTask, $removedTask] = array_slice(array_keys($expectedTasks), 0, 3);
        $newTask = sprintf('e%031x', 53);
        $otherTaskBefore = [$taskState($lifecycleOwner), $taskProjection($lifecycleOwner, 33),
            $taskState($lifecycleOther), $taskProjection($lifecycleOther, 31)];
        $notesBeforeTasks = [$noteState($cliOwner), $noteProjection($cliOwner, $notesGen)];
        $calendarBeforeTasks = [$readRevision($cliOwner), $draft($cliOwner, $tasksGen)];
        $indexDb->beginTransaction();
        try {
            Core\WorkspaceSearchDraftStorage::lockState($indexDb, $cliOwner, 'tasks', true);
            foreach ($expectedTasks as $uid => $title) {
                Core\ORM::insertRow($indexDb, 'tasks', ['uid' => $uid, 'user_id' => $cliOwner, 'title' => $title]);
            }
            Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $cliOwner, 'tasks');
            $indexDb->endTransaction(true);
        } finally {
            $indexDb->endTransaction(false);
        }
        $tasksBefore = $taskState($cliOwner);
        $indexDb->execute("UPDATE module_lifecycle SET effective_state='disabled', updated_at=updated_at WHERE module_id='tasks'");
        checkUpgrade($tasksCli() === [1, 'fail'] && $taskState($cliOwner) === $tasksBefore,
            'CLI допустил отключённый Tasks');
        $indexDb->execute("UPDATE module_lifecycle SET effective_state='enabled', updated_at=updated_at WHERE module_id='tasks'");
        checkUpgrade($tasksCli(false, false) === [1, 'fail']
            && $calendarCli('tasks-publish', $tasksGen, false) === [1, 'fail']
            && $calendarCli('tasks-publish', $tasksGen, true, false) === [1, 'fail']
            && $calendarCli('tasks-publish', $tasksGen, true, true, true) === [1, 'fail']
            && $calendarCli('tasks-publish', $tasksGen) === [4, 'not_ready']
            && $taskState($cliOwner) === $tasksBefore, 'CLI Tasks обошёл лицензию, подтверждение или готовность');
        checkUpgrade($tasksCli() === [0, 'continue'], 'CLI Tasks не инициализировал черновик');
        $checkpoints = glob($cliStorage . '/tasks-draft-*.json');
        checkUpgrade(is_array($checkpoints) && count($checkpoints) === 1, 'Нет отдельной контрольной точки Tasks');
        $tasksCheckpoint = $checkpoints[0];
        $initialTaskCheckpoint = file_get_contents($tasksCheckpoint);
        checkUpgrade(is_string($initialTaskCheckpoint), 'Не прочитана контрольная точка Tasks');
        checkUpgrade($tasksCli() === [0, 'continue'], 'CLI Tasks не записал страницу');
        $taskRows = $taskProjection($cliOwner, $tasksGen);
        $committedTaskState = $taskState($cliOwner);
        checkUpgrade(count($taskRows) === 50 && (int) $committedTaskState['revision'] === (int) $tasksBefore['revision'] + 1,
            'Первая страница Tasks не зафиксирована');
        checkUpgrade(file_put_contents($tasksCheckpoint, $initialTaskCheckpoint) === strlen($initialTaskCheckpoint),
            'Не восстановлен старый курсор Tasks');
        checkUpgrade($tasksCli() === [0, 'continue'] && $taskProjection($cliOwner, $tasksGen) === $taskRows
            && $taskState($cliOwner) === $committedTaskState, 'Повтор страницы Tasks изменил данные');
        $completeTasks();
        $verifiedTasks = $taskProjection($cliOwner, $tasksGen);
        $verifiedTaskState = $taskState($cliOwner);
        checkUpgrade(array_column($verifiedTasks, 'title', 'resource_uid') === $expectedTasks
            && $tasksCli() === [0, 'matched'] && $taskState($cliOwner) === $verifiedTaskState,
            'Сверка Tasks или повтор не сработали');
        $indexDb->beginTransaction();
        try {
            Core\WorkspaceSearchDraftStorage::lockState($indexDb, $cliOwner, 'tasks', true);
            $indexDb->execute('UPDATE tasks SET title=:title WHERE uid=:uid',
                [':title' => 'CLI Tasks обновлена', ':uid' => $firstTask]);
            Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $cliOwner, 'tasks');
            $indexDb->endTransaction(true);
        } finally {
            $indexDb->endTransaction(false);
        }
        $expectedTasks[$firstTask] = 'CLI Tasks обновлена';
        checkUpgrade($tasksCli() === [4, 'different']
            && $taskSearch->searchCandidateIds($cliOwner, 'CLI Tasks обновлена', 50) === [$firstTask],
            'Сверка пропустила изменение заголовка или изменилась прямая выдача');
        $indexDb->beginTransaction();
        try {
            Core\WorkspaceSearchDraftStorage::lockState($indexDb, $cliOwner, 'tasks', true);
            $indexDb->execute('UPDATE tasks SET archived_at=CURRENT_TIMESTAMP WHERE uid=:uid', [':uid' => $archivedTask]);
            $indexDb->execute('DELETE FROM tasks WHERE uid=:uid', [':uid' => $removedTask]);
            Core\ORM::insertRow($indexDb, 'tasks', ['uid' => $newTask, 'user_id' => $cliOwner, 'title' => 'CLI Tasks новая']);
            Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $cliOwner, 'tasks');
            $indexDb->endTransaction(true);
        } finally {
            $indexDb->endTransaction(false);
        }
        unset($expectedTasks[$archivedTask], $expectedTasks[$removedTask]);
        $expectedTasks[$newTask] = 'CLI Tasks новая';
        $changedTasks = $taskState($cliOwner);
        checkUpgrade($tasksCli() === [4, 'different'] && $tasksCli(true) === [0, 'continue']
            && $taskProjection($cliOwner, $tasksGen) === $verifiedTasks && $taskState($cliOwner) === $changedTasks,
            'Перезапуск Tasks изменил строки до прохода или не обнаружил устаревание');
        $completeTasks();
        $rebuiltTasks = $taskProjection($cliOwner, $tasksGen);
        $finalTaskState = $taskState($cliOwner);
        checkUpgrade(array_column($rebuiltTasks, 'title', 'resource_uid') === $expectedTasks
            && $finalTaskState['published_generation'] === null && $finalTaskState['published_revision'] === null
            && $tasksCli() === [0, 'matched'] && $taskState($cliOwner) === $finalTaskState,
            'Перестроение Tasks не восстановило источник');
        checkUpgrade([$taskState($lifecycleOwner), $taskProjection($lifecycleOwner, 33),
            $taskState($lifecycleOther), $taskProjection($lifecycleOther, 31)] === $otherTaskBefore
            && [$noteState($cliOwner), $noteProjection($cliOwner, $notesGen)] === $notesBeforeTasks
            && [$readRevision($cliOwner), $draft($cliOwner, $tasksGen)] === $calendarBeforeTasks,
            'Перестроение Tasks затронуло другого владельца или модуль');
        echo "Tasks: CLI перестроение, потеря курсора, повтор и перезапуск подтверждены\n";
        // Публикация заново сверяет снимок, а затем атомарно фиксирует указатель.
        $taskPublisher = new Modules\Tasks\TasksCalendarLinkProvider($indexDb, $entitlements);
        $entitlements->allowed = true;
        $entitlements->before = static function () use ($revisionDb, $cliOwner): void {
            $revisionDb->beginTransaction();
            try {
                Core\WorkspaceSearchDraftStorage::advanceRevision($revisionDb, $cliOwner, 'tasks');
                $revisionDb->endTransaction(true);
            } finally {
                $revisionDb->endTransaction(false);
            }
        };
        checkUpgrade($taskPublisher->publishSearchMetadataDraft($cliOwner, $tasksGen) === 'stale'
            && $taskState($cliOwner)['published_generation'] === null && !$indexDb->inTransaction(),
            'Публикация Tasks приняла изменившуюся ревизию');
        $beforeTaskPublish = $taskState($cliOwner);
        $raw->query('CREATE TRIGGER ' . chr(96) . $publicationTrigger . chr(96)
            . ' BEFORE UPDATE ON ' . chr(96) . $prefix . 'workspace_search_generation_state' . chr(96)
            . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='tasks publication rollback probe'");
        try {
            try {
                $taskPublisher->publishSearchMetadataDraft($cliOwner, $tasksGen);
                checkUpgrade(false, 'Не получен отказ БД при публикации Tasks');
            } catch (PDOException $error) {
                checkUpgrade((string) $error->getCode() === '45000', 'Не подтверждён контролируемый отказ Tasks');
            }
            checkUpgrade($taskState($cliOwner) === $beforeTaskPublish && !$indexDb->inTransaction(),
                'Отказ публикации Tasks изменил состояние');
        } finally {
            $raw->query('DROP TRIGGER ' . chr(96) . $publicationTrigger . chr(96));
        }
        $indexDb->execute("UPDATE module_lifecycle SET effective_state='disabled', updated_at=updated_at WHERE module_id='tasks'");
        try {
            checkUpgrade($calendarCli('tasks-publish', $tasksGen) === [1, 'fail']
                && $taskState($cliOwner) === $beforeTaskPublish, 'CLI опубликовал отключённый Tasks');
        } finally {
            $indexDb->execute("UPDATE module_lifecycle SET effective_state='enabled', updated_at=updated_at WHERE module_id='tasks'");
        }
        checkUpgrade($calendarCli('tasks-publish', $tasksGen, true, false) === [1, 'fail']
            && $taskState($cliOwner) === $beforeTaskPublish, 'CLI опубликовал Tasks без лицензии');
        $taskLiveBefore = $taskSearch->searchCandidateIds($cliOwner, 'CLI Tasks обновлена', 50);
        checkUpgrade($calendarCli('tasks-publish', $tasksGen) === [0, 'published']
            && $calendarCli('tasks-publish', $tasksGen) === [0, 'unchanged'], 'Публикация Tasks или повтор не сработали');
        $publishedTasks = $taskState($cliOwner);
        checkUpgrade((int) $publishedTasks['published_generation'] === $tasksGen
            && (int) $publishedTasks['published_revision'] === (int) $beforeTaskPublish['revision']
            && $publishedTasks['revision'] === $beforeTaskPublish['revision']
            && $taskProjection($cliOwner, $tasksGen) === $rebuiltTasks
            && $taskLiveBefore === [$firstTask]
            && $taskSearch->searchCandidateIds($cliOwner, 'CLI Tasks обновлена', 50) === $taskLiveBefore,
            'Публикация Tasks изменила ревизию, метаданные или прямой поиск');
        $indexDb->beginTransaction();
        try {
            Core\WorkspaceSearchDraftStorage::lockState($indexDb, $cliOwner, 'tasks', true);
            $indexDb->execute('UPDATE tasks SET title=:title WHERE uid=:uid',
                [':title' => 'CLI Tasks после публикации', ':uid' => $firstTask]);
            Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $cliOwner, 'tasks');
            $indexDb->endTransaction(true);
        } finally {
            $indexDb->endTransaction(false);
        }
        $finalTaskState = $taskState($cliOwner);
        checkUpgrade((int) $finalTaskState['revision'] === (int) $publishedTasks['revision'] + 1
            && $finalTaskState['published_generation'] === $publishedTasks['published_generation']
            && $finalTaskState['published_revision'] === $publishedTasks['published_revision']
            && $calendarCli('tasks-publish', $tasksGen) === [4, 'different']
            && $tasksCli(true) === [1, 'fail'] && $taskState($cliOwner) === $finalTaskState
            && $taskProjection($cliOwner, $tasksGen) === $rebuiltTasks
            && $taskSearch->searchCandidateIds($cliOwner, 'CLI Tasks после публикации', 50) === [$firstTask]
            && $taskSearch->searchCandidateIds($cliOwner, 'CLI Tasks обновлена', 50) === [],
            'Устаревшее опубликованное поколение Tasks изменено или повлияло на прямой поиск');
        checkUpgrade([$taskState($lifecycleOwner), $taskProjection($lifecycleOwner, 33),
            $taskState($lifecycleOther), $taskProjection($lifecycleOther, 31)] === $otherTaskBefore
            && [$noteState($cliOwner), $noteProjection($cliOwner, $notesGen)] === $notesBeforeTasks
            && [$readRevision($cliOwner), $draft($cliOwner, $tasksGen)] === $calendarBeforeTasks,
            'Публикация Tasks затронула другого владельца или модуль');
        echo "Tasks: операторская публикация, повтор, откат и устаревание подтверждены\n";
        // Files: полностью скрытое окно наполнения не должно остановить курсор.
        if ($filesLifecycle === null) {
            $manifest = Core\ModuleManifest::fromFile($root . '/modules/files/module.json', 'files');
            $indexDb->execute("INSERT INTO module_lifecycle (module_id,installed_version,manifest_hash,configured_state,effective_state)
                VALUES ('files',:version,:hash,'enabled','enabled')",
                [':version' => $manifest->version(), ':hash' => $manifest->integrityHash()]);
        } else {
            $indexDb->execute("UPDATE module_lifecycle SET effective_state='enabled', updated_at=updated_at WHERE module_id='files'");
        }
        $fileGen = 102; // То же поколение и хранилище, что у Notes.
        $filesCli = static fn (bool $restart = false, bool $licensed = true): array =>
            $calendarCli('files-draft', $fileGen, false, $licensed, $restart);
        $completeFiles = static function () use ($filesCli): void {
            for ($step = 0; $step < 12; $step++) {
                $result = $filesCli();
                if ($result === [0, 'matched']) return;
                checkUpgrade($result === [0, 'continue'], 'Не удалось продвинуть черновик CLI Files');
            }
            checkUpgrade(false, 'Черновик CLI Files не завершился в тестовом окне');
        };
        checkUpgrade($indexDb->beginTransaction(), 'Не началась транзакция фикстуры CLI Files');
        try {
            Core\ORM::insertRow($indexDb, 'user_files', ['uid' => 'files-cli-parent-13', 'user_id' => $cliOwner,
                'name' => 'Скрытый предок', 'type' => 'folder', 'is_deleted' => 1]);
            $hiddenParent = (int) $indexDb->lastInsertId();
            for ($i = 0; $i < 50; $i++) {
                Core\ORM::insertRow($indexDb, 'user_files', ['uid' => 'files-cli-hidden-' . $i, 'user_id' => $cliOwner,
                    'name' => 'Скрытая запись', 'type' => 'file', 'parent_id' => $hiddenParent]);
            }
            $visibleUid = 'files-cli-visible-13';
            Core\ORM::insertRow($indexDb, 'user_files', ['uid' => $visibleUid, 'user_id' => $cliOwner,
                'name' => 'Открытый файл', 'type' => 'file']);
            $indexDb->endTransaction(true);
        } finally {
            $indexDb->endTransaction(false);
        }
        $visibleRow = Core\ORM::fromTable($indexDb, 'user_files', 'f')
            ->where('f.user_id', '=', $cliOwner)->where('f.uid', '=', $visibleUid);
        $otherBeforeFiles = [$noteState($cliOwner), $noteProjection($cliOwner, $notesGen),
            $taskState($cliOwner), $taskProjection($cliOwner, $tasksGen), $fileState($lifecycleOther)];
        checkUpgrade($filesCli(false, false) === [1, 'fail'] && $fileState($cliOwner) === null
            && $calendarCli('files-publish', $fileGen) === [1, 'fail'], 'CLI Files обошёл лицензию или разрешил публикацию');
        checkUpgrade($filesCli() === [0, 'continue'] && $filesCli() === [0, 'continue']
            && $fileProjection($cliOwner, $fileGen) === [], 'Скрытое окно CLI Files выдало метаданные');
        $completeFiles();
        $filesBefore = $fileState($cliOwner);
        checkUpgrade($fileProjection($cliOwner, $fileGen) === [['resource_uid' => $visibleUid, 'title' => 'Открытый файл']]
            && $filesBefore['published_generation'] === null && $filesBefore['published_revision'] === null
            && $filesCli() === [0, 'matched'] && $fileState($cliOwner) === $filesBefore,
            'Сверка Files пропустила разрешённый файл, изменила ревизию или опубликовала черновик');
        checkUpgrade($indexDb->beginTransaction(), 'Не началась транзакция переименования CLI Files');
        try {
            Core\WorkspaceSearchDraftStorage::lockState($indexDb, $cliOwner, 'files', true);
            checkUpgrade($visibleRow->updateMatchingRows(['name' => 'Переименованный файл']) === 1,
                'Не изменено имя доступного файла в фикстуре CLI Files');
            Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $cliOwner, 'files');
            $indexDb->endTransaction(true);
        } finally {
            $indexDb->endTransaction(false);
        }
        checkUpgrade($fileSearch->resolveSearchResults($cliOwner, [$visibleUid], 'Открытый файл') === []
            && isset($fileSearch->resolveSearchResults($cliOwner, [$visibleUid], 'Переименованный файл')[$visibleUid]),
            'Старый запрос исключает уже переименованный файл');
        checkUpgrade($filesCli() === [4, 'different'] && $filesCli(true) === [0, 'continue'],
            'CLI Files не увидел изменение источника или не начал перестроение');
        $completeFiles();
        $filesFinal = $fileState($cliOwner);
        $filesRows = $fileProjection($cliOwner, $fileGen);
        checkUpgrade($filesRows === [['resource_uid' => $visibleUid, 'title' => 'Переименованный файл']]
            && $fileSearch->searchCandidateIds($cliOwner, 'Переименованный файл', 50) === [$visibleUid]
            && $otherBeforeFiles === [$noteState($cliOwner), $noteProjection($cliOwner, $notesGen),
                $taskState($cliOwner), $taskProjection($cliOwner, $tasksGen), $fileState($lifecycleOther)],
            'CLI Files изменил чужую проекцию, другой модуль или прямую выдачу');
        echo "Files: CLI черновик, скрытое окно, сверка, повтор и перезапуск подтверждены\n";

        $indexDb->execute('DELETE FROM user_roles WHERE user_id=:id', [':id' => $cliOwner]);
        checkUpgrade($filesCli() === [1, 'fail'] && $filesCli(true) === [1, 'fail']
            && $fileState($cliOwner) === $filesFinal && $fileProjection($cliOwner, $fileGen) === $filesRows,
            'CLI Files продолжил работу после отзыва права');
        $cliRevoked = $readRevision($cliOwner);
        checkUpgrade($calendarCli('calendar-publish', 103) === [1, 'fail']
            && $calendarCli('calendar-draft', 103, true, true, true) === [1, 'fail']
            && $readRevision($cliOwner) === $cliRevoked, 'CLI опубликовал после отзыва роли владельца');
        checkUpgrade($calendarCli('notes-publish', $notesGen) === [1, 'fail']
            && $notesCli() === [1, 'fail'] && $notesCli(true) === [1, 'fail']
            && $noteState($cliOwner) === $notesState, 'CLI Notes продолжил работу после отзыва права');
        checkUpgrade($calendarCli('tasks-publish', $tasksGen) === [1, 'fail']
            && $tasksCli() === [1, 'fail'] && $tasksCli(true) === [1, 'fail']
            && $taskState($cliOwner) === $finalTaskState && $taskProjection($cliOwner, $tasksGen) === $rebuiltTasks,
            'CLI Tasks продолжил работу после отзыва права');
    } finally {
        putenv($cliDraftEnv === false ? $draftEnv : $draftEnv . '=' . $cliDraftEnv);
        $indexDb->execute("UPDATE module_lifecycle SET effective_state=:state, updated_at=updated_at WHERE module_id='calendar'",
            [':state' => $lifecycleState]);
        if ($notesLifecycle === null) {
            $indexDb->execute("DELETE FROM module_lifecycle WHERE module_id='notes'");
        } else {
            $indexDb->execute("UPDATE module_lifecycle SET effective_state=:state, updated_at=updated_at WHERE module_id='notes'",
                [':state' => $notesLifecycle]);
        }
        if ($tasksLifecycle === null) {
            $indexDb->execute("DELETE FROM module_lifecycle WHERE module_id='tasks'");
        } else {
            $indexDb->execute("UPDATE module_lifecycle SET effective_state=:state, updated_at=updated_at WHERE module_id='tasks'",
                [':state' => $tasksLifecycle]);
        }
        if ($filesLifecycle === null) {
            $indexDb->execute("DELETE FROM module_lifecycle WHERE module_id='files'");
        } else {
            $indexDb->execute("UPDATE module_lifecycle SET effective_state=:state, updated_at=updated_at WHERE module_id='files'",
                [':state' => $filesLifecycle]);
        }
        $indexDb->execute('DELETE FROM users WHERE id=:id', [':id' => $cliOwner]);
        if (is_dir($cliStorage)) {
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cliStorage, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
                else unlink($entry->getPathname());
            }
            rmdir($cliStorage);
        }
    }
    echo "Calendar: CLI публикации, повтор и отказ при устаревшем поколении/ACL подтверждены\n";

    // Реальное обезличивание, а не DELETE users: исходные данные остаются.
    $indexDb->beginTransaction();
    try {
        foreach ([$lifecycleOwner => 'notes-purge-independent-13', $lifecycleOther => 'notes-purge-target-13'] as $owner => $uid) {
            Core\ORM::insertRow($indexDb, 'notes', ['uid' => $uid, 'user_id' => $owner,
                'notename' => 'Проверка обезличивания', 'content' => 'Закрытый текст']);
            foreach ([7, 8] as $generation) {
                checkUpgrade($noteSearch->saveSearchDraftPage($owner, $generation)['written'] === 1,
                    'Не подготовлена проекция Notes для обезличивания');
            }
        }
        $indexDb->endTransaction(true);
    } finally {
        $indexDb->endTransaction(false);
    }
    $notesPurgeSnapshot = static fn (int $owner): array => [
        $noteState($owner), $noteProjection($owner, 7), $noteProjection($owner, 8),
        Core\ORM::fromTable($indexDb, 'notes', 'n', 'n.uid', 'n.notename', 'n.content', 'n.is_deleted')
            ->where('n.user_id', '=', $owner)->orderBy('n.id', 'ASC')->rows(),
    ];
    $notesOtherBeforePurge = $notesPurgeSnapshot($lifecycleOwner);
    $notesTargetBeforePurge = $notesPurgeSnapshot($lifecycleOther);
    checkUpgrade($notesTargetBeforePurge[0] !== null && count($notesTargetBeforePurge[1]) === 1
        && count($notesTargetBeforePurge[2]) === 1 && count($notesTargetBeforePurge[3]) === 1,
        'Не подготовлены данные Notes для обезличивания');
    $otherRowsBeforePurge = $draft($lifecycleOwner, 9);
    $otherStateBeforePurge = $readRevision($lifecycleOwner);
    $purgeRows = $draft($lifecycleOther, 7);
    $purgeState = $readRevision($lifecycleOther);
    $indexDb->execute("UPDATE users SET is_active=0, account_status='inactive',
        deletion_requested_at='2026-01-01 00:00:00', purge_after='2026-01-02 00:00:00' WHERE id=:id",
        [':id' => $lifecycleOther]);
    $previousPrivatePath = getenv('PRIVATE_STORAGE_PATH');
    putenv('PRIVATE_STORAGE_PATH=' . $storage);
    $purgeTrigger = $prefix . 'search_purge_rollback_probe';
    $purgeTriggerCreated = false;
    try {
        $retention = new App\Services\RetentionService($indexDb, $root);
        $raw->query('CREATE TRIGGER ' . chr(96) . $purgeTrigger . chr(96)
            . ' BEFORE DELETE ON ' . chr(96) . $prefix . 'workspace_search_metadata' . chr(96)
            . " FOR EACH ROW BEGIN IF OLD.module_id='notes' AND OLD.owner_user_id=" . (int) $lifecycleOther
            . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='search purge rollback probe'; END IF; END");
        $purgeTriggerCreated = true;
        $failedPurge = $retention->purgeScheduledAccounts(1);
        checkUpgrade($failedPurge['accounts_failed'] === 1 && $failedPurge['accounts_purged'] === 0
            && $indexDb->fetchValue('SELECT anonymized_at FROM users WHERE id=:id', [':id' => $lifecycleOther]) === null
            && $readRevision($lifecycleOther) === $purgeState && $draft($lifecycleOther, 7) === $purgeRows,
            'Сбой удаления производных данных не откатил обезличивание и состояние индекса');
        checkUpgrade($notesPurgeSnapshot($lifecycleOther) === $notesTargetBeforePurge
            && $notesPurgeSnapshot($lifecycleOwner) === $notesOtherBeforePurge,
            'Сбой удаления производных данных нарушил откат Notes');
        $raw->query('DROP TRIGGER ' . chr(96) . $purgeTrigger . chr(96));
        $purgeTriggerCreated = false;
        $purged = $retention->purgeScheduledAccounts(1);
        checkUpgrade($purged['accounts_purged'] === 1 && $purged['accounts_failed'] === 0
            && $indexDb->fetchValue('SELECT anonymized_at FROM users WHERE id=:id', [':id' => $lifecycleOther]) !== null
            && $readRevision($lifecycleOther) === null
            && $draft($lifecycleOther, 7) === [] && $draft($lifecycleOther, 8) === []
            && $indexDb->fetchValue('SELECT uid FROM calendar_events WHERE uid=:uid', [':uid' => $protectedUid]) === $protectedUid,
            'Обезличивание не очистило только производные данные Calendar');
        checkUpgrade($readRevision($lifecycleOwner) === $otherStateBeforePurge
            && $draft($lifecycleOwner, 9) === $otherRowsBeforePurge,
            'Обезличивание затронуло другого владельца');
        $notesAfterPurge = [null, [], [], $notesTargetBeforePurge[3]];
        checkUpgrade($notesPurgeSnapshot($lifecycleOther) === $notesAfterPurge
            && $notesPurgeSnapshot($lifecycleOwner) === $notesOtherBeforePurge,
            'Обезличивание не очистило только производные данные Notes');
        checkUpgrade($retention->purgeScheduledAccounts(1)['accounts_purged'] === 0,
            'Повтор обезличивания неидемпотентен');
        $indexDb->beginTransaction();
        try {
            $calendar->advanceSearchRevision($indexDb, $lifecycleOther);
            checkUpgrade(false, 'Писатель восстановил состояние обезличенного владельца');
        } catch (DomainException $error) {
            checkUpgrade($error->getCode() === 403, 'Неверный отказ для обезличенного владельца');
        } finally {
            $indexDb->endTransaction(false);
        }
        checkUpgrade($readRevision($lifecycleOther) === null, 'Отказ оставил новое состояние');
        $indexDb->beginTransaction();
        try {
            foreach ([
                fn () => Core\WorkspaceSearchDraftStorage::advanceRevision($indexDb, $lifecycleOther, 'notes'),
                fn () => $noteSearch->saveSearchDraftPage($lifecycleOther, 7),
                fn () => $noteSearch->reconcileSearchMetadataDraftPage($lifecycleOther, 8),
                fn () => $noteSearch->advanceSearchMetadataDraft($lifecycleOther, 9, []),
            ] as $denied) {
                try {
                    $denied();
                    checkUpgrade(false, 'Писатель Notes восстановил данные обезличенного владельца');
                } catch (DomainException $error) {
                    checkUpgrade($error->getCode() === 403, 'Неверный отказ писателя Notes');
                }
            }
        } finally {
            $indexDb->endTransaction(false);
        }
        try {
            $noteSearch->verifySearchMetadataDraftSnapshotWithRevision($lifecycleOther, 7);
            checkUpgrade(false, 'Сверка Notes допущена после обезличивания');
        } catch (DomainException $error) {
            checkUpgrade($error->getCode() === 403 && !$indexDb->inTransaction(), 'Неверный отказ сверки Notes');
        }
        checkUpgrade($notesPurgeSnapshot($lifecycleOther) === $notesAfterPurge
            && $notesPurgeSnapshot($lifecycleOwner) === $notesOtherBeforePurge,
            'Повтор или отказ восстановил поисковое состояние Notes');
        echo "Notes: обезличивание, откат, изоляция и запрет восстановления подтверждены\n";
    } finally {
        if ($purgeTriggerCreated) $raw->query('DROP TRIGGER ' . chr(96) . $purgeTrigger . chr(96));
        putenv($previousPrivatePath === false ? 'PRIVATE_STORAGE_PATH' : 'PRIVATE_STORAGE_PATH=' . $previousPrivatePath);
    }
} finally {
    if ($triggerCreated) $raw->query("DROP TRIGGER `{$testTrigger}`");
    foreach ([$lifecycleOwner, $lifecycleOther] as $userId) {
        if ($userId > 0) $indexDb->execute('DELETE FROM users WHERE id = :id', [':id' => $userId]);
    }
    putenv($oldDraft === false ? $draftEnv : $draftEnv . '=' . $oldDraft);
}
checkUpgrade(snapshotDatabase($raw, ignoreAutoIncrement: true) === $projectionBaseline
    && $triggersByName($readTriggers($raw)) === $verifiedTriggers, 'Пилот оставил тестовые данные или триггер');
echo 'Подтверждены неизменность ' . count($names) . ' SQL-файлов, ' . count($sourceOwnership->moduleIds())
    . ' модулей, проверка копии, подготовка журнала и повтор без изменения '
    . count($tracked) . ' таблиц и файла; DBPREFIX=' . ($prefix === '' ? 'пустой' : $prefix) . PHP_EOL;
