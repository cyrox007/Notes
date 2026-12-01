<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/CliRuntime.php';
$root = \Core\CliRuntime::loadEnvironment();
\Core\CliRuntime::registerAutoloader($root);
require_once $root . '/tools/performance/QueryPlans.php';

function checkPlans(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** Проверяем именно существующие CLI-команды, а не их копии в тесте. */
function runPlanCommand(string $root, array $arguments, int $expected = 0): string
{
    $error = tempnam(sys_get_temp_dir(), 'perf-plan-stderr-');
    try {
        $process = proc_open([PHP_BINARY, ...$arguments], [
            0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $error, 'w'],
        ], $pipes, $root);
        checkPlans(is_resource($process), 'Не запущена CLI-команда');
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        if ($status !== $expected) {
            // Все данные и ключи этого теста одноразовые; не печатаем целый JSON.
            throw new RuntimeException('Код CLI ' . $status . ', ожидался ' . $expected . ': '
                . substr((string) file_get_contents($error), 0, 3000) . ' '
                . substr((string) $output, 0, 2000));
        }
        return (string) $output;
    } finally {
        unlink($error);
    }
}

if (getenv('CI') !== 'true' || getenv('DBHOST') !== '127.0.0.1'
    || getenv('DBNAME') !== 'workspace_sql_profile_test') {
    throw new RuntimeException('Проверка разрешена только в одноразовой БД CI');
}
$config = \Core\Config::$db_connection;
$dsn = 'mysql:host=' . $config['hostname'] . ';port=' . $config['port'] . ';dbname=' . $config['database'];
$admin = new PDO($dsn, $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$password = bin2hex(random_bytes(24));
$admin->exec("CREATE USER 'perf_plan_reader'@'%' IDENTIFIED BY " . $admin->quote($password));
$admin->exec("GRANT SELECT ON " . chr(96) . $config['database'] . chr(96) . ".* TO 'perf_plan_reader'@'%'");
putenv('PERF_SQL_DBUSER=perf_plan_reader');
putenv('PERF_SQL_DBPASS=' . $password);
putenv('UNIQUE_KEY=' . bin2hex(random_bytes(32)));
putenv('MSG_SECRET_KEY=' . bin2hex(random_bytes(32)));
putenv('WS_TICKET_SECRET=' . bin2hex(random_bytes(32)));

$schemaFiles = array_map(static fn (string $file): string => $root . '/' . $file,
    \Core\DatabaseOwnership::fromPackageRoot($root)->schemaFiles());
foreach (['database/migrations/20261017_mutation_commands.sql',
          'database/migrations/20261019_defects_foundation.sql',
          'database/migrations/20261021_notification_action_tokens.sql'] as $migration) {
    $schemaFiles[] = $root . '/' . $migration;
}
$installer = new \Core\InstallerDatabaseService();
$credentials = tempnam(sys_get_temp_dir(), 'perf-plan-users-');
try {
    foreach (['', 'plans_'] as $prefix) {
        putenv('DBPREFIX=' . $prefix);
        $installer->importSchemas($config['hostname'], (int) $config['port'], $config['database'],
            $config['username'], $config['password'], $schemaFiles);
        $fixture = 'perf_plans_';
        runPlanCommand($root, ['tools/performance/prepare-users.php', '--count=3', '--prefix=' . $fixture,
            '--output=' . $credentials]);
        $dataset = ['tools/performance/prepare-dataset.php', '--max-users=3', '--prefix=' . $fixture, '--large-registries=ci'];
        runPlanCommand($root, $dataset);
        $command = ['tools/performance/sample-metrics.php', '--explain-cases', '--fixture-prefix=' . $fixture];
        $first = json_decode(runPlanCommand($root, $command), true, 64, JSON_THROW_ON_ERROR);
        checkPlans($first['valid'] && count($first['cases']) === count(QueryPlans::catalog($root)), 'Не выполнены все пробы');
        checkPlans($first['dbprefix_enabled'] === ($prefix !== ''), 'Не совпадает DBPREFIX отчёта');
        foreach ($first['cases'] as $id => $case) {
            checkPlans($case['status'] === 'ok' && $case['estimated'] !== [] && $case['actual'] !== [], 'Неполный план ' . $id);
            checkPlans(in_array(true, array_column($case['actual'], 'executed'), true), 'Нет фактического выполнения ' . $id);
        }
        checkPlans(!str_contains(json_encode($first, JSON_THROW_ON_ERROR), $password), 'Пароль наблюдателя попал в отчёт');
        checkPlans(!str_contains(json_encode($first, JSON_THROW_ON_ERROR), $fixture . '0001'), 'Логин пользователя попал в отчёт');
        $pdo = new \Core\PrefixPDO($dsn, $config['username'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db = \Core\DatabaseManager::forConnection($pdo);
        $owners = $db->fetchAll('SELECT id FROM users WHERE LEFT(username,11)=:prefix ORDER BY id', ['prefix' => $fixture]);
        checkPlans(count($owners) === 3, 'Не созданы три независимых владельца');
        $counts = [];
        foreach ($owners as $row) {
            $counts[] = (int) $db->fetchValue('SELECT COUNT(*) FROM notes WHERE user_id=:id', ['id' => (int) $row['id']]);
        }
        checkPlans($counts === [80,40,12], 'Не сохранено неравномерное распределение заметок: ' . json_encode($counts));
        checkPlans(array_column($first['fixture_rows']['personal'], 'notes') === $counts,
            'Распределение владельцев отсутствует в отчёте или неверно');
        foreach (['owner_shares','folder_children','board_items','group_messages','global_nodes','owner_defects','owner_permits'] as $key) {
            checkPlans(($first['fixture_rows']['registries'][$key] ?? 0) >= 80, 'Не зафиксирован объём ' . $key);
        }
        checkPlans($first['table_rows']['file_shares'] === 80 && $first['table_rows']['defects'] === 80
            && $first['table_rows']['work_permit_documents'] === 80, 'Не наполнены крупные реестры');
        checkPlans((int) $db->fetchValue('SELECT COUNT(*) FROM task_board_members WHERE user_id=:id', ['id' => $owners[2]['id']]) === 0,
            'Посторонний пользователь попал в состав доски');
        checkPlans((int) $db->fetchValue("SELECT COUNT(*) FROM user_to_dialogs u JOIN dialogs d ON d.id=u.dialog_id
            WHERE u.user_id=:id AND d.type='group'", ['id' => $owners[2]['id']]) === 0, 'Посторонний пользователь попал в группу');

        runPlanCommand($root, $dataset);
        $second = json_decode(runPlanCommand($root, $command), true, 64, JSON_THROW_ON_ERROR);
        checkPlans($first['table_rows'] === $second['table_rows'] && $first['fixture_rows'] === $second['fixture_rows'],
            'Повторное наполнение изменило число строк или распределение');
        $only = json_decode(runPlanCommand($root, [...$command, '--case=notes.personal.first']), true, 64, JSON_THROW_ON_ERROR);
        checkPlans(array_keys($only['cases']) === ['notes.personal.first'], 'Не работает выбор одной пробы');
        runPlanCommand($root, [...$command, '--case=SELECT 1'], 1);
        putenv('PERF_ISOLATED_STAND=0');
        runPlanCommand($root, $command, 1);
        putenv('PERF_ISOLATED_STAND=1');
        // Запрещены даже реальные учётные данные администратора.
        putenv('PERF_SQL_DBUSER=' . $config['username']);
        putenv('PERF_SQL_DBPASS=' . $config['password']);
        runPlanCommand($root, $command, 1);
        putenv('PERF_SQL_DBUSER=perf_plan_reader');
        putenv('PERF_SQL_DBPASS=' . $password);
        echo 'DBPREFIX=' . $prefix . ': ' . count($first['cases'])
            . " планов, распределения, границы объектов и повторное наполнение подтверждены.\n";
    }
} finally {
    unlink($credentials);
    $admin->exec("DROP USER 'perf_plan_reader'@'%'");
}
