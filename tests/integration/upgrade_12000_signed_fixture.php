<?php

declare(strict_types=1);

// Только отдельная база и каталог CI. Рабочие установки не принимаются.
$root = dirname(__DIR__, 2);
$source = (string) getenv('UPGRADE_SOURCE_ROOT');
$live = (string) getenv('E2E_APP_ROOT');
$private = (string) getenv('PRIVATE_STORAGE_PATH');
$drill = '/tmp/workspace-1200-1300';
$mode = $argv[1] ?? '';
function ensureSignedFixture(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}
ensureSignedFixture(getenv('CI') === 'true' && getenv('DBNAME') === 'workspace_upgrade_13_test'
    && getenv('DBHOST') === '127.0.0.1' && $source === $drill . '/source'
    && $live === $drill . '/live' && $private === $drill . '/private', 'Только одноразовый стенд CI');
require_once $source . '/core/ModuleManifest.php';
require_once $source . '/core/DatabaseOwnership.php';
require_once $source . '/core/InstallerDatabaseService.php';
require_once $source . '/core/UpdateDatabaseMigrator.php';
require_once $source . '/core/MigrationManifest.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$host = (string) getenv('DBHOST');
$port = (int) getenv('DBPORT');
$user = (string) getenv('DBUSER');
$password = (string) getenv('DBPASS');
$name = (string) getenv('DBNAME');
$prefix = (string) getenv('DBPREFIX');
$raw = new mysqli($host, $user, $password, $name, $port);
$raw->set_charset('utf8mb4');
if ($mode === 'migrate') {
    $old = realpath($argv[2] ?? '');
    ensureSignedFixture($old === $drill . '/old' && $raw->query('SHOW FULL TABLES')->num_rows === 0, 'Нет исходной чистой схемы 1.1');
    if ($prefix !== '') {
        $raw->query('CREATE TABLE users (id INT PRIMARY KEY, marker VARCHAR(40) NOT NULL)');
        $raw->query("INSERT INTO users VALUES (1, 'Чужая таблица')");
    }
    $schemas = Core\DatabaseOwnership::fromPackageRoot($old)->schemaFiles();
    (new Core\InstallerDatabaseService())->importSchemas($host, $port, $name, $user, $password,
        array_map(static fn ($path) => $old . '/' . $path, $schemas));
    $runner = new Core\UpdateDatabaseMigrator($source);
    $before = $runner->run(true, 11000);
    ensureSignedFixture($before['pending'] > 0, 'Нет реальных ожидающих миграций 1.2');
    $result = $runner->run(false, 11000);
    ensureSignedFixture($result['applied'] === $before['pending'] && $result['pending'] === 0, 'Не завершены миграции 1.2');
    echo 'Реально применены миграции 1.1 → 1.2: ' . $result['applied'] . PHP_EOL;
    exit(0);
}

$db = new Core\PrefixMysqli($host, $user, $password, $name, $port);
$db->set_charset('utf8mb4');
if ($mode === 'seed') {
    $hash = password_hash((string) getenv('E2E_PASSWORD'), PASSWORD_ARGON2ID);
    $stmt = $db->prepare("INSERT INTO users (uid,username,email,password_hash,firstname,lastname,role,is_active) VALUES ('ba5e0000-0000-4000-8000-000000001300','two-three-upgrade','upgrade13-admin@example.test',?,'Проверка','Обновления',1,1)");
    $stmt->bind_param('s', $hash);
    $stmt->execute();
    $stmt->close();
    exit(0);
}

/** @return array{modules:list<string>,tables:list<string>,migrations:list<string>} */
function realModulePlan(string $root): array
{
    $modules = ['workspaces' => [5, 6], 'boards' => [9, 6], 'auto' => [12, 8]];
    $tables = $migrations = [];
    foreach ($modules as $id => [$tableCount, $migrationCount]) {
        $manifest = Core\ModuleManifest::fromFile($root . '/modules/' . $id . '/module.json', $id);
        $moduleTables = $manifest->databaseTables();
        $moduleMigrations = array_map('basename', $manifest->databaseMigrations());
        ensureSignedFixture(count($moduleTables) === $tableCount && count($moduleMigrations) === $migrationCount,
            'Не совпадает ожидаемый состав нового модуля: ' . $id);
        $tables = [...$tables, ...$moduleTables];
        $migrations = [...$migrations, ...$moduleMigrations];
    }
    ensureSignedFixture(count(array_unique($tables)) === 26 && count(array_unique($migrations)) === 20,
        'Объекты новых модулей не должны пересекаться');
    return ['modules' => array_keys($modules), 'tables' => $tables, 'migrations' => $migrations];
}

