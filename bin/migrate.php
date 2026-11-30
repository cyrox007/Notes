<?php

declare(strict_types=1);
require_once __DIR__ . '/../core/PrefixMysqli.php';


$root = dirname(__DIR__);
require_once $root . '/core/CliRuntime.php';
\Core\CliRuntime::loadEnvironment($root);
require_once $root . '/core/MigrationManifest.php';
require_once $root . '/core/ModuleManifest.php';
require_once $root . '/core/DatabaseOwnership.php';
require_once $root . '/core/MigrationBaseline.php';
require_once $root . '/core/Version.php';

$options = getopt('', ['dry-run', 'status', 'help', 'baseline-version-code:']);
if (isset($options['help'])) {
    echo "Использование: php bin/migrate.php [--dry-run|--status] [--baseline-version-code=N]\n";
    echo "  --dry-run               Показать ожидающие миграции без изменения БД.\n";
    echo "  --status                Показать применённые/ожидающие миграции и проверить контрольные суммы.\n";
    echo "  --baseline-version-code Код опубликованной исходной версии без schema_migrations.\n";
    exit(0);
}
$dryRun = isset($options['dry-run']);
$statusOnly = isset($options['status']);
$baselineVersionCode = null;
if (isset($options['baseline-version-code'])) {
    $baselineRaw = trim((string) $options['baseline-version-code']);
    if (preg_match('/^[1-9][0-9]{0,8}$/D', $baselineRaw) !== 1) {
        fwrite(STDERR, "Некорректный --baseline-version-code\n");
        exit(2);
    }
    $baselineVersionCode = (int) $baselineRaw;
}

$canonicalManifest = new \Core\MigrationManifest($root);
$canonical = $canonicalManifest->names();
$ownership = \Core\DatabaseOwnership::fromPackageRoot($root);
$manifest = $ownership->migrationNamesInCanonicalOrder($canonical);
$currentTables = $ownership->tables();
$packagedModules = $ownership->moduleIds();
$hasFiles = in_array('files', $packagedModules, true);

function envRequired(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || trim($value) === '') {
        throw new RuntimeException("Не задана обязательная переменная окружения: {$name}");
    }
    return trim($value);
}

function dbConnection(): mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new \Core\PrefixMysqli(
        (string) (getenv('DBHOST') ?: 'localhost'),
        envRequired('DBUSER'),
        (string) (getenv('DBPASS') ?: ''),
        envRequired('DBNAME'),
        (int) (getenv('DBPORT') ?: 3306)
    );
    $db->set_charset('utf8mb4');
    return $db;
}

function migrationTableExists(mysqli $db): bool
{
    $result = $db->query(
        "SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='schema_migrations' LIMIT 1"
    );
    return $result->num_rows === 1;
}

/** @return array<string,string> */
function appliedMigrations(mysqli $db): array
{
    if (!migrationTableExists($db)) {
        return [];
    }
    $result = $db->query('SELECT migration,checksum FROM schema_migrations ORDER BY id ASC');
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[(string) $row['migration']] = strtolower((string) $row['checksum']);
    }
    return $rows;
}

function ensureMigrationTable(mysqli $db): void
{
    $db->query(
        "CREATE TABLE IF NOT EXISTS schema_migrations (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            migration VARCHAR(190) NOT NULL,
            checksum CHAR(64) NOT NULL,
            applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_schema_migrations_name (migration)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/** @return list<string> */
function parseMigrationStatements(string $sql): array
{
    $delimiter = ';';
    $buffer = '';
    $statements = [];
    $lines = preg_split('/\R/u', $sql);
    if ($lines === false) {
        throw new RuntimeException('Некорректная миграция: SQL не является допустимым UTF-8');
    }
    foreach ($lines as $line) {
        if (preg_match('/^\s*--/', $line) === 1) {
            continue;
        }
        if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $match) === 1) {
            if (trim($buffer) !== '') {
                throw new RuntimeException('Некорректная миграция: DELIMITER изменён до завершения SQL-выражения');
            }
            $delimiter = (string) $match[1];
            continue;
        }
        if (trim($line) === '' && trim($buffer) === '') {
            continue;
        }
        $buffer .= $line . "\n";
        $trimmed = rtrim($buffer);
        if ($trimmed === '' || !str_ends_with($trimmed, $delimiter)) {
            continue;
        }
        $statement = trim(substr($trimmed, 0, -strlen($delimiter)));
        $buffer = '';
        if ($statement !== '') {
            $statements[] = $statement;
        }
    }
    if (trim($buffer) !== '') {
        throw new RuntimeException('Некорректная миграция: SQL-выражение не завершено');
    }
    return $statements;
}

