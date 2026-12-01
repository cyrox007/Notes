<?php

declare(strict_types=1);

/**
 * Единый анализ накопительных SQL-счётчиков MySQL.
 * Не читает SQL_TEXT и QUERY_SAMPLE_TEXT. Диагностический режим обрабатывает
 * исходный журнал внутри MySQL, не экспортируя значения. Наблюдатель не
 * выбирает схему приложения и не попадает в её счётчики.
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

    /**
     * Диагностическая выборка завершённых транзакций из кольцевого буфера MySQL.
     * Серверная область (не одна схема), только выделенный синтетический стенд.
     * READ WRITE — режим доступа, а не доказательство фактической записи.
     */
    public function transactionHistory(): array
    {
        $capacity = (int) $this->pdo->query(
            'SELECT @@global.performance_schema_events_transactions_history_long_size'
        )->fetchColumn();
        $consumers = $this->pdo->query(
            "SELECT NAME, ENABLED FROM performance_schema.setup_consumers
             WHERE NAME IN ('global_instrumentation','thread_instrumentation',
                            'events_transactions_current','events_transactions_history_long',
                            'events_statements_current','events_statements_history_long')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['global_instrumentation', 'thread_instrumentation',
                  'events_transactions_current', 'events_transactions_history_long',
                  'events_statements_current', 'events_statements_history_long'] as $name) {
            if (($consumers[$name] ?? null) !== 'YES') {
                throw new RuntimeException('Отключён источник статистики транзакций: ' . $name);
            }
        }
        $instrument = $this->pdo->query(
            "SELECT COUNT(*) FROM performance_schema.setup_instruments
             WHERE NAME='transaction' AND ENABLED='YES' AND TIMED='YES'"
        )->fetchColumn();
        if ((int) $instrument !== 1 || $capacity < 1 || $capacity > 100000) {
            throw new RuntimeException('Требуется инструмент transaction с таймером и буфер 1..100000');
        }
        // Признак фактической изменяющей команды: успешный DML с
        // ROWS_AFFECTED > 0, вложенный в наблюдаемую транзакцию.
        // Отсутствие такой строки не доказывает отсутствие записей:
        // история statements может быть вытеснена или инструмент отключён.
        $statementCapacity = (int) $this->pdo->query(
            'SELECT @@global.performance_schema_events_statements_history_long_size'
        )->fetchColumn();
        if ($statementCapacity < 1 || $statementCapacity > 100000) {
            throw new RuntimeException('Требуется буфер истории операторов 1..100000');
        }
        $writes = [];
        $writeRows = $this->pdo->query(
            "SELECT DISTINCT THREAD_ID, NESTING_EVENT_ID, EVENT_NAME
             FROM performance_schema.events_statements_history_long
             WHERE NESTING_EVENT_TYPE='TRANSACTION' AND ROWS_AFFECTED>0
               AND COALESCE(MYSQL_ERRNO,0)=0
               AND EVENT_NAME IN ('statement/sql/insert','statement/sql/insert_select',
                                  'statement/sql/update','statement/sql/update_multi',
                                  'statement/sql/delete','statement/sql/delete_multi',
                                  'statement/sql/replace','statement/sql/replace_select','statement/com/Execute')"
        );
        while ($row = $writeRows->fetch()) {
            $key = $row['THREAD_ID'] . ':' . $row['NESTING_EVENT_ID'];
            if ($row['EVENT_NAME'] === 'statement/com/Execute') {
                $writes[$key] ??= 'observed_native_rows_affected';
            } else {
                $writes[$key] = 'observed_dml';
            }
        }
        $writeRows->closeCursor();
        $stmt = $this->pdo->query(
            'SELECT THREAD_ID, EVENT_ID, AUTOCOMMIT, ACCESS_MODE, STATE, TIMER_WAIT,
                    THREAD_ID = PS_CURRENT_THREAD_ID() AS observer
             FROM performance_schema.events_transactions_history_long'
        );
        $groups = [];
        $writeGroups = [];
        $seen = 0;
        $untimed = 0;
        while ($row = $stmt->fetch()) {
            ++$seen;
            if ((int) $row['observer'] === 1) {
                continue;
            }
            if ($row['TIMER_WAIT'] === null) {
                ++$untimed;
                continue;
            }
            $mode = $row['AUTOCOMMIT'] === 'YES' ? 'autocommit' : 'explicit';
            $access = $row['ACCESS_MODE'] === 'READ ONLY' ? 'read_only' : 'read_write';
            $state = $row['STATE'] === 'COMMITTED' ? 'committed' : 'rolled_back';
            $milliseconds = (float) $row['TIMER_WAIT'] / 1e9;
            $groups[$mode][$access][$state][] = $milliseconds;
            $evidence = $writes[$row['THREAD_ID'] . ':' . $row['EVENT_ID']] ?? 'unknown';
            $writeGroups[$mode][$evidence][$state][] = $milliseconds;
        }
        $result = [];
        foreach ($groups as $mode => $accesses) {
            foreach ($accesses as $access => $states) {
                foreach ($states as $state => $times) {
                    $result[$mode][$access][$state] = self::durationSummary($times);
                }
            }
        }
        $writeResult = [];
        foreach ($writeGroups as $mode => $evidences) {
            foreach ($evidences as $evidence => $states) {
                foreach ($states as $state => $times) {
                    $writeResult[$mode][$evidence][$state] = self::durationSummary($times);
                }
            }
        }
        return [
            'schema' => 1, 'source' => 'performance_schema.events_transactions_history_long',
            'scope' => 'isolated_server', 'captured_at' => gmdate(DATE_ATOM),
            'capacity' => $capacity, 'buffer_rows' => $seen, 'buffer_full' => $seen >= $capacity,
            'untimed_rows' => $untimed, 'complete_interval' => false, 'groups' => $result,
            'statement_capacity' => $statementCapacity, 'write_evidence_groups' => $writeResult,
        ];
    }

    private static function durationSummary(array $times): array
    {
        sort($times, SORT_NUMERIC);
        $count = count($times);
        $percentile = static fn (float $p): float => round($times[(int) ceil($count * $p) - 1], 6);
        return [
            'count' => $count, 'sum_ms' => round(array_sum($times), 6),
            'p50_ms' => $percentile(0.50), 'p95_ms' => $percentile(0.95),
            'p99_ms' => $percentile(0.99), 'max_ms' => round($times[$count - 1], 6),
        ];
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
             ('general_log','slow_query_log','log_output','long_query_time','min_examined_row_limit','log_slow_admin_statements')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $settings = array_change_key_case($settings, CASE_LOWER);
        ksort($settings);
        if (($settings['general_log'] ?? '') !== 'ON'
            || ($settings['slow_query_log'] ?? '') !== 'ON'
            || ($settings['log_output'] ?? '') !== 'TABLE'
            || (float) ($settings['long_query_time'] ?? -1) !== 0.0
            || (int) ($settings['min_examined_row_limit'] ?? -1) !== 0
            || ($settings['log_slow_admin_statements'] ?? '') !== 'ON') {
            throw new RuntimeException('Slow Log не настроен для отдельного диагностического испытания');
        }
        return $settings;
    }

    /** Проверяем режим и формат таблицы журнала; его включение — операция стенда. */
    private function generalLogGuard(): void
    {
        if (getenv('PERF_SQL_LOG_DISPOSABLE') !== '1') {
            throw new RuntimeException('General Log разрешён только на одноразовой БД');
        }
        if (strtoupper((string) $this->pdo->query('SELECT @@global.log_output')->fetchColumn()) !== 'TABLE') {
            throw new RuntimeException('Для диагностики необходим General Log в формате TABLE');
        }
    }

    /**
     * Общий источник частоты. Наблюдатель не выбирает схему приложения.
     * Raw hash нужен только для внутреннего сопоставления двух журналов;
     * он, исходные SQL, thread_id и user_host никогда не входят в отчёт.
     */
    private function generalCommands(string $since, string $until): array
    {
        $this->generalLogGuard();
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D', $since) !== 1
            || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D', $until) !== 1
            || $since > $until) {
            throw new RuntimeException('Некорректные границы диагностического журнала');
        }
        // Парсеру MySQL нужна схема по умолчанию для неквалифицированных имён
        // таблиц, хотя разбираемый SQL не исполняется. Выбираем системную схему,
        // а не БД приложения: наблюдатель остаётся вне её статистики.
        $this->pdo->exec('USE mysql');
        // Сначала материализуем только команды выбранной БД. Иначе оптимизатор
        // может вычислить STATEMENT_DIGEST для служебных записей наблюдателя.
        $stmt = $this->pdo->prepare(
            "SELECT thread_id, SHA2(argument,256) AS raw_hash, command_type,
                    MIN(event_time) AS event_time, COUNT(*) AS executions
             FROM mysql.general_log
             WHERE event_time >= ? AND event_time < ?
               AND command_type IN ('Query','Execute','Prepare')
               AND thread_id IN (
                   SELECT DISTINCT thread_id FROM mysql.general_log
                   WHERE command_type = 'Connect'
                     AND LOCATE(CONCAT(' on ', ?, ' using '), CONVERT(argument USING utf8mb4)) > 0
               )
             GROUP BY thread_id, raw_hash, command_type"
        );
        $stmt->execute([$since, $until, $this->schema]);
        $rows = $stmt->fetchAll();
        $stmt->closeCursor();
        $parse = $this->pdo->prepare(
            'SELECT STATEMENT_DIGEST(CONVERT(argument USING utf8mb4)) AS digest,
                    STATEMENT_DIGEST_TEXT(CONVERT(argument USING utf8mb4)) AS template
             FROM mysql.general_log WHERE thread_id = ? AND event_time = ?
               AND command_type = ? AND SHA2(argument,256) = ? LIMIT 1'
        );
        foreach ($rows as &$row) {
            if ($row['command_type'] === 'Prepare') {
                continue;
            }
            try {
                $parse->execute([$row['thread_id'], $row['event_time'], $row['command_type'], $row['raw_hash']]);
                $normalized = $parse->fetch();
                if ($normalized === false) {
                    throw new RuntimeException('Запись диагностического журнала исчезла');
                }
                $row += $normalized;
            } catch (PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) !== 3677) {
                    throw $error;
                }
                // Не подменяем неизвестный шаблон выдуманным SQL и не раскрываем
                // исходные значения. Число исполнений всё равно сохраняется.
                $row['digest'] = null;
                $row['template'] = null;
            } finally {
                $parse->closeCursor();
            }
        }
        unset($row);
        return $rows;
    }

    /** Совместимый источник счётчиков для отдельных сценариев Files и «Дефектов». */
    public function generalCounts(string $since): array
    {
        $until = (string) $this->pdo->query('SELECT CAST(NOW(6) AS CHAR)')->fetchColumn();
        $rows = $this->loggedRows($this->generalCommands($since, $until));
        return $this->logReport($rows, 'mysql.general_log');
    }

    /**
     * Сопоставление по соединению и точному внутреннему отпечатку исходного SQL.
     * Slow Log может содержать подготовку и выполнение одного выражения.
     * General Log различает Prepare, Execute и Query; поэтому частоту берём
     * только из него, а время — из однозначно соответствующих записей Slow Log.
     */
    public function slowInterval(array $before, array $after): array
    {
        $delta = self::delta($before, $after);
        $settings = $this->slowLogSettings();
        if (($before['slow_log_settings'] ?? null) !== $settings
            || ($after['slow_log_settings'] ?? null) !== $settings
            || $before['database'] !== hash('sha256', $this->schema)
            || $after['mysql_time'] < $before['mysql_time']) {
            throw new RuntimeException('Настройки или время журналов изменились между снимками');
        }

        $query = $this->pdo->prepare(
            'SELECT thread_id, SHA2(sql_text,256) AS raw_hash, COUNT(*) AS executions,
                    SUM(TIME_TO_SEC(query_time))*1000 AS total_ms,
                    MAX(TIME_TO_SEC(query_time))*1000 AS max_ms,
                    SUM(TIME_TO_SEC(lock_time))*1000 AS lock_ms,
                    SUM(rows_examined) AS rows_examined, SUM(rows_sent) AS rows_sent
             FROM mysql.slow_log
             WHERE db = ? AND start_time >= ? AND start_time < ?
             GROUP BY thread_id, raw_hash'
        );
        $query->execute([$this->schema, $before['mysql_time'], $after['mysql_time']]);
        $timings = [];
        while ($row = $query->fetch()) {
            $timings[$row['thread_id'] . ':' . $row['raw_hash']] = $row;
        }
        $query->closeCursor();
        $rows = $this->loggedRows(
            $this->generalCommands($before['mysql_time'], $after['mysql_time']), $timings
        );
        $report = $this->logReport($rows, 'mysql.general_log + mysql.slow_log');
        $report['native_execute_global'] = $delta['native_execute_global'];
        $report['native_count_matches'] = (string) $report['native_executions'] === $delta['native_execute_global'];
        $report['valid'] = $report['valid'] && $report['native_count_matches'];
        return $report;
    }

    /**
     * Сводим источники только один раз. Не включаем Prepare в частоту.
     * При неоднозначном сопоставлении сохраняем частоту, но не выдумываем время.
     */
    private function loggedRows(array $commands, array $timings = []): array
    {
        $groups = [];
        foreach ($commands as $command) {
            $key = $command['thread_id'] . ':' . $command['raw_hash'];
            $groups[$key][] = $command;
        }
        $rows = [];
        foreach ($groups as $key => $group) {
            $count = 0;
            $native = 0;
            $prepare = 0;
            $digest = null;
            $template = null;
            foreach ($group as $command) {
                if ($command['command_type'] === 'Prepare') {
                    $prepare += (int) $command['executions'];
                    continue;
                }
                $count += (int) $command['executions'];
                if ($command['command_type'] === 'Execute') {
                    $native += (int) $command['executions'];
                }
                $digest = (string) $command['digest'];
                $template = (string) $command['template'];
            }
            if ($count === 0) {
                continue;
            }
            if (preg_match('/^[a-f0-9]{64}$/iD', (string) $digest) !== 1) {
                $digest = 'unclassified';
                $template = 'Не разобрано SQL-парсером MySQL';
            }
            $rows[$digest] ??= [
                'digest' => $digest, 'template' => $template,
                'executions' => 0, 'native_executions' => 0, 'timed_executions' => 0,
                'total_ms' => 0.0, 'max_ms' => null, 'lock_ms' => 0.0,
                'rows_examined' => 0, 'rows_sent' => 0,
            ];
            $row = &$rows[$digest];
            $row['executions'] += $count;
            $row['native_executions'] += $native;
            $timing = $timings[$key] ?? null;
            if ($prepare === 0 && $timing !== null && (int) $timing['executions'] === $count) {
                $row['timed_executions'] += $count;
                foreach (['total_ms','lock_ms'] as $field) {
                    $row[$field] += (float) $timing[$field];
                }
                foreach (['rows_examined','rows_sent'] as $field) {
                    $row[$field] += (int) $timing[$field];
                }
                $row['max_ms'] = max($row['max_ms'] ?? 0, (float) $timing['max_ms']);
            }
            unset($row);
        }
        foreach ($rows as &$row) {
            $row['mean_ms'] = $row['timed_executions'] > 0
                ? round($row['total_ms'] / $row['timed_executions'], 6) : null;
            foreach (['total_ms','lock_ms','max_ms','rows_examined','rows_sent'] as $field) {
                $row[$field] = $row['timed_executions'] === 0 ? null : $row[$field];
            }
        }
        unset($row);
        return array_values($rows);
    }

    private function logReport(array $rows, string $source): array
    {
        $executions = array_sum(array_column($rows, 'executions'));
        $timed = array_sum(array_column($rows, 'timed_executions'));
        return [
            'schema' => 1, 'source' => $source,
            'scope' => 'соединения с выбранной схемой на одноразовом MySQL',
            'coverage' => 'частота Query/Execute без Prepare; время только при однозначном сопоставлении',
            'valid' => !in_array('unclassified', array_column($rows, 'digest'), true),
            'unclassified_executions' => array_sum(array_column(array_filter($rows,
                static fn (array $row): bool => $row['digest'] === 'unclassified'), 'executions')),
            'executions' => $executions,
            'native_executions' => array_sum(array_column($rows, 'native_executions')),
            'timed_executions' => $timed,
            'untimed_executions' => $executions - $timed,
            'total_ms' => $timed > 0 ? round(array_sum(array_column($rows, 'total_ms')), 6) : null,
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
            $sorted = array_values(array_filter($rows, static fn (array $row): bool => $row[$key] !== null));
            usort($sorted, static fn (array $a, array $b): int => ($b[$key] <=> $a[$key]) ?: strcmp($a['digest'], $b['digest']));
            $rankings[$key] = array_slice($sorted, 0, 20);
        }
        return $rankings;
    }
}
