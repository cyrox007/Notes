<?php

declare(strict_types=1);

use Core\DatabaseManager;
use Core\PrefixPDO;

/** Фиксированные диагностические формы SELECT. Не часть рабочего ядра. */
final class QueryPlans
{
    /** Реестр привязан к исходным методам; PHP из исходников не исполняется. */
    public static function catalog(string $root): array
    {
        $catalog = json_decode((string) file_get_contents($root . '/tools/performance/query-cases.json'), true, 64, JSON_THROW_ON_ERROR);
        if (($catalog['schema'] ?? null) !== 1 || count($catalog['cases'] ?? []) > 100) {
            throw new RuntimeException('Некорректный реестр SQL-проб');
        }
        $cases = [];
        $modules = [];
        foreach ($catalog['cases'] as $case) {
            $id = $case['id'];
            if (isset($cases[$id]) || !preg_match('/^[a-z0-9._-]+$/D', $id)
                || !preg_match('~^(?:modules|app|core)/[A-Za-z0-9_/-]+\.php$~D', $case['source'])) {
                throw new RuntimeException('Некорректная запись реестра');
            }
            $source = str_replace("\r\n", "\n", (string) file_get_contents($root . '/' . $case['source']));
            preg_match_all('~^[ \t]*(?:(?:public|protected|private)\s+)?(?:static\s+)?function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(~m',
                $source, $matches, PREG_OFFSET_CAPTURE);
            $methods = [];
            foreach ($matches[1] as $i => [$name]) {
                $start = $matches[0][$i][1];
                $end = $matches[0][$i + 1][1] ?? strlen($source);
                $methods[$name] = substr($source, $start, $end - $start);
            }
            foreach ($case['source_methods'] as $method => $digest) {
                if (!isset($methods[$method]) || hash('fnv1a32', $methods[$method]) !== $digest) {
                    throw new RuntimeException('Изменился исходный SQL-метод: ' . $id . '/' . $method);
                }
            }
            $sql = '';
            $substitutions = $case['substitutions'];
            if ($id === 'core.schema' && ($substitutions['$names'] ?? '') === '__owned_schema_names__') {
                require_once $root . '/core/DatabasePrefix.php';
                require_once $root . '/core/ModuleManifest.php';
                require_once $root . '/core/DatabaseOwnership.php';
                $namespace = new \Core\DatabasePrefix();
                $tables = \Core\DatabaseOwnership::fromPackageRoot($root)->tables();
                $substitutions['$names'] = implode(',', array_map(static fn(string $name): string => "'" . $namespace->name($name) . "'", $tables));
            }
            foreach ($case['expressions'] as $expression) {
                if (!str_contains($methods[$case['method']] ?? '', $expression)) {
                    throw new RuntimeException('SQL-выражение отсутствует в исходном методе: ' . $id);
                }
                $sql .= self::compile($expression, $substitutions);
            }
            // The Auto list uses the Core ORM rather than a SQL literal. The contract test
            // captures the production builder without a connection and compares exact SQL/bindings.
            if (array_key_exists('orm_sql', $case)) {
                if ($id !== 'auto.vehicles.scope' || $case['expressions'] !== []
                    || !is_string($case['orm_sql']) || $case['method'] !== 'listing') {
                    throw new RuntimeException('Неподдерживаемая форма ORM-пробы');
                }
                $sql = $case['orm_sql'];
            }
            self::assertSelect($sql);
            $case['sql'] = $sql;
            $cases[$id] = $case;
            $modules[$case['module']] = true;
        }
        foreach (glob($root . '/modules/*/module.json') as $manifest) {
            if (!isset($modules[basename(dirname($manifest))])) {
                throw new RuntimeException('В реестре нет модуля: ' . basename(dirname($manifest)));
            }
        }
        if (!isset($modules['core'])) {
            throw new RuntimeException('В реестре отсутствуют общие службы');
        }
        return $cases;
    }