function stableSnapshot(
    mysqli $db, mysqli $raw, string $prefix, string $private, bool $committed, bool $added, array $real
): array
{
    $queries = [
        'users' => "SELECT uid,username,email,password_hash,firstname,lastname,role,is_active FROM users WHERE username='two-three-upgrade'",
        'roles' => "SELECT r.code FROM user_roles ur JOIN roles r ON r.id=ur.role_id JOIN users u ON u.id=ur.user_id WHERE u.username='two-three-upgrade' ORDER BY r.code",
        'license' => "SELECT setting_key,setting_value FROM system_settings WHERE setting_key IN ('installation_id','workspace_license_token') ORDER BY setting_key",
    ];
    // Независимое подключение: не позволяем SQL-фильтру обновлятора
    // скрыть отсутствующие таблицы от стендовой проверки.
    $inventory = array_column($raw->query(
        "SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME"
    )->fetch_all(MYSQLI_NUM), 0);
    $expected = array_map(fn (string $table): string => $db->namespace->name($table),
        Core\DatabaseOwnership::fromPackageRoot((string) getenv('UPGRADE_SOURCE_ROOT'))->tables());
    $expected[] = $db->namespace->name('schema_migrations');
    $expected = array_values(array_unique($expected));
    sort($expected, SORT_STRING);
    $newTables = [
        'notification_sms_quota', 'messenger_notification_outbox', 'messenger_e2ee_devices',
        'messenger_e2ee_prekeys', 'messenger_e2ee_mailbox', 'messenger_e2ee_events', 'messenger_e2ee_attachments',
        'workspace_search_metadata',
        'workspace_search_generation_state',
        ...$real['tables'],
    ];
    $expectedLive = $expected;
    if ($committed) {
        foreach ($newTables as $logical) {
            $physical = $db->namespace->name($logical);
            ensureSignedFixture(in_array($physical, $inventory, true), 'Не создана ожидаемая таблица: ' . $physical);
            ensureSignedFixture((int) $raw->query('SELECT COUNT(*) FROM ' . chr(96) . $physical . chr(96))->fetch_row()[0] === 0,
                'Новая таблица содержит данные, которых не было в миграции: ' . $physical);
            $expectedLive[] = $physical;
        }
    }
    $actual = $inventory;
    if ($prefix !== '') {
        $actual = array_values(array_diff($actual, ['users']));
    }
    if ($added) {
        $physical = $db->namespace->name('composition_probe_items');
        ensureSignedFixture(in_array($physical, $actual, true), 'Не создана таблица нового модуля');
        $rows = $raw->query('SELECT id,label FROM ' . chr(96) . $physical . chr(96))->fetch_all(MYSQLI_NUM);
        ensureSignedFixture(count($rows) === 1 && (int) $rows[0][0] === 1
            && $rows[0][1] === 'Контроль добавления', 'Не сохранены данные нового модуля');
        $expectedLive[] = $physical;
    }
    sort($actual, SORT_STRING);
    sort($expectedLive, SORT_STRING);
    ensureSignedFixture($actual === $expectedLive, 'Фактический состав таблиц не соответствует состоянию обновления');
    // Резервная точка обязана покрывать именно исходные таблицы, а не
    // добавленные установщиком после копирования.
    $snapshot = ['table_inventory' => $expected];
    foreach ($queries as $key => $query) {
        $rows = $db->query($query)->fetch_all(MYSQLI_ASSOC);
        ensureSignedFixture($rows !== [], 'Отсутствуют контрольные данные: ' . $key);
        $snapshot[$key] = hash('sha256', serialize($rows));
    }
    $indexes = [
        ['20261201_file_shares_owner_created_index.sql','file_shares','idx_file_shares_owner_created',['owner_user_id','created_at','id']],
        ['20261201_users_active_directory_index.sql','users','idx_users_active_directory',['is_active','account_status','firstname','lastname','username','id']],
        ['20261201_file_space_nodes_trash_index.sql','file_space_nodes','idx_file_space_nodes_trash',['space_id','is_deleted','deleted_at','id']],
    ];
    foreach ($indexes as [,$logical,$indexName,$columns]) {
        $table = $db->namespace->name($logical);
        $index = $raw->query("SELECT COLUMN_NAME FROM information_schema.statistics
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$table}'
              AND INDEX_NAME='{$indexName}' ORDER BY SEQ_IN_INDEX")->fetch_all(MYSQLI_NUM);
        ensureSignedFixture(array_column($index, 0) === ($committed ? $columns : []),
            'Индекс не соответствует результату обновления или отката: ' . $indexName);
    }
    $documentTable = $db->namespace->name('work_permit_documents');
    $stmt = $raw->prepare("SELECT COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='draft_plan_json'");
    $stmt->bind_param('s', $documentTable);
    $stmt->execute();
    $draftPlanColumn = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $validDraftPlan = in_array($draftPlanColumn['COLUMN_TYPE'] ?? null, ['json', 'longtext'], true)
        && ($draftPlanColumn['IS_NULLABLE'] ?? null) === 'YES'
        && strtoupper((string) ($draftPlanColumn['COLUMN_DEFAULT'] ?? 'NULL')) === 'NULL';
    ensureSignedFixture($committed ? $validDraftPlan : $draftPlanColumn === null,
        'Поле плана черновика не соответствует результату обновления или отката');
    if ($committed) {
        ensureSignedFixture((int) $raw->query("SELECT COUNT(*) FROM `{$documentTable}` WHERE draft_plan_json IS NOT NULL")->fetch_row()[0] === 0,
            'Исторический наряд получил план после обновления');
    }

    $ruleTable = $db->namespace->name('automation_rules');
    $stmt = $raw->prepare("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND TABLE_TYPE='BASE TABLE'");
    $stmt->bind_param('s', $ruleTable);
    $stmt->execute();
    $rulesPresent = (int) $stmt->get_result()->fetch_row()[0] === 1;
    $stmt->close();
    ensureSignedFixture($rulesPresent === $committed, 'Таблица правил не соответствует результату обновления или отката');
    if ($committed) {
        ensureSignedFixture((int) $raw->query("SELECT COUNT(*) FROM `{$ruleTable}`")->fetch_row()[0] === 0,
            'Миграция не должна создавать личные правила');
    }

    $sourceRoot = (string) getenv('UPGRADE_SOURCE_ROOT');
    $sourceManifest = new Core\MigrationManifest($sourceRoot);
    $ownership = Core\DatabaseOwnership::fromPackageRoot($sourceRoot);
    $historical = $ownership->migrationNamesInCanonicalOrder($sourceManifest->names());
    $newMigrations = [
        ...array_column($indexes, 0),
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
        ...$real['migrations'],
    ];
    if ($added) $newMigrations[] = '20261130_composition_probe.sql';
    $checksums = array_column($db->query('SELECT migration,checksum FROM schema_migrations')->fetch_all(MYSQLI_ASSOC),
        'checksum', 'migration');
    $expectedLedger = $committed ? [...$historical, ...$newMigrations] : $historical;
    $observedLedger = array_keys($checksums);
    sort($expectedLedger, SORT_STRING);
    sort($observedLedger, SORT_STRING);
    ensureSignedFixture($observedLedger === $expectedLedger, 'Неполный или посторонний журнал миграций');
    $historicalChecksums = [];
    sort($historical, SORT_STRING);
    foreach ($historical as $migration) {
        ensureSignedFixture(hash_equals(hash('sha256', $sourceManifest->readMigration($migration)), $checksums[$migration]),
            'Изменена контрольная сумма исходной миграции: ' . $migration);
        $historicalChecksums[$migration] = $checksums[$migration];
    }
    if ($committed) {
        $installedManifest = new Core\MigrationManifest((string) getenv('E2E_APP_ROOT'));
        foreach ($newMigrations as $migration) {
            ensureSignedFixture(hash_equals(hash('sha256', $installedManifest->readMigration($migration)), $checksums[$migration]),
                'Неверная контрольная сумма установленной миграции: ' . $migration);
        }
    }
    $snapshot['ledger'] = hash('sha256', serialize($historicalChecksums));
    ensureSignedFixture((int) $db->query("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id=ur.role_id JOIN users u ON u.id=ur.user_id WHERE u.username='two-three-upgrade' AND r.code='superadmin'")->fetch_row()[0] === 1, 'Утрачены права администратора');
    if ($prefix !== '') {
        ensureSignedFixture(($raw->query('SELECT marker FROM users WHERE id=1')->fetch_row()[0] ?? '') === 'Чужая таблица', 'Изменена чужая таблица');
    }
    $file = $private . '/file_manager/e2e-preserve.txt';
    ensureSignedFixture(is_file($file), 'Не найден контрольный файл');
    $snapshot['file'] = hash_file('sha256', $file);
    return $snapshot;
}

