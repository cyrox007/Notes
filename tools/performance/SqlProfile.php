<?php

declare(strict_types=1);

/**
 * Единый анализ накопительных SQL-счётчиков MySQL.
 * Не читает SQL_TEXT, QUERY_SAMPLE_TEXT, параметры или общий журнал.
 * Используется только на выделенном стенде; соединение наблюдателя без USE.
 */
final class SqlProfile
{
    private const COUNTERS = [
        'COUNT_STAR', 'SUM_TIMER_WAIT', 'SUM_LOCK_TIME', 'SUM_ROWS_EXAMINED',
        'SUM_ROWS_SENT', 'SUM_ERRORS', 'SUM_NO_INDEX_USED',
    ];

    public function __construct(private PDO $pdo, private string $schema)
    {
        if ($schema === '') {
            throw new InvalidArgumentException('Не задана схема стенда');
        }
    }

    public static function connect(): self
    {
        if (getenv('PERF_FIXTURE_CONFIRM') !== 'WORKSPACE_PERFORMANCE_ONLY'
            || getenv('PERF_ISOLATED_STAND') !== '1' || !getenv('DBNAME')) {
            throw new RuntimeException('SQL-профиль разрешён только на отдельном синтетическом стенде');
        }
        $config = \Core\Config::$db_connection;
        // Обращение к классу Config загружает штатную конфигурацию окружения.
        if (($config['driver'] ?? '') !== 'mysql') {
            throw new RuntimeException('SQL-профиль требует MySQL 8.4');
        }
        // При необходимости отдельный наблюдатель с правами только на чтение.
        $observer = getenv('PERF_SQL_DBUSER');
        $observerPassword = getenv('PERF_SQL_DBPASS');
        if (($observer === false) !== ($observerPassword === false) || $observer === '') {
            throw new RuntimeException('Для наблюдателя задайте PERF_SQL_DBUSER и PERF_SQL_DBPASS вместе');
        }
        $pdo = new PDO('mysql:host=' . $config['hostname'] . ';port=' . $config['port'] . ';charset=utf8mb4',
            $observer === false ? $config['username'] : $observer,
            $observerPassword === false ? $config['password'] : $observerPassword, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => true,
                PDO::ATTR_TIMEOUT => 5,
            ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return new self($pdo, $config['database']);
    }

    /** Проверяем отсутствие подключений приложения, включая работу после HTTP-ответа. */
    public function waitForQuiet(int $timeoutSeconds = 10): void
    {
        $deadline = hrtime(true) + $timeoutSeconds * 1_000_000_000;
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM performance_schema.threads
             WHERE TYPE = 'FOREGROUND' AND PROCESSLIST_DB = ? AND PROCESSLIST_ID <> CONNECTION_ID()"
        );
        $quiet = 0;
        do {
            $stmt->execute([$this->schema]);
            $active = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
            $quiet = $active === 0 ? $quiet + 1 : 0;
            if ($quiet >= 3) {
                return;
            }
            usleep(150_000);
        } while (hrtime(true) < $deadline);
        throw new RuntimeException('Маршрут не изолирован: остались подключения приложения');
    }

