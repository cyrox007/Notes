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
        $pdo = new PDO('mysql:host=' . $config['hostname'] . ';port=' . $config['port'] . ';charset=utf8mb4',
            $config['username'], $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => true,
                PDO::ATTR_TIMEOUT => 5,
            ]);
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

    public function snapshot(): array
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
            "SELECT VARIABLE_NAME, VARIABLE_VALUE FROM performance_schema.global_status
             WHERE VARIABLE_NAME IN ('Uptime','Performance_schema_digest_lost','Com_stmt_execute')"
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
        return [
            'schema' => 1,
            'captured_at' => microtime(true),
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
        $rankings = [];
        foreach (['executions','mean_ms','total_ms','rows_examined','lock_ms','errors'] as $key) {
            $sorted = $rows;
            usort($sorted, static fn (array $a, array $b): int => ($b[$key] <=> $a[$key]) ?: strcmp($a['digest'], $b['digest']));
            $rankings[$key] = array_slice($sorted, 0, 20);
        }
        return [
            'schema' => 1, 'source' => 'performance_schema.events_statements_summary_by_digest',
            'scope' => 'выбранная схема БД; не разделяет установки по DBPREFIX',
            'coverage' => 'только видимые SQL-отпечатки; команды без схемы и неинструментированные операции не атрибутированы',
            'valid' => $lost === '0' && $overflow === '0',
            'interval_seconds' => round($elapsed, 3),
            'digest_lost_global' => $lost, 'overflow_global' => $overflow,
            'native_execute_global' => $native,
            'instrumentation' => $after['instruments'],
            'executions' => array_sum(array_column($rows, 'executions')),
            'total_ms' => round(array_sum(array_column($rows, 'total_ms')), 6),
            'unique_digests' => count($rows),
            'rankings' => $rankings, 'digests' => $rows,
        ];
    }
}
