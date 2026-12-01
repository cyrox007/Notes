<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/CliRuntime.php';
$root = \Core\CliRuntime::loadEnvironment();
\Core\CliRuntime::registerAutoloader($root);
require_once $root . '/tools/performance/SqlProfile.php';

function checkSqlProfile(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

if (getenv('CI') !== 'true' || getenv('DBHOST') !== '127.0.0.1'
    || getenv('DBNAME') !== 'workspace_sql_profile_test') {
    throw new RuntimeException('Тест разрешён только на одноразовой БД CI');
}
$profile = SqlProfile::connect();
$config = \Core\Config::$db_connection;
$dsn = 'mysql:host=' . $config['hostname'] . ';port=' . $config['port'] . ';dbname=' . $config['database'];
$admin = new PDO('mysql:host=' . $config['hostname'] . ';port=' . $config['port'],
    $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$settings = $admin->query(
    "SHOW GLOBAL VARIABLES WHERE Variable_name IN
    ('general_log','slow_query_log','log_output','long_query_time','min_examined_row_limit','log_slow_admin_statements')"
)->fetchAll(PDO::FETCH_KEY_PAIR);
$settings = array_change_key_case($settings, CASE_LOWER);
checkSqlProfile($settings['slow_query_log'] === 'OFF' && $settings['general_log'] === 'OFF', 'Ожидался чистый одноразовый стенд');
$transactionConsumers = $admin->query(
    "SELECT NAME, ENABLED FROM performance_schema.setup_consumers
     WHERE NAME IN ('events_transactions_current','events_transactions_history_long',
                    'events_statements_current','events_statements_history_long')"
)->fetchAll(PDO::FETCH_KEY_PAIR);
$transactionInstrument = $admin->query(
    "SELECT ENABLED,TIMED FROM performance_schema.setup_instruments WHERE NAME='transaction'"
)->fetch(PDO::FETCH_ASSOC);
try {
    $admin->exec("UPDATE performance_schema.setup_instruments SET ENABLED='YES',TIMED='YES' WHERE NAME='transaction'");
    $admin->exec("UPDATE performance_schema.setup_consumers SET ENABLED='YES'
        WHERE NAME IN ('events_transactions_current','events_transactions_history_long',
                       'events_statements_current','events_statements_history_long')");
    $admin->exec("SET GLOBAL log_output='TABLE'");
    $admin->exec('SET GLOBAL long_query_time=0');
    $admin->exec('SET GLOBAL min_examined_row_limit=0');
    $admin->exec('SET GLOBAL log_slow_admin_statements=ON');
    $admin->exec('SET GLOBAL slow_query_log=ON');
    $admin->exec('SET GLOBAL general_log=ON');
    foreach (['', 'stage2_'] as $prefix) {
        putenv('DBPREFIX=' . $prefix);
        $pdo = new \Core\PrefixPDO($dsn, $config['username'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $mysqli = new \Core\PrefixMysqli($config['hostname'], $config['username'], $config['password'],
            $config['database'], (int) $config['port']);
        $pdo->exec('CREATE TABLE notes (id INT PRIMARY KEY, content VARCHAR(100)) ENGINE=InnoDB');
        $pdo->exec("INSERT INTO notes VALUES (1,'synthetic')");
        $before = $profile->snapshot(true);
        $statement = $pdo->prepare('SELECT content FROM notes WHERE id = ? AND ? <> ?');
        $secret = 'SQL_PROFILE_SECRET_19281';
        foreach ([1, 2, 3] as $i) {
            $statement->execute([$i, $secret, 'other']);
            $statement->fetchAll();
            $statement->closeCursor();
        }
        $mysqli->query("SELECT SLEEP(0.02), content FROM notes WHERE id=1")->free();
        $pdo->beginTransaction();
        $pdo->exec("UPDATE notes SET content='changed' WHERE id=1");
        $pdo->commit();
        $after = $profile->snapshot(true);
        $delta = SqlProfile::delta($before, $after);
        $logged = $profile->slowInterval($before, $after);
        checkSqlProfile($logged['valid'], 'Журнал не подтвердил native Execute: ' . $logged['native_executions'] . '/' . $logged['native_execute_global'] . '; не разобрано: ' . $logged['unclassified_executions']);
        checkSqlProfile($delta['valid'] && $delta['executions'] >= 3, 'Не получена достоверная статистика');
        checkSqlProfile((int) $delta['native_execute_global'] >= 3, 'Не учтены выполнения native prepared statements');
        checkSqlProfile(!str_contains(json_encode([$before, $after, $delta, $logged], JSON_THROW_ON_ERROR), $secret),
            'Параметр запроса попал в артефакт');
        $rows = $delta['digests'];
        $prepared = array_values(array_filter($rows, static fn (array $r): bool =>
            str_contains(strtolower($r['template']), 'content') && str_contains(strtolower($r['template']), 'where')
            && !str_contains(strtolower($r['template']), 'sleep') && str_starts_with(strtoupper($r['template']), 'SELECT')));
        // Нативный протокол не на каждой конфигурации даёт отпечаток.
        // Не выдаём глобальный счётчик Execute за покрытие SQL-шаблонов.
        echo 'DBPREFIX=' . $prefix . ': native Execute=' . $delta['native_execute_global']
            . '; выполнения видимого подготовленного шаблона=' . array_sum(array_column($prepared, 'executions')) . PHP_EOL;
        $loggedPrepared = array_filter($logged['digests'], static fn (array $r): bool =>
            str_contains(strtolower($r['template']), 'content') && str_contains(strtolower($r['template']), 'where')
            && !str_contains(strtolower($r['template']), 'sleep') && str_starts_with(strtoupper($r['template']), 'SELECT'));
        checkSqlProfile(array_sum(array_column($loggedPrepared, 'executions')) === 3,
            'General Log не подтвердил ровно три исполнения подготовленного шаблона');
        checkSqlProfile(array_sum(array_column($loggedPrepared, 'timed_executions')) === 3,
            'Slow Log не подтвердил время трёх исполнений: ' . array_sum(array_column($loggedPrepared, 'timed_executions')));
        $counts = $profile->generalCounts($before['mysql_time']);
        checkSqlProfile($counts['native_executions'] === 3, 'Общий счётчик General Log не исключил Prepare');
        $slow = array_values(array_filter($rows, static fn (array $r): bool => str_contains(strtolower($r['template']), 'sleep')));
        checkSqlProfile(count($slow) === 1 && $slow[0]['mean_ms'] >= 10, 'Не выявлен медленный запрос mysqli');
        $commits = array_filter($rows, static fn (array $r): bool => strtoupper(trim($r['template'])) === 'COMMIT');
        checkSqlProfile(count($commits) === 1, 'Не учтён COMMIT');
        $bad = $after;
        $bad['uptime'] = -1;
        try {
            SqlProfile::delta($before, $bad);
            throw new LogicException('Перезапуск ошибочно принят');
        } catch (RuntimeException) {
            // Ожидаемый отказ.
        }
        $bad = $after;
        $bad['overflow'] = (string) ((int) $after['overflow'] + 1);
        checkSqlProfile(!SqlProfile::delta($before, $bad)['valid'], 'Переполнение скрыто');
        // Два независимых подключения: первый удерживает строку, второй
        // получает реальный lock timeout после собственной частичной записи.
        $locker = new \Core\PrefixPDO($dsn, $config['username'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $db = \Core\DatabaseManager::forConnection($pdo);
        $pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
        $locker->beginTransaction();
        $locker->exec("UPDATE notes SET content='locked' WHERE id=1");
        $attempts = 0;
        try {
            $db->retryRolledBackWrite(function () use ($db, $locker, &$attempts): void {
                ++$attempts;
                $db->beginTransaction();
                try {
                    $db->execute("INSERT INTO notes VALUES (2,'one write')");
                    $db->execute("UPDATE notes SET content='retried' WHERE id=1");
                    $db->endTransaction();
                } catch (Throwable $error) {
                    $db->endTransaction(false);
                    if ($locker->inTransaction()) {
                        $locker->rollBack();
                    }
                    throw $error;
                }
            });
            checkSqlProfile($attempts === 2, 'Ожидался один повтор после реальной блокировки');
            checkSqlProfile((int) $db->fetchValue('SELECT COUNT(*) FROM notes WHERE id=2') === 1,
                'Частичная запись не откатилась или была продублирована');
            $attempts = 0;
            try {
                $db->retryRolledBackWrite(function () use ($db, &$attempts): void {
                    ++$attempts;
                    $db->beginTransaction();
                    try {
                        $db->execute("INSERT INTO notes VALUES (2,'duplicate')");
                        $db->endTransaction();
                    } catch (Throwable $error) {
                        $db->endTransaction(false);
                        throw $error;
                    }
                });
                throw new LogicException('Нарушение уникальности не передано вызывающему коду');
            } catch (PDOException $error) {
                checkSqlProfile($attempts === 1 && (int) ($error->errorInfo[1] ?? 0) === 1062,
                    'Неповторяемая ошибка была повторена');
            }
        } finally {
            if ($locker->inTransaction()) {
                $locker->rollBack();
            }
            $locker = null;
            $db = null;
        }
        $pdo->exec("UPDATE notes SET content='autocommit' WHERE id=1");
        $history = $profile->transactionHistory();
        checkSqlProfile(($history['groups']['explicit']['read_write']['committed']['count'] ?? 0) > 0
            && ($history['groups']['explicit']['read_write']['rolled_back']['count'] ?? 0) > 0
            && ($history['groups']['autocommit']['read_write']['committed']['count'] ?? 0) > 0
            && $history['complete_interval'] === false,
            'Не разделены явные транзакции, откат и автокоммит');
        checkSqlProfile(($history['write_evidence_groups']['explicit']['observed_dml']['committed']['count'] ?? 0) > 0,
            'Не найдена явная завершённая транзакция с фактическим DML');
        $statement = null;
        $mysqli->close();
        $pdo->exec('DROP TABLE notes');
        $pdo = null;
        $profile->waitForQuiet();
    }
} finally {
    foreach ($transactionConsumers as $name => $enabled) {
        $admin->exec('UPDATE performance_schema.setup_consumers SET ENABLED=' . $admin->quote($enabled)
            . ' WHERE NAME=' . $admin->quote($name));
    }
    $admin->exec('UPDATE performance_schema.setup_instruments SET ENABLED=' . $admin->quote($transactionInstrument['ENABLED'])
        . ',TIMED=' . $admin->quote($transactionInstrument['TIMED']) . " WHERE NAME='transaction'");
    $admin->exec('SET GLOBAL general_log=OFF');
    $admin->exec('SET GLOBAL slow_query_log=OFF');
    $admin->exec('SET GLOBAL log_output=' . $admin->quote($settings['log_output']));
    $admin->exec('SET GLOBAL long_query_time=' . (float) $settings['long_query_time']);
    $admin->exec('SET GLOBAL min_examined_row_limit=' . (int) $settings['min_examined_row_limit']);
    $admin->exec('SET GLOBAL log_slow_admin_statements=' . ($settings['log_slow_admin_statements'] === 'ON' ? 'ON' : 'OFF'));
    // Уничтожаем сырые синтетические строки только на одноразовом CI.
    $admin->exec('TRUNCATE TABLE mysql.slow_log');
    $admin->exec('TRUNCATE TABLE mysql.general_log');
}
echo "SQL-профиль MySQL 8.4: дельты, медленные запросы, DBPREFIX, изоляция и отсутствие параметров проверены.\n";