    /** Разрешены только литералы и конкатенация после фиксированных подстановок. */
    private static function compile(string $expression, array $substitutions): string
    {
        $replace = [];
        foreach ($substitutions as $key => $value) {
            if (!is_string($value) && !is_int($value)) {
                throw new RuntimeException('Недопустимый тип подстановки SQL');
            }
            $replace[$key] = var_export((string) $value, true);
        }
        $tokens = token_get_all('<?php ' . strtr($expression, $replace));
        $sql = '';
        $expectLiteral = true;
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_OPEN_TAG, T_WHITESPACE], true)) {
                continue;
            }
            if ($expectLiteral && is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $literal = $token[1];
                $body = substr($literal, 1, -1);
                $sql .= $literal[0] === "'" ? str_replace(["\\\\", "\\'"], ["\\", "'"], $body) : stripcslashes($body);
                $expectLiteral = false;
                continue;
            }
            if (!$expectLiteral && $token === '.') {
                $expectLiteral = true;
                continue;
            }
            throw new RuntimeException('Неподдерживаемая форма исходного SQL-выражения');
        }
        if ($expectLiteral) {
            throw new RuntimeException('Незавершённое SQL-выражение');
        }
        return $sql;
    }

    /** Дополнительный барьер для фиксированного реестра, не универсальный SQL-парсер. */
    public static function assertSelect(string $sql): void
    {
        if (strlen($sql) > 16000 || preg_match('~;|/\*|--|#|@|\\\\~', $sql)) {
            throw new RuntimeException('Запрещённая конструкция в SQL-пробе');
        }
        $grammar = preg_replace("~'(?:''|[^'])*'|\"(?:\"\"|[^\"])*\"~", "''", $sql);
        if (!preg_match('/^\s*SELECT\b/i', $grammar)
            || preg_match('/\bFOR\s+SHARE\b/i', $grammar)
            || preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|CREATE|TRUNCATE|CALL|DO|SET|INTO|OUTFILE|DUMPFILE|LOCK|UNLOCK|GRANT|REVOKE|LOAD|HANDLER|EXECUTE|PREPARE|PROCEDURE)\b/i', $grammar)) {
            throw new RuntimeException('Разрешены только безопасные SELECT');
        }
        preg_match_all('/\b([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $grammar, $functions);
        foreach ($functions[1] as $name) {
            if (!in_array(strtoupper($name), ['COUNT','SUM','COALESCE','FIELD','CONCAT','GROUP_CONCAT','UTC_TIMESTAMP','DATABASE','IN','EXISTS','AND','OR','ON','WHERE','WHEN','THEN','ELSE','SELECT','JOIN','FROM','NOT','BY'], true)) {
                throw new RuntimeException('Неподдерживаемая функция в SQL-пробе: ' . $name);
            }
        }
    }

    private static function connect(): PrefixPDO
    {
        if (getenv('PERF_FIXTURE_CONFIRM') !== 'WORKSPACE_PERFORMANCE_ONLY'
            || getenv('PERF_ISOLATED_STAND') !== '1' || !getenv('DBNAME')) {
            throw new RuntimeException('Не подтверждён изолированный синтетический стенд');
        }
        $config = \Core\Config::$db_connection;
        $observer = getenv('PERF_SQL_DBUSER');
        $password = getenv('PERF_SQL_DBPASS');
        $schema = $config['database'];
        if ($config['driver'] !== 'mysql' || !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $schema)
            || $observer === false || $observer === '' || $observer === $config['username'] || $password === false) {
            throw new RuntimeException('Требуется отдельная учётная запись MySQL только для SELECT');
        }
        $pdo = new PrefixPDO('mysql:host=' . $config['hostname'] . ';port=' . $config['port'] . ';dbname=' . $schema . ';charset=utf8mb4',
            $observer, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
                PDO::ATTR_TIMEOUT => 5,
            ]);
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        if (!preg_match('/^8\.4\./', $version)) {
            throw new RuntimeException('Пробы рассчитаны на MySQL 8.4');
        }
        // Не допускаем глобальных прав, ролей, GRANT OPTION или записи.
        $hasSelect = false;
        foreach ($pdo->query('SHOW GRANTS FOR CURRENT_USER')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
            if (preg_match('/^GRANT USAGE ON \*\.\* TO [^;]+$/D', $grant)
                && !str_contains($grant, 'WITH GRANT OPTION')) {
                continue;
            }
            if (preg_match('/^GRANT SELECT ON ' . preg_quote(chr(96) . $schema . chr(96) . '.*', '/') . ' TO [^;]+$/D', $grant)
                && !str_contains($grant, 'WITH GRANT OPTION')) {
                $hasSelect = true;
                continue;
            }
            throw new RuntimeException('Учётная запись наблюдателя имеет избыточные права');
        }
        if (!$hasSelect) {
            throw new RuntimeException('Наблюдателю требуется SELECT на схему стенда');
        }
        $pdo->exec('SET SESSION max_execution_time = 3000');
        $pdo->exec('SET SESSION lock_wait_timeout = 3');
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 3');
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    private static function fixtureContext(DatabaseManager $db, string $prefix): array
    {
        if (!preg_match('/^perf_[a-z0-9_]{1,24}$/D', $prefix)) {
            throw new InvalidArgumentException('Некорректный префикс тестовых пользователей');
        }
        $users = $db->fetchAll('SELECT id,uid,property FROM users WHERE LEFT(username,:length)=:prefix AND is_active=1 ORDER BY id LIMIT 3',
            ['length' => strlen($prefix), 'prefix' => $prefix]);
        if (count($users) < 3) {
            throw new RuntimeException('Требуется не менее трёх синтетических пользователей');
        }
        foreach ($users as $user) {
            if ((json_decode((string) $user['property'], true)['performance_fixture'] ?? false) !== true) {
                throw new RuntimeException('Обнаружена несинтетическая учётная запись');
            }
        }
        $uid = $users[0]['uid'];
        $owner = (int) $users[0]['id'];
        $board = $db->fetchValue('SELECT id FROM task_boards WHERE uid=:uid AND owner_user_id=:owner',
            ['uid' => substr(hash('sha256', 'performance:plan:board:' . $uid . ':1'), 0, 32), 'owner' => $owner]);
        $folder = $db->fetchValue('SELECT id FROM user_files WHERE uid=:uid AND user_id=:owner',
            ['uid' => substr(hash('sha256', 'performance:plan:folder:' . $uid), 0, 40), 'owner' => $owner]);
        $dialog = $db->fetchValue("SELECT id FROM dialogs WHERE created_by=:owner AND name=:name AND type='group'",
            ['owner' => $owner, 'name' => 'Performance plans ' . $prefix . '1']);
        $space = $db->fetchValue("SELECT id FROM file_spaces WHERE uid='global'");
        $object = $db->fetchValue('SELECT o.id FROM defect_objects o JOIN defect_object_categories c ON c.id=o.category_id JOIN defect_areas a ON a.id=c.area_id WHERE a.name=:name ORDER BY o.id LIMIT 1',
            ['name' => 'Performance plans ' . $prefix . 'area 1']);
        $service = $db->fetchValue('SELECT id FROM defect_services WHERE name=:name', ['name' => 'Performance plans ' . $prefix . 'service 1']);
        $task = $db->fetchOne('SELECT id,created_at FROM tasks WHERE user_id=:owner AND is_deleted=0 ORDER BY created_at DESC,id DESC LIMIT 1 OFFSET 10', ['owner' => $owner]);
        $message = $db->fetchValue('SELECT id FROM messages WHERE dialog_id=:dialog AND is_deleted=0 ORDER BY id DESC LIMIT 1 OFFSET 10', ['dialog' => $dialog]);
        foreach ([$board,$folder,$dialog,$space,$object,$service,$message,$task['id'] ?? null] as $id) {
            if ((int) $id < 1) {
                throw new RuntimeException('Не подготовлен набор крупных реестров; запустите prepare-dataset.php --large-registries');
            }
        }
        return [
            'owner' => $owner, 'secondary' => (int) $users[1]['id'], 'outsider' => (int) $users[2]['id'],
            'board' => (int) $board, 'folder' => (int) $folder,
            'dialog' => (int) $dialog, 'space' => (int) $space, 'object' => (int) $object,
            'service' => (int) $service, 'task_id' => (int) $task['id'], 'task_created' => $task['created_at'],
            'message_id' => (int) $message, 'search' => '%Performance%', 'user_search' => '%' . $prefix . '%',
            'board_state' => 'active', 'board_search' => '%',
            'now' => gmdate('Y-m-d H:i:s'), 'open' => 'open', 'pending' => 'pending',
            'month_start' => gmdate('Y-m-d H:i:s', time() - 86400 * 15),
            'month_end' => gmdate('Y-m-d H:i:s', time() + 86400 * 15),
            'year_start' => gmdate('Y-m-d H:i:s', time() - 86400 * 180),
            'year_end' => gmdate('Y-m-d H:i:s', time() + 86400 * 180),
        ];
    }

    /** Фактическое распределение; идентификаторы владельцев в отчёт не попадают. */
    private static function fixtureRows(DatabaseManager $db, array $context): array
    {
        $personal = [];
        foreach (['owner', 'secondary', 'outsider'] as $role) {
            $id = $context[$role];
            foreach (['notes' => 'user_id', 'tasks' => 'user_id', 'user_files' => 'user_id',
                'calendar_events' => 'owner_user_id', 'notifications' => 'recipient_user_id'] as $table => $column) {
                $personal[$role][$table] = (int) $db->fetchValue(
                    'SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $column . '=?', [$id]);
            }
        }
        $registries = [];
        foreach ([
            'owner_shares' => ['file_shares','owner_user_id','owner'],
            'folder_children' => ['user_files','parent_id','folder'],
            'board_items' => ['task_board_items','board_id','board'],
            'group_messages' => ['messages','dialog_id','dialog'],
            'global_nodes' => ['file_space_nodes','space_id','space'],
            'owner_defects' => ['defects','registered_by_user_id','owner'],
            'owner_permits' => ['work_permit_documents','created_by_user_id','owner'],
        ] as $key => [$table, $column, $scope]) {
            $registries[$key] = (int) $db->fetchValue(
                'SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $column . '=?', [$context[$scope]]);
        }
        return ['personal' => $personal, 'registries' => $registries];
    }

    /** Повторяемые именованные параметры преобразуются в позиционные с типами. */
    private static function bound(string $sql, array $params, array $context): array
    {
        $values = [];
        $seen = [];
        $sql = preg_replace_callback('/:[A-Za-z_][A-Za-z0-9_]*/', static function (array $match) use ($params, $context, &$values, &$seen): string {
            $name = substr($match[0], 1);
            if (!array_key_exists($name, $params)) {
                throw new RuntimeException('Не задан параметр SQL-пробы');
            }
            $seen[$name] = true;
            $value = $params[$name];
            if (is_string($value)) {
                if (!array_key_exists($value, $context)) {
                    throw new RuntimeException('Неизвестный параметр синтетического набора');
                }
                $value = $context[$value];
            }
            $values[] = $value;
            return '?';
        }, $sql);
        if (count($seen) !== count($params)) {
            throw new RuntimeException('Лишний параметр SQL-пробы');
        }
        return [$sql, $values];
    }

    private static function explain(DatabaseManager $db, string $prefix, string $sql, array $values): string
    {
        $statement = $db->prepare($prefix . $sql);
        foreach ($values as $i => $value) {
            $statement->bindValue($i + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_NUM);
        if (!is_array($row) || !is_string($row[0]) || strlen($row[0]) > 262144) {
            throw new RuntimeException('План отсутствует или превышает ограничение объёма');
        }
        return $row[0];
    }

    /** Храним только структуру и статистику плана, без условий с подставленными значениями. */
    private static function estimated(array $node): array
    {
        $result = [];
        $fields = ['table_name','access_type','possible_keys','key','used_key_parts','key_length','rows_examined_per_scan',
            'rows_produced_per_join','filtered','using_index','using_filesort','using_temporary_table','cost_info',
            'read_cost','eval_cost','prefix_cost','query_cost','data_read_per_join','select_id','dependent','cacheable'];
        foreach ($node as $key => $value) {
            if (in_array($key, $fields, true)) {
                $result[$key] = $value;
            } elseif (is_array($value)) {
                $child = self::estimated($value);
                if ($child !== []) {
                    $result[$key] = $child;
                }
            }
        }
        return $result;
    }

    private static function actual(string $tree): array
    {
        $rows = [];
        foreach (explode("\n", $tree) as $line) {
            if (!preg_match('/^(\s*)->\s*(.+?)(?:\s+\(cost=|\s+\(actual time=|\s+\(never executed\)|$)/', $line, $match)) {
                continue;
            }
            // Оператор без выражений фильтра, сортировки и литералов.
            $operator = preg_split('/[:(]/', $match[2], 2)[0];
            $operator = preg_replace('/\b\d+(?:\.\d+)?\b/', '?', $operator);
            $operator = preg_replace("~'[^']*'|\"[^\"]*\"~", '?', $operator);
            $row = ['depth' => strlen($match[1]), 'operator' => trim($operator), 'executed' => false];
            if (preg_match('/actual time=([0-9.eE+-]+)\.\.([0-9.eE+-]+) rows=([0-9.eE+-]+) loops=(\d+)/', $line, $timing)) {
                $row += ['first_ms' => (float) $timing[1], 'last_ms' => (float) $timing[2],
                    'rows' => (float) $timing[3], 'loops' => (int) $timing[4]];
                $row['executed'] = true;
            }
            $rows[] = $row;
        }
        if ($rows === []) {
            throw new RuntimeException('Не получены операции фактического плана');
        }
        return $rows;
    }

    public static function run(string $root, string $prefix, ?string $only = null): array
    {
        $cases = self::catalog($root);
        if ($only !== null && !isset($cases[$only])) {
            throw new InvalidArgumentException('Неизвестная SQL-проба');
        }
        if ($only !== null) {
            $cases = [$only => $cases[$only]];
        }
        $sha = (string) getenv('PERF_COMMIT_SHA');
        if (!preg_match('/^[a-f0-9]{40}$/D', $sha)) {
            throw new RuntimeException('Укажите точный PERF_COMMIT_SHA');
        }
        $pdo = self::connect();
        $db = DatabaseManager::forConnection($pdo);
        $pdo->beginTransaction();
        try {
            $context = self::fixtureContext($db, $prefix);
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $tables = [];
            foreach ($cases as $case) {
                foreach ($case['tables'] as $table) {
                    if (!isset($tables[$table])) {
                        \Core\DatabaseSqlInspector::assertIdentifier($table);
                        if (!$pdo->namespace->ownsTable($pdo->namespace->name($table))) {
                            throw new RuntimeException('Неизвестная таблица реестра');
                        }
                        $tables[$table] = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $table);
                    }
                }
            }
            $result = ['schema' => 1, 'valid' => true, 'commit_sha' => $sha, 'mysql' => $version,
                'dbprefix_enabled' => $pdo->namespace->prefix !== '', 'table_rows' => $tables,
                'fixture_rows' => self::fixtureRows($db, $context),
                'max_execution_time_ms' => 3000, 'cases' => []];
            foreach ($cases as $id => $case) {
                try {
                    [$sql, $values] = self::bound($case['sql'], $case['params'], $context);
                    $estimated = self::estimated(json_decode(self::explain($db, 'EXPLAIN FORMAT=JSON ', $sql, $values), true, 64, JSON_THROW_ON_ERROR));
                    $actual = self::actual(self::explain($db, 'EXPLAIN ANALYZE ', $sql, $values));
                    $result['cases'][$id] = ['status' => 'ok', 'module' => $case['module'], 'source' => $case['source'],
                        'method' => $case['method'], 'scope' => $case['scope'], 'estimated' => $estimated, 'actual' => $actual];
                } catch (Throwable $e) {
                    $result['valid'] = false;
                    $result['cases'][$id] = ['status' => 'failed', 'error' => $e instanceof PDOException
                        ? 'mysql_' . (int) ($e->errorInfo[1] ?? 0) : 'invalid_plan'];
                }
            }
            return $result;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }
}
