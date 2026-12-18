<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/UpdatePath.php';
require_once __DIR__ . '/../core/ModuleManifest.php';
require_once __DIR__ . '/../core/DatabaseOwnership.php';
require_once __DIR__ . '/../core/MigrationManifest.php';
require_once __DIR__ . '/../core/Source12000CompositionBridge.php';

use Core\UpdatePath;

/**
 * Формирует отдельные файлы подготовки для опубликованной r2.
 * Не изменяет исходную установку, БД, журнал, внешние исполнители и релизы.
 */
function sourceRuntimePinnedBytes(string $source, string $relative, string $expected): string
{
    if (!UpdatePath::safeRelative($relative) || preg_match('/^[a-f0-9]{40}$/D', $expected) !== 1) {
        throw new RuntimeException('Неизвестный исходный файл: ' . $relative);
    }
    $path = $source . '/' . $relative;
    $real = realpath($path);
    if (!is_string($real) || UpdatePath::normalize($real) !== UpdatePath::normalize($path)
        || !is_file($path) || is_link($path)) {
        throw new RuntimeException('Небезопасный исходный файл: ' . $relative);
    }
    $bytes = file_get_contents($path);
    if (!is_string($bytes)) {
        throw new RuntimeException('Не удалось прочитать исходный файл: ' . $relative);
    }
    foreach ([$bytes, str_replace("\r\n", "\n", $bytes)] as $variant) {
        if (hash_equals($expected, sha1('blob ' . strlen($variant) . "\0" . $variant))) {
            return $variant;
        }
    }
    throw new RuntimeException('Файл отличается от опубликованной r2: ' . $relative);
}

function sourceRuntimeInputs(string $source, array $pins, string $composition): array
{
    $actual = [];
    foreach (['database/*.sql', 'database/migrations/*.sql', 'modules/*/module.json'] as $pattern) {
        $paths = glob($source . '/' . $pattern);
        if ($paths === false) {
            throw new RuntimeException('Не удалось перечислить исходные описания БД.');
        }
        foreach ($paths as $path) {
            $relative = substr(UpdatePath::normalize($path), strlen($source) + 1);
            $actual[$relative] = sourceRuntimePinnedBytes($source, $relative, $pins[$relative] ?? '');
        }
    }
    $expected = array_filter(array_keys($pins), static fn (string $path): bool =>
        preg_match('~^database/(?:migrations/)?[^/]+\.sql$|^modules/[^/]+/module\.json$~D', $path) === 1);
    if ($composition === 'without-defects') {
        if (file_exists($source . '/modules/defects') || is_link($source . '/modules/defects')) {
            throw new RuntimeException('Сокращённая композиция требует отсутствия каталога модуля «Дефекты».');
        }
        $expected = array_values(array_diff($expected, ['modules/defects/module.json']));
    }
    $names = array_keys($actual);
    sort($expected, SORT_STRING);
    sort($names, SORT_STRING);
    if ($names !== $expected) {
        throw new RuntimeException('Состав файлов не соответствует явно выбранной композиции опубликованной r2.');
    }
    return $actual;
}

/**
 * Пока не принята смена состава при переходе с 1.2, проверяем тот же набор
 * модулей и исторических миграций в выбранном пакете 1.3. PHP кандидата
 * не выполняется; проверка предшествует созданию файла результата.
 */