function drainResults(mysqli $db): void
{
    while ($db->more_results()) {
        $db->next_result();
        if ($result = $db->store_result()) {
            $result->free();
        }
    }
}

function executeMigration(mysqli $db, string $sql, string $filename): void
{
    $db->query('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach (parseMigrationStatements($sql) as $index => $statement) {
            try {
                $result = ($db instanceof \Core\PrefixMysqli ? $db->schemaQuery($statement) : $db->query($statement));
                if ($result instanceof mysqli_result) {
                    $result->free();
                }
                drainResults($db);
            } catch (Throwable $error) {
                $sqlState = $error instanceof mysqli_sql_exception ? $error->getSqlState() : 'HY000';
                throw new RuntimeException(
                    'Ошибка миграции ' . $filename . '; SQL #' . ($index + 1)
                    . '; SQLSTATE=' . $sqlState . '; MySQL=' . $error->getCode()
                    . '; SHA-256=' . hash('sha256', $statement),
                    (int) $error->getCode(), $error
                );
            }
        }
    } finally {
        $db->query('SET FOREIGN_KEY_CHECKS=1');
    }
}

function recordMigration(mysqli $db, string $filename, string $checksum): void
{
    $stmt = $db->prepare('INSERT INTO schema_migrations (migration,checksum) VALUES (?,?)');
    $stmt->bind_param('ss', $filename, $checksum);
    $stmt->execute();
    $stmt->close();
}

function tableExists(mysqli $db, string $table): bool
{
    $stmt = $db->prepare(
        'SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=? LIMIT 1'
    );
    $physicalTable = $db instanceof \Core\PrefixMysqli ? $db->namespace->name($table) : $table;
        $stmt->bind_param('s', $physicalTable);
    $stmt->execute();
    $exists = $stmt->get_result()->num_rows === 1;
    $stmt->close();
    return $exists;
}

/** @param list<string> $tables */
function verifyCurrentContract(mysqli $db, array $tables, bool $hasFiles): void
{
    $missing = [];
    foreach ($tables as $table) {
        if (!tableExists($db, $table)) {
            $missing[] = $table;
        }
    }
    if ($missing !== []) {
        throw new RuntimeException('Контракт БД неполон; отсутствуют таблицы: ' . implode(', ', $missing));
    }

    if (!tableExists($db, 'system_settings')) {
        throw new RuntimeException('Контракт БД неполон; отсутствует таблица system_settings');
    }
    $result = $db->query(
        "SELECT setting_key,setting_value,setting_type,category,is_editable
         FROM system_settings WHERE setting_key IN ('installation_id','workspace_license_token')"
    );
    $settings = [];
    while ($row = $result->fetch_assoc()) {
        $settings[(string) $row['setting_key']] = $row;
    }
    foreach (['installation_id', 'workspace_license_token'] as $key) {
        if (!isset($settings[$key])) {
            throw new RuntimeException("Контракт БД неполон; отсутствует настройка {$key}");
        }
        if ((string) $settings[$key]['setting_type'] !== 'string'
            || (string) $settings[$key]['category'] !== 'licensing'
            || (int) $settings[$key]['is_editable'] !== 0) {
            throw new RuntimeException("Несовместимые метаданные настройки лицензирования: {$key}");
        }
    }
    $installationId = strtolower(trim((string) $settings['installation_id']['setting_value']));
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $installationId) !== 1) {
        throw new RuntimeException('Контракт БД неполон; installation_id не является UUID');
    }

    if ($hasFiles) {
        if (!tableExists($db, 'user_storage_quotas')) {
            throw new RuntimeException('Контракт БД неполон; отсутствует таблица user_storage_quotas');
        }
        $quota = $db->query(
            "SELECT setting_value,setting_type,category,is_editable FROM system_settings
             WHERE setting_key='file_manager_default_quota_bytes' LIMIT 1"
        )->fetch_assoc();
        if (!is_array($quota)
            || (string) $quota['setting_type'] !== 'integer'
            || (string) $quota['category'] !== 'file_manager'
            || (int) $quota['is_editable'] !== 1) {
            throw new RuntimeException('Контракт БД неполон; настройка квоты File Manager отсутствует или некорректна');
        }
    }
}