$transition = (string) getenv('UPGRADE_TRANSITION');
$added = $mode === 'committed' && $transition === 'add';
$target = $drill . '/workspace-organizer-v1.3.0-alpha.1';
$emptyPlan = ['modules' => [], 'tables' => [], 'migrations' => []];
$real = $mode === 'committed' && $transition === 'real' ? realModulePlan($target) : $emptyPlan;
$snapshot = stableSnapshot($db, $raw, $prefix, $private, $mode === 'committed', $added, $real);
$path = $drill . '/stable-snapshot.json';
if ($mode === 'snapshot') {
    file_put_contents($path, json_encode($snapshot, JSON_THROW_ON_ERROR), LOCK_EX);
    file_put_contents($drill . '/expected-backup-tables.json', json_encode($snapshot['table_inventory'], JSON_THROW_ON_ERROR), LOCK_EX);
    exit(0);
}
ensureSignedFixture(json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR) === $snapshot, 'Изменены контрольные данные, журнал или права');
ensureSignedFixture(!file_exists($private . '/state/workspace-maintenance.json'), 'Не снят режим обслуживания');
$sourceModules = Core\DatabaseOwnership::fromPackageRoot($source)->moduleIds();
$liveModules = Core\DatabaseOwnership::fromPackageRoot($live)->moduleIds();
if ($added) $sourceModules[] = 'composition-probe';
$sourceModules = [...$sourceModules, ...$real['modules']];
sort($sourceModules, SORT_STRING);
sort($liveModules, SORT_STRING);
ensureSignedFixture($sourceModules === $liveModules, 'Изменён состав установленных модулей');
$version = file_get_contents($live . '/core/Version.php');
if ($mode === 'rollback') {
    if ($transition === 'real') {
        foreach (realModulePlan($target)['modules'] as $id) {
            ensureSignedFixture(!file_exists($live . '/modules/' . $id),
                'Откат оставил каталог нового модуля: ' . $id);
        }
    }
    $log = file_get_contents($argv[2] ?? '');
    ensureSignedFixture(preg_match('/^INTERRUPTED_TRANSACTION=([a-zA-Z0-9_-]+)$/m', $log, $match) === 1, 'Нет прерванной транзакции');
    $journal = json_decode((string) file_get_contents($private . '/state/transactions/' . $match[1] . '.json'), true, 32, JSON_THROW_ON_ERROR);
    ensureSignedFixture($journal['state'] === 'rollback_verified' && $journal['live_mutation_started'] === true, 'Откат после изменения кода не подтверждён');
    ensureSignedFixture(str_contains($version, "VERSION = '1.2.0-rc.1'") && str_contains($version, 'VERSION_CODE = 12000;'), 'Не восстановлена версия 1.2');
    foreach (file($drill . '/before-rollback.sha256', FILE_IGNORE_NEW_LINES) as $line) {
        [$hash, $file] = explode('  ', $line, 2);
        ensureSignedFixture(hash_equals($hash, (string) hash_file('sha256', $file)), 'Не восстановлена контрольная сумма исходного файла');
    }
} elseif ($mode === 'committed') {
    ensureSignedFixture(str_contains($version, "VERSION = '1.3.0-alpha.1'") && str_contains($version, 'VERSION_CODE = 13000;'), 'Не установлена точная версия 1.3');
    foreach ($real['modules'] as $id) {
        foreach (['module.json', 'runtime.php'] as $file) {
            $relative = '/modules/' . $id . '/' . $file;
            $expected = hash_file('sha256', $target . $relative);
            ensureSignedFixture(is_string($expected) && is_file($live . $relative)
                && hash_equals($expected, (string) hash_file('sha256', $live . $relative)),
                'Файлы нового модуля отличаются от кандидата: ' . $relative);
        }
    }
    $states = [];
    foreach (glob($private . '/state/transactions/*.json') ?: [] as $journalPath) {
        $journal = json_decode((string) file_get_contents($journalPath), true, 32, JSON_THROW_ON_ERROR);
        $states[] = $journal['state'];
    }
    sort($states);
    ensureSignedFixture($states === ['committed', 'rollback_verified', 'rollback_verified'], 'Не подтверждены две отмены и одна фиксация');
    [$hash, $file] = explode('  ', trim((string) file_get_contents($drill . '/environment.sha256')), 2);
    ensureSignedFixture(hash_equals($hash, (string) hash_file('sha256', $file)), 'Изменена конфигурация .env');
} else {
    throw new RuntimeException('Неизвестный режим проверки');
}
foreach (glob($private . '/state/transactions/*.json') ?: [] as $journalPath) {
    $record = json_decode((string) file_get_contents($journalPath), true, 32, JSON_THROW_ON_ERROR);
    $names = array_column($record['backups']['database']['table_metadata'] ?? [], 'name');
    sort($names, SORT_STRING);
    ensureSignedFixture($names === $snapshot['table_inventory'], 'Резервная точка не охватывает все принадлежащие установке таблицы');
}
echo 'Подтверждены версия, состояние транзакции, права, лицензия, журнал, файл и изоляция БД: ' . $mode . PHP_EOL;