function sourceRuntimeAssertTarget(string $source, string $candidate, array $pins, bool $bridge): array
{
    $versionPath = $candidate . '/core/Version.php';
    $real = realpath($versionPath);
    $size = is_string($real) && is_file($real) ? filesize($real) : false;
    if (!is_string($real) || UpdatePath::normalize($real) !== UpdatePath::normalize($versionPath)
        || is_link($versionPath) || !is_int($size) || $size < 1 || $size > 65536) {
        throw new RuntimeException('Не подтверждён файл версии целевого пакета.');
    }
    $version = file_get_contents($versionPath);
    if (!is_string($version) || preg_match('/public const VERSION_CODE = ([0-9]+);/', $version, $match) !== 1
        || (int) $match[1] < 13000 || (int) $match[1] >= 14000) {
        throw new RuntimeException('Целевой пакет не относится к линии 1.3.');
    }
    $sourceOwnership = Core\DatabaseOwnership::fromPackageRoot($source);
    $targetOwnership = Core\DatabaseOwnership::fromPackageRoot($candidate);
    $removed = array_diff($sourceOwnership->moduleIds(), $targetOwnership->moduleIds());
    $added = array_diff($targetOwnership->moduleIds(), $sourceOwnership->moduleIds());
    if ($removed !== [] || (!$bridge && $added !== [])) {
        throw new RuntimeException('Состав исходных и целевых модулей различается; требуется отдельный переход.');
    }
    if ($bridge && ($added === [] || array_diff($sourceOwnership->tables(), $targetOwnership->tables()) !== [])) {
        throw new RuntimeException('Мост r2 предназначен только для добавления модулей с сохранением исходных таблиц.');
    }

    $sourceNames = (new Core\MigrationManifest($source))->names();
    $targetNames = (new Core\MigrationManifest($candidate))->names();
    if ($sourceNames !== array_slice($targetNames, 0, count($sourceNames))
        || $sourceOwnership->migrationNamesInCanonicalOrder($sourceNames)
            !== array_values(array_intersect($targetOwnership->migrationNamesInCanonicalOrder($targetNames), $sourceNames))) {
        throw new RuntimeException('Исторический состав или порядок миграций целевого пакета отличается от r2.');
    }
    foreach ($sourceNames as $name) {
        $path = 'database/migrations/' . $name;
        sourceRuntimePinnedBytes($candidate, $path, $pins[$path] ?? '');
    }
    if (!$bridge) {
        return [];
    }
    $sourceSelected = $sourceOwnership->migrationNamesInCanonicalOrder($sourceNames);
    $targetSelected = $targetOwnership->migrationNamesInCanonicalOrder($targetNames);
    if (array_diff($targetSelected, $sourceSelected) === []
        || array_diff($targetOwnership->tables(), $sourceOwnership->tables()) === []) {
        throw new RuntimeException('Мост r2 требует новых таблиц и новых миграций.');
    }
    // Для r2 разрешаем только добавление модулей с SQL после исторической границы.
    // Возврат отсутствовавших исторических модулей требует отдельной процедуры.
    foreach ($added as $id) {
        $module = Core\ModuleManifest::fromFile($candidate . '/modules/' . $id . '/module.json', $id);
        $migrations = array_map('basename', $module->databaseMigrations());
        if ($migrations === [] || array_intersect($migrations, $sourceNames) !== []) {
            throw new RuntimeException('Добавляемый модуль должен иметь новые, а не исторические миграции: ' . $id);
        }
    }
    $paths = ['core/Version.php', 'database/migrations/manifest.json', ...$targetOwnership->schemaFiles()];
    foreach ($targetOwnership->moduleIds() as $id) {
        $paths[] = 'modules/' . $id . '/module.json';
    }
    foreach ($targetNames as $name) {
        $paths[] = 'database/migrations/' . $name;
    }
    $hashes = [];
    foreach (array_unique($paths) as $relative) {
        $path = $candidate . '/' . $relative;
        $real = realpath($path);
        if (!UpdatePath::safeRelative($relative) || !is_string($real)
            || UpdatePath::normalize($real) !== UpdatePath::normalize($path)
            || !is_file($path) || is_link($path)) {
            throw new RuntimeException('Небезопасный файл целевого пакета: ' . $relative);
        }
        $hash = hash_file('sha256', $path);
        if (!is_string($hash)) {
            throw new RuntimeException('Не удалось проверить файл целевого пакета: ' . $relative);
        }
        $hashes[$relative] = $hash;
    }
    ksort($hashes, SORT_STRING);
    return [
        'source_tables' => $sourceOwnership->tables(),
        'source_migrations' => $sourceSelected,
        'target_modules' => $targetOwnership->moduleIds(),
        'target_tables' => $targetOwnership->tables(),
        'target_migrations' => $targetSelected,
        'hashes' => $hashes,
    ];
}