try {
    $db = dbConnection();
    $ledgerPresent = migrationTableExists($db);
    $applied = appliedMigrations($db);
    $baseline = [];

    // Старые опубликованные обновляторы 1.0.12/1.0.13 запускают уже новый
    // bin/migrate.php после переключения файлов, но ещё не умеют передавать
    // --baseline-version-code. В этом узком случае исходная версия берётся
    // только из активной внешней транзакции обновления, уже пересёкшей границу
    // необратимых изменений.
    if (!$ledgerPresent && $baselineVersionCode === null) {
        $baselineVersionCode = \Core\MigrationBaseline::activeUpdaterSourceVersionCode(
            $root,
            \Core\Version::VERSION_CODE
        );
    }

    \\Core\\MigrationBaseline::assertTrackedSource12000($baselineVersionCode, $canonical, $manifest, $applied);

    if (!$ledgerPresent && is_int($baselineVersionCode) && $baselineVersionCode > 0) {
        $baseline = \Core\MigrationBaseline::appliedNames($canonical, $baselineVersionCode);
        foreach ($baseline as $filename) {
            $applied[$filename] = hash('sha256', $canonicalManifest->readMigration($filename));
        }

        if (!$statusOnly && !$dryRun && $baseline !== []) {
            ensureMigrationTable($db);
            foreach ($baseline as $filename) {
                recordMigration($db, $filename, (string) $applied[$filename]);
            }
            $ledgerPresent = true;
        }
    }

    // Каждая запись журнала остаётся проверяемой по неизменяемому каноническому набору,
    // даже когда модуль-владелец отсутствует в составе текущего пакета.
    foreach ($applied as $filename => $checksum) {
        if (!in_array($filename, $canonical, true)) {
            throw new RuntimeException('Журнал миграций содержит запись вне канонического манифеста: ' . $filename);
        }
        $sql = $canonicalManifest->readMigration($filename);
        if (!\Core\MigrationManifest::matchesChecksum($sql, $checksum)) {
            throw new RuntimeException(
                "Контрольная сумма уже применённой миграции {$filename} не совпадает. Не изменяйте применённые миграции; создайте новую."
            );
        }
    }

    $pending = [];
    foreach ($manifest as $filename) {
        if (!isset($applied[$filename])) {
            $pending[] = $filename;
        }
    }

    if ($statusOnly || $dryRun) {
        foreach ($manifest as $filename) {
            echo sprintf("%-8s %s\n", in_array($filename, $pending, true) ? 'PENDING' : 'APPLIED', $filename);
        }
        $selectedApplied = count($manifest) - count($pending);
        echo sprintf("Итого: %d применено, %d ожидает\n", $selectedApplied, count($pending));
        if ($statusOnly && $pending === []) {
            verifyCurrentContract($db, $currentTables, $hasFiles);
            echo "Контракт схемы: OK\n";
        }
        $db->close();
        exit(0);
    }

    ensureMigrationTable($db);
    if ($baseline !== []) {
        echo sprintf(
            "Журнал миграций инициализирован из опубликованной версии %d: %d записей\n",
            $baselineVersionCode,
            count($baseline)
        );
    }
    foreach ($pending as $filename) {
        $sql = $canonicalManifest->readMigration($filename);
        $checksum = hash('sha256', $sql);
        echo "Применение {$filename} ... ";
        executeMigration($db, $sql, $filename);
        recordMigration($db, $filename, $checksum);
        echo "OK\n";
    }

    verifyCurrentContract($db, $currentTables, $hasFiles);
    echo $pending === []
        ? "База данных актуальна. Контракт схемы: OK\n"
        : 'Применено миграций: ' . count($pending) . ". Контракт схемы: OK\n";
    $db->close();
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка миграции: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