    public function snapshot(bool $slowLog = false): array
    {
        $server = $this->pdo->query(
            'SELECT @@global.performance_schema AS enabled, @@global.server_uuid AS server_id,
                    @@global.performance_schema_digests_size AS digest_capacity'
        )->fetch();
        if ((int) $server['enabled'] !== 1 || (int) $server['digest_capacity'] <= 0) {
            throw new RuntimeException('Performance Schema или накопление SQL-отпечатков отключено');
        }
        $consumers = $this->pdo->query(
            "SELECT NAME, ENABLED FROM performance_schema.setup_consumers
             WHERE NAME IN ('global_instrumentation','thread_instrumentation','statements_digest')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['global_instrumentation','thread_instrumentation','statements_digest'] as $name) {
            if (($consumers[$name] ?? null) !== 'YES') {
                throw new RuntimeException('Отключён обязательный источник статистики SQL: ' . $name);
            }
        }
        $status = $this->pdo->query(
            "SHOW GLOBAL STATUS WHERE Variable_name IN ('Uptime','Performance_schema_digest_lost','Com_stmt_execute')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $status = array_change_key_case($status, CASE_LOWER);
        foreach (['uptime','performance_schema_digest_lost','com_stmt_execute'] as $name) {
            if (!isset($status[$name]) || !ctype_digit((string) $status[$name])) {
                throw new RuntimeException('Не получен обязательный счётчик SQL: ' . $name);
            }
        }
        $stmt = $this->pdo->prepare(
            'SELECT DIGEST, DIGEST_TEXT, FIRST_SEEN, ' . implode(', ', self::COUNTERS)
            . ' FROM performance_schema.events_statements_summary_by_digest'
            . ' WHERE SCHEMA_NAME = ? AND DIGEST IS NOT NULL AND COUNT_STAR > 0'
        );
        $stmt->execute([$this->schema]);
        $rows = [];
        while ($row = $stmt->fetch()) {
            $digest = (string) $row['DIGEST'];
            if (preg_match('/^[a-f0-9]{64}$/iD', $digest) !== 1) {
                throw new RuntimeException('Некорректный SQL-отпечаток');
            }
            $rows[$digest] = $row;
        }
        $stmt->closeCursor();
        // Строка без отпечатка является общей для сервера: её нельзя
        // приписывать конкретному маршруту или схеме.
        $overflow = $this->pdo->query(
            'SELECT COALESCE(SUM(COUNT_STAR),0) FROM performance_schema.events_statements_summary_by_digest WHERE DIGEST IS NULL'
        )->fetchColumn();
        $instruments = $this->pdo->query(
            "SELECT COUNT(*) AS total,
             SUM(ENABLED = 'YES' AND TIMED = 'YES') AS timed
             FROM performance_schema.setup_instruments WHERE NAME LIKE 'statement/%'"
        )->fetch();
        $logSettings = $slowLog ? $this->slowLogSettings() : null;
        $mysqlTime = (string) $this->pdo->query('SELECT CAST(NOW(6) AS CHAR)')->fetchColumn();
        return [
            'schema' => 1,
            'captured_at' => microtime(true),
            'mysql_time' => $mysqlTime,
            'slow_log_settings' => $logSettings,
            'server' => hash('sha256', (string) $server['server_id']),
            'database' => hash('sha256', $this->schema),
            'uptime' => (int) $status['uptime'],
            'digest_capacity' => (int) $server['digest_capacity'],
            'digest_lost' => (string) $status['performance_schema_digest_lost'],
            'overflow' => (string) $overflow,
            'native_execute_global' => (string) $status['com_stmt_execute'],
            'instruments' => array_map('intval', $instruments),
            'digests' => $rows,
        ];
    }

    /** Точное вычитание без зависимости от bcmath и переполнения PHP int. */
    private static function subtract(string $after, string $before): string
    {
        if (!ctype_digit($after) || !ctype_digit($before)) {
            throw new RuntimeException('Некорректный накопительный счётчик SQL');
        }
        $after = ltrim($after, '0') ?: '0';
        $before = ltrim($before, '0') ?: '0';
        if (strlen($after) < strlen($before)
            || (strlen($after) === strlen($before) && strcmp($after, $before) < 0)) {
            throw new RuntimeException('Обнаружен сброс накопительного счётчика SQL');
        }
        $result = '';
        $borrow = 0;
        for ($i = strlen($after) - 1, $j = strlen($before) - 1; $i >= 0; --$i, --$j) {
            $digit = (int) $after[$i] - ($j >= 0 ? (int) $before[$j] : 0) - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            $result = (string) ($digit + 10 * $borrow) . $result;
        }
        return ltrim($result, '0') ?: '0';
    }

    public static function delta(array $before, array $after): array
    {
        $elapsed = (float) $after['captured_at'] - (float) $before['captured_at'];
        if ($before['schema'] !== 1 || $after['schema'] !== 1
            || $before['server'] !== $after['server'] || $before['database'] !== $after['database']
            || $before['digest_capacity'] !== $after['digest_capacity']
            || $before['instruments'] !== $after['instruments']
            || $elapsed < 0 || $after['uptime'] < $before['uptime']
            || abs(($after['uptime'] - $before['uptime']) - $elapsed) > 3) {
            throw new RuntimeException('Снимки SQL относятся к разным или перезапущенным окружениям');
        }
        $lost = self::subtract($after['digest_lost'], $before['digest_lost']);
        $overflow = self::subtract($after['overflow'], $before['overflow']);
        $native = self::subtract($after['native_execute_global'], $before['native_execute_global']);
        $rows = [];
        foreach ($before['digests'] as $digest => $old) {
            if (!isset($after['digests'][$digest])
                || $after['digests'][$digest]['FIRST_SEEN'] !== $old['FIRST_SEEN']) {
                throw new RuntimeException('SQL-отпечаток исчез или был сброшен между снимками');
            }
        }
        foreach ($after['digests'] as $digest => $row) {
            $old = $before['digests'][$digest] ?? [];
            $diff = [];
            foreach (self::COUNTERS as $key) {
                $diff[$key] = self::subtract((string) $row[$key], (string) ($old[$key] ?? '0'));
            }
            if ($diff['COUNT_STAR'] === '0') {
                continue;
            }
            $count = (float) $diff['COUNT_STAR'];
            $total = (float) $diff['SUM_TIMER_WAIT'] / 1e9;
            $rows[] = [
                'digest' => $digest, 'template' => $row['DIGEST_TEXT'],
                'executions' => (int) $count,
                'total_ms' => round($total, 6),
                'mean_ms' => round($total / $count, 6),
                'lock_ms' => round((float) $diff['SUM_LOCK_TIME'] / 1e9, 6),
                'rows_examined' => (int) $diff['SUM_ROWS_EXAMINED'],
                'rows_sent' => (int) $diff['SUM_ROWS_SENT'],
                'errors' => (int) $diff['SUM_ERRORS'],
                'no_index_used' => (int) $diff['SUM_NO_INDEX_USED'],
            ];
        }
        // Нельзя вычитать накопительные AVG/MAX/QUANTILE. Здесь рейтинг
        // медленных по среднему времени именно данного интервала.
        $rankings = self::rankings($rows);
        return [
            'schema' => 1, 'source' => 'performance_schema.events_statements_summary_by_digest',
            'scope' => 'выбранная схема БД; не разделяет установки по DBPREFIX',
            'coverage' => 'только видимые SQL-отпечатки; команды без схемы и неинструментированные операции не атрибутированы',
            'valid' => $lost === '0' && $overflow === '0',
            'interval_seconds' => round($elapsed, 3),
            'digest_lost_global' => $lost, 'overflow_global' => $overflow,
            'native_execute_global' => $native,
            'prepared_template_coverage' => $native === '0' ? 'нет native Execute в интервале' : 'не подтверждено; требуется диагностический журнал',
            'instrumentation' => $after['instruments'],
            'executions' => array_sum(array_column($rows, 'executions')),
            'total_ms' => round(array_sum(array_column($rows, 'total_ms')), 6),
            'unique_digests' => count($rows),
            'rankings' => $rankings, 'digests' => $rows,
        ];
    }

    /**
     * Дополнительный диагностический источник для native prepared statements.
     * Не меняет глобальных настроек сервера и не читает исходный текст SQL в PHP.
     * В журнале MySQL временно остаются исходные синтетические значения:
     * разрешено только на одноразовом сервере с явным подтверждением.
     */
    private function slowLogSettings(): array
    {
        if (getenv('PERF_SQL_LOG_DISPOSABLE') !== '1') {
            throw new RuntimeException('Slow Log разрешён только на одноразовой БД: PERF_SQL_LOG_DISPOSABLE=1');
        }
        $settings = $this->pdo->query(
            "SHOW GLOBAL VARIABLES WHERE Variable_name IN
             ('slow_query_log','log_output','long_query_time','min_examined_row_limit','log_slow_admin_statements')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $settings = array_change_key_case($settings, CASE_LOWER);
        ksort($settings);
        if (($settings['slow_query_log'] ?? '') !== 'ON'
            || ($settings['log_output'] ?? '') !== 'TABLE'
            || (float) ($settings['long_query_time'] ?? -1) !== 0.0
            || (int) ($settings['min_examined_row_limit'] ?? -1) !== 0
            || ($settings['log_slow_admin_statements'] ?? '') !== 'ON') {
            throw new RuntimeException('Slow Log не настроен для отдельного диагностического испытания');
        }
        return $settings;
    }

    /** Отдельный отчёт по журналу: не складывается со счётчиками Performance Schema. */
    public function slowInterval(array $before, array $after): array
    {
        // Проверяем ту же целостность интервала перед чтением журнала.
        self::delta($before, $after);
        $settings = $this->slowLogSettings();
        if (($before['slow_log_settings'] ?? null) !== $settings
            || ($after['slow_log_settings'] ?? null) !== $settings
            || $before['database'] !== hash('sha256', $this->schema)
            || $after['mysql_time'] < $before['mysql_time']) {
            throw new RuntimeException('Настройки или время Slow Log изменились между снимками');
        }

        // Не читаем sql_text или user_host в PHP: нормализацию выполняет
        // SQL-парсер MySQL. Отдельно учитываем служебные записи протокола.
        $where = ' WHERE db = ? AND start_time >= ? AND start_time < ?';
        $params = [$this->schema, $before['mysql_time'], $after['mysql_time']];
        $text = 'TRIM(CONVERT(sql_text USING utf8mb4))';
        // В TABLE (в отличие от FILE) имя команды протокола может
        // находиться в sql_text без префикса "administrator command:".
        $admin = '(' . $text . " LIKE 'administrator command:%' OR " . $text
            . " LIKE '# administrator command:%' OR " . $text
            . " IN ('Sleep','Quit','Init DB','Query','Field List','Create DB','Drop DB','Refresh',"
            . "'Shutdown','Statistics','Processlist','Connect','Kill','Debug','Ping','Time',"
            . "'Delayed insert','Change user','Binlog Dump','Table Dump','Connect Out','Register Slave',"
            . "'Prepare','Execute','Long Data','Close stmt','Reset stmt','Set option','Fetch','Daemon','Error','Reset Connection'))";
        $count = $this->pdo->prepare(
            'SELECT COUNT(*) AS all_rows, COALESCE(SUM(' . $admin . '),0) AS protocol_rows'
            . ' FROM mysql.slow_log' . $where
        );
        $count->execute($params);
        $counts = $count->fetch();
        $count->closeCursor();

        $query = $this->pdo->prepare(
            'SELECT STATEMENT_DIGEST(CONVERT(sql_text USING utf8mb4)) AS digest,
                    STATEMENT_DIGEST_TEXT(CONVERT(sql_text USING utf8mb4)) AS template,
                    COUNT(*) AS executions, SUM(TIME_TO_SEC(query_time))*1000 AS total_ms,
                    AVG(TIME_TO_SEC(query_time))*1000 AS mean_ms,
                    MAX(TIME_TO_SEC(query_time))*1000 AS max_ms,
                    SUM(TIME_TO_SEC(lock_time))*1000 AS lock_ms,
                    SUM(rows_examined) AS rows_examined, SUM(rows_sent) AS rows_sent
             FROM mysql.slow_log' . $where . ' AND NOT (' . $admin . ')
             GROUP BY digest, template'
        );
        $query->execute($params);
        $rows = [];
        while ($row = $query->fetch()) {
            if (preg_match('/^[a-f0-9]{64}$/iD', (string) $row['digest']) !== 1) {
                throw new RuntimeException('Журнал содержит SQL без нормализованного отпечатка');
            }
            foreach (['executions','rows_examined','rows_sent'] as $key) {
                $row[$key] = (int) $row[$key];
            }
            foreach (['total_ms','mean_ms','max_ms','lock_ms'] as $key) {
                $row[$key] = round((float) $row[$key], 6);
            }
            $rows[] = $row;
        }
        $query->closeCursor();
        $executions = array_sum(array_column($rows, 'executions'));
        return [
            'schema' => 1, 'source' => 'mysql.slow_log',
            'scope' => 'выбранная схема, завершённые SQL в отдельном диагностическом интервале',
            'coverage' => 'записи Slow Log; служебные записи протокола отдельно, не все команды обязаны журналироваться',
            'valid' => $executions + (int) $counts['protocol_rows'] === (int) $counts['all_rows'],
            'executions' => $executions, 'protocol_rows' => (int) $counts['protocol_rows'],
            'total_ms' => round(array_sum(array_column($rows, 'total_ms')), 6),
            'unique_digests' => count($rows),
            'rankings' => self::rankings($rows), 'digests' => $rows,
        ];
    }

    /** Рейтинги из одного набора строк, без повторного сбора и нормализации. */
    private static function rankings(array $rows): array
    {
        $rankings = [];
        foreach (['executions','mean_ms','total_ms','rows_examined','lock_ms','errors','max_ms'] as $key) {
            if ($rows === [] || !array_key_exists($key, $rows[0])) {
                continue;
            }
            $sorted = $rows;
            usort($sorted, static fn (array $a, array $b): int => ($b[$key] <=> $a[$key]) ?: strcmp($a['digest'], $b['digest']));
            $rankings[$key] = array_slice($sorted, 0, 20);
        }
        return $rankings;
    }
}