function sourceRuntimeDefinitions(array $definitions, array $inputs): array
{
    // Воспроизводим правила DatabasePrefix опубликованной r2, но записываем
    // результат явно: автономному исполнителю не нужны файлы живой установки.
    foreach ($inputs as $path => $bytes) {
        if (str_ends_with($path, '.sql')) {
            preg_match_all('/\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?\x60?([a-zA-Z_][a-zA-Z0-9_]*)/i', $bytes, $matches);
            foreach ($matches[1] as $name) {
                $definitions['tables'][strtolower($name)] = true;
            }
            preg_match_all('/\b(?:CONSTRAINT|TRIGGER|PROCEDURE|FUNCTION)\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?\x60?([a-zA-Z_][a-zA-Z0-9_]*)/i', $bytes, $matches);
            foreach ($matches[1] as $name) {
                $definitions['objects'][strtolower($name)] = true;
            }
        } else {
            $manifest = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
            foreach ($manifest['database']['tables'] ?? [] as $name) {
                if (!is_string($name) || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name) !== 1) {
                    throw new RuntimeException('Недопустимый идентификатор таблицы.');
                }
                $definitions['tables'][$name] = true;
            }
        }
    }
    ksort($definitions['tables'], SORT_STRING);
    ksort($definitions['objects'], SORT_STRING);
    return $definitions;
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
try {
    $options = getopt('', ['source-root:', 'target-root:', 'output:', 'composition:', 'bridge', 'help'], $end);
    if (isset($options['help'])) {
        echo "Подготовка автономного исполнителя опубликованной r2 для перехода на 1.3.\n"
            . "--source-root=КАТАЛОГ --output=НОВЫЙ_ВНЕШНИЙ_ФАЙЛ [--composition=full|without-defects] [--target-root=КАТАЛОГ_КАНДИДАТА] [--bridge]\n"
            . "Команда формирует реестр, исправленную сверку таблиц отката и при необходимости дополнение владения БД; --bridge дополнительно формирует два файла проверок r2. Исходная установка не меняется.\n";
        exit(0);
    }
    $source = realpath((string) ($options['source-root'] ?? ''));
    $output = $options['output'] ?? null;
    $target = UpdatePath::normalize(dirname(__DIR__));
    $candidate = realpath((string) ($options['target-root'] ?? $target));
    if ($end !== $argc || !is_string($source) || !is_dir($source) || !is_string($output)
        || !is_string($candidate) || !is_dir($candidate)
        || !UpdatePath::isAbsolute($output) || basename($output) !== 'DatabaseIdentifiers.php') {
        throw new RuntimeException('Укажите отдельный каталог исходной r2 и новый абсолютный путь DatabaseIdentifiers.php.');
    }
    $source = UpdatePath::normalize($source);
    $candidate = UpdatePath::normalize($candidate);
    $parent = realpath(dirname($output));
    if (!is_string($parent) || !is_dir($parent)
        || UpdatePath::inside($source, $target) || UpdatePath::inside($target, $source)
        || UpdatePath::inside($source, $candidate) || UpdatePath::inside($candidate, $source)
        || UpdatePath::inside($parent, $source) || UpdatePath::inside($parent, $target)
        || UpdatePath::inside($parent, $candidate)) {
        throw new RuntimeException('Исходная установка и каталог результата должны быть изолированы от дерева 1.3.');
    }
    $output = UpdatePath::normalize($parent) . '/DatabaseIdentifiers.php';
    $baseline = json_decode((string) file_get_contents($target . '/database/baselines/12000-r2.json'), true, 16, JSON_THROW_ON_ERROR);
    if (($baseline['source_commit'] ?? null) !== '7c5825a6f8b628196441b5c096495f5c48004d6b') {
        throw new RuntimeException('Неизвестная исходная поставка.');
    }
    $pins = $baseline['git_blob_sha1'];
    foreach ([
        'core/Version.php' => $pins['core/Version.php'],
        'database/migrations/manifest.json' => $pins['database/migrations/manifest.json'],
        'core/DatabaseIdentifiers.php' => '4f35ee727439970218ad8a9cea923a948c9f66a3',
        'core/DatabasePrefix.php' => 'adbd9a411b8d0fcc84ed17403233a6d51c652cb2',
        'core/UpdateExternalRuntime.php' => 'f2c2cf1fa875659e74367a986fd20001950be919',
        'core/UpdateWebTransaction.php' => 'a7117150901ad2e577912397d804f5cd56f828c9',
        'bin/update_web_entry.php' => 'a71bffb905cc933bef88b5e48bb11c72a60c5c3d',
    ] as $path => $hash) {
        sourceRuntimePinnedBytes($source, $path, $hash);
    }
    $composition = $options['composition'] ?? 'full';
    if (!is_string($composition) || !in_array($composition, ['full', 'without-defects'], true)) {
        throw new RuntimeException('Неизвестная композиция исходного пакета.');
    }
    $inputs = sourceRuntimeInputs($source, $pins, $composition);
    $bridge = isset($options['bridge']);
    if ($bridge && !isset($options['target-root'])) {
        throw new RuntimeException('Для моста r2 укажите фактический целевой пакет.');
    }
    $plan = sourceRuntimeAssertTarget($source, $candidate, $pins, $bridge);
    // The frozen r2 verifier must compare the same set regardless of server collation.
    // Prepare only the pinned implementation; retain every other restore check.
    $restorer = sourceRuntimePinnedBytes($source, 'core/UpdateDatabaseRestorer.php', '958980d2588bf227bf93959050b8666e5c51c071');
    $restoreSort = "        sort(\$expectedNames, SORT_STRING);";
    if (substr_count($restorer, $restoreSort) !== 1) {
        throw new RuntimeException('Исходная проверка набора таблиц отката r2 не подтверждена.');
    }
    $files = ['UpdateDatabaseRestorer.php' => str_replace(
        $restoreSort,
        $restoreSort . "\n        sort(\$actualNames, SORT_STRING);",
        $restorer
    )];
    // Исходный список r2 заморожен. Дополняем только подтверждённый
    // файл владения и только известными миграциями из manifest кандидата.
    // Сам опубликованный пакет не объявляет эти миграции и ничего не получает.
    $knownCoreAdditions = [
        '20261201_users_active_directory_index.sql',
        '20261201_notification_sms_quota.sql',
        '20261108_auth_session_epoch.sql',
        '20261205_workspace_search_metadata.sql',
        '20261208_workspace_search_generation_state.sql',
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
    ];
    $pendingCore = array_intersect($knownCoreAdditions, (new Core\MigrationManifest($candidate))->names());
    if ($pendingCore !== []) {
        $ownership = sourceRuntimePinnedBytes($source, 'core/DatabaseOwnership.php', 'bc086185347d1d075e16ac878592aee6c8fc80d6');
        $anchor = "        '20261017_mutation_commands.sql',";
        if (substr_count($ownership, $anchor) !== 1) {
            throw new RuntimeException('Исходный список платформенных миграций r2 не подтверждён.');
        }
        foreach ($pendingCore as $name) {
            $anchor .= "\n        '" . $name . "',";
        }
        $ownership = str_replace("        '20261017_mutation_commands.sql',", $anchor, $ownership);

        if (in_array('20261201_notification_sms_quota.sql', $pendingCore, true)) {
            $tableAnchor = "                'notification_runtime_state',";
            if (substr_count($ownership, $tableAnchor) !== 1) {
                throw new RuntimeException('Исходный список таблиц уведомлений r2 не подтверждён.');
            }
            $quotaOwnership = <<<'PHP'
                ... (in_array('database/migrations/20261201_notification_sms_quota.sql', $this->packageCoreMigrations, true)
                    ? ['notification_sms_quota'] : []),
PHP;
            $ownership = str_replace($tableAnchor, $tableAnchor . "\n" . $quotaOwnership, $ownership);
        }
        // Match DatabaseOwnership::tables() order in the candidate. A second
        // replacement at the same source anchor would reverse these tables.
        $newTableOwnership = [];
        foreach ([
            '20261205_workspace_search_metadata.sql' => 'workspace_search_metadata',
            '20261208_workspace_search_generation_state.sql' => 'workspace_search_generation_state',
            '20261213_automation_rules.sql' => 'automation_rules',
            '20261213_automation_operations.sql' => 'automation_operations',
        ] as $migration => $table) {
            if (in_array($migration, $pendingCore, true)) {
                $newTableOwnership[] = strtr(<<<'PHP'
        if (in_array('database/migrations/__MIGRATION__', $this->packageCoreMigrations, true)) {
            $coreTables[] = '__TABLE__';
        }
PHP, ['__MIGRATION__' => $migration, '__TABLE__' => $table]);
            }
        }
        if ($newTableOwnership !== []) {
            $tableAnchor = <<<'PHP'
            $coreTables[] = 'mutation_commands';
        }
PHP;
            if (substr_count($ownership, $tableAnchor) !== 1) {
                throw new RuntimeException('Исходный список таблиц ядра r2 не подтверждён.');
            }
            $ownership = str_replace($tableAnchor, $tableAnchor . "\n\n" . implode("\n", $newTableOwnership), $ownership);
        }
        $files['DatabaseOwnership.php'] = $ownership;
    }
    if ($bridge) {
        $oldPreflight = sourceRuntimePinnedBytes($source, 'core/UpdateMigrationPreflight.php', '673c2776decdfbc40942e00a8809d3cfdb8aa869');
        $oldPrefix = sourceRuntimePinnedBytes($source, 'core/PrefixMysqli.php', '6215d485eb2d1f20fcabd756f0738f1fcec0d669');
        $files += Core\Source12000CompositionBridge::build($oldPreflight, $oldPrefix, $plan);
    }
    // Читается только известный статический PHP-массив с проверенным Git SHA.
    $definitions = require $source . '/core/DatabaseIdentifiers.php';
    $definitions = sourceRuntimeDefinitions($definitions, $inputs);
    $bytes = "<?php\n// Подготовленный реестр опубликованной r2 для перехода на 1.3.\nreturn "
        . var_export($definitions, true) . ";\n";
    if (PHP_OS_FAMILY === 'Windows') {
        // The frozen executor loads the source mutator, not the candidate's.
        // Use only the pinned r2 input and the implementation shipped with this tool,
        // never a PHP file supplied by --target-root.
        sourceRuntimePinnedBytes($source, 'core/UpdateFileMutator.php', '98ca19172ccbf6fc98c48a5ed6d48e1b5a1e6e61');
        $mutator = file_get_contents($target . '/core/UpdateFileMutator.php');
        if (!is_string($mutator) || $mutator === '') {
            throw new RuntimeException('Cannot read the Windows updater mutator');
        }
        $files['UpdateFileMutator.php'] = $mutator;
    }
    $files = ['DatabaseIdentifiers.php' => $bytes] + $files;
    $written = [];
    try {
        foreach ($files as $name => $contents) {
            $file = dirname($output) . '/' . $name;
            $umask = umask(0077);
            $handle = @fopen($file, 'xb');
            umask($umask);
            if (!is_resource($handle)) {
                throw new RuntimeException('Файл результата уже существует или недоступен: ' . $name);
            }
            $written[] = $file;
            try {
                if (fwrite($handle, $contents) !== strlen($contents) || !fflush($handle)) {
                    throw new RuntimeException('Не удалось полностью записать файл: ' . $name);
                }
            } finally {
                fclose($handle);
            }
            if (!hash_equals(hash('sha256', $contents), (string) hash_file('sha256', $file))) {
                throw new RuntimeException('Не совпала контрольная сумма результата: ' . $name);
            }
        }
    } catch (Throwable $error) {
        foreach ($written as $file) {
            @unlink($file);
        }
        throw $error;
    }
    echo json_encode(['status' => 'ok', 'composition' => $composition, 'tables' => count($definitions['tables']),
        'objects' => count($definitions['objects']), 'bridge' => $bridge, 'files' => array_map(static fn (string $contents): string => hash('sha256', $contents), $files), 'sha256' => hash('sha256', $bytes)],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Подготовка остановлена: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
