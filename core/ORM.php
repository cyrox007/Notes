<?php

declare(strict_types=1);

namespace Core;

require_once __DIR__ . '/DatabaseSqlInspector.php';

use PDO;
use PDOException;
use Exception;
use ReflectionClass;
use ReflectionProperty;
use InvalidArgumentException;
use LogicException;

/**
 * Уровни логирования для ORM (алиас на DatabaseManager\LogLevel)
 */
enum ORMLogLevel: string {
    case DEBUG = 'DEBUG';
    case INFO = 'INFO';
    case WARNING = 'WARNING';
    case ERROR = 'ERROR';
}

/**
 * Оптимизированный ORM класс с подробным логированием
 * 
 * Основные возможности:
 * - Кэширование соединений
 * - Prepared statements с правильным bind
 * - Поддержка транзакций через DatabaseManager
 * - Улучшенная обработка JOIN'ов
 * - Типизация параметров
 * - Полное логирование всех операций
 * 
 * @phpstan-type JoinDefinition array{0: class-string, 1: string}
 */
abstract class ORM {
    protected ?string $_tablename = null;
    protected int $id = 0;
    
    // Внутреннее состояние запроса
    private array $columns = [];
    private array $whereConditions = [];
    private array $params = [];
    private ?int $limit = null;
    private ?int $offset = null;
    private ?string $orderBy = null;
    private ?string $groupBy = null;
    private array $joins = [];
    private ?DatabaseManager $selectDatabase = null;
    private ?string $tableAlias = null;
    
    // Кэш для избежания повторных подключений
    private static ?PDO $connectionCache = null;
    
    // Счетчик запросов для отладки
    private static int $queryCounter = 0;

    /**
     * Конструктор
     * @param array<string, mixed> $data
     */
    public function __construct(array $data = []) {
        if (!empty($data)) {
            $this->hydrate($data);
        }
    }

    /**
     * Логирование ORM операций
     */
    private function log(string $message, ORMLogLevel|string $level = ORMLogLevel::INFO): void {
        $levelString = $level instanceof ORMLogLevel ? $level->value : $level;
        $timestamp = date('Y-m-d H:i:s.v');
        $logMessage = "[{$timestamp}] [ORM] [{$levelString}] {$message}";
        error_log($logMessage);
    }

    /**
     * Статический метод для начала выборки
     * @return static
     */
    public static function select(string ...$cols): static {
        $instance = new static();
        $instance->columns = $cols;
        $instance->log("[select] Начало выборки из {$instance->_tablename}, поля: " . implode(', ', $cols), ORMLogLevel::INFO);
        return $instance;
    }

    /**
     * Строгая выборка из таблицы без отдельной модели. Имена, алиасы и
     * операции ограничены грамматикой ORM; значения передаются отдельно.
     */
    public static function fromTable(DatabaseManager $db, string $table, string $alias, string ...$columns): self {
        self::quoteIdentifier($table);
        self::quoteIdentifier($alias);
        $query = new class extends ORM {};
        $query->_tablename = $table;
        $query->tableAlias = $alias;
        $query->selectDatabase = $db;
        foreach ($columns as $column) {
            $parts = preg_split('/\s+AS\s+/i', $column);
            if ($parts === false || count($parts) > 2) {
                throw new InvalidArgumentException('Invalid ORM selection');
            }
            $selection = self::quoteColumn($parts[0], count($parts) === 1);
            if (isset($parts[1])) {
                $selection .= ' AS ' . self::quoteIdentifier($parts[1]);
            }
            $query->columns[] = $selection;
        }
        return $query;
    }

    /** Добавляет внутреннюю связь двух колонок. */
    public function joinTable(string $table, string $alias, string $left, string $right): static {
        $this->structuredDatabase();
        $this->joins[] = 'INNER JOIN ' . self::quoteIdentifier($table) . ' AS ' . self::quoteIdentifier($alias)
            . ' ON ' . self::quoteColumn($left) . ' = ' . self::quoteColumn($right);
        return $this;
    }

    public function whereColumn(string $left, string $operator, string $right): static {
        $this->structuredDatabase();
        return $this->appendPredicate(self::quoteColumn($left) . ' ' . self::comparisonOperator($operator)
            . ' ' . self::quoteColumn($right), false);
    }

    /** Сравнивает время с часами БД, включая миллисекунды, без литерала от вызывающего кода. */
    public function whereAfterDatabaseNow(string $column): static {
        $this->structuredDatabase();
        return $this->appendPredicate(self::quoteColumn($column) . ' > CURRENT_TIMESTAMP(3)', false);
    }

    /** Буквальная подстрока с collation колонки; пользовательские % и _ не являются шаблоном. */
    public function whereContainsLiteral(string $column, string $value, bool $matchLike = false): static {
        $this->structuredDatabase();
        $quoted = self::quoteColumn($column);
        $placeholder = ':orm_' . count($this->params);
        // Для существующих источников с LIKE сохраняем тот же тип сравнения при повторной проверке.
        $this->params[$placeholder] = $matchLike ? '%' . strtr($value, ['=' => '==', '%' => '=%', '_' => '=_']) . '%' : $value;
        return $this->appendPredicate($matchLike ? "$quoted LIKE $placeholder ESCAPE '='"
            : 'LOCATE(' . $placeholder . ', ' . $quoted . ') > 0', false);
    }

    /** @param callable(self):void $conditions */
    public function whereGroup(callable $conditions, bool $or = false): static {
        $db = $this->structuredDatabase();
        $group = self::fromTable($db, $this->_tablename, $this->tableAlias);
        $group->params = $this->params;
        $conditions($group);
        if ($group->whereConditions === []) {
            throw new InvalidArgumentException('Empty ORM condition group');
        }
        $this->params = $group->params;
        $expression = substr(implode(' ', $group->whereConditions), strlen('WHERE '));
        return $this->appendPredicate('(' . $expression . ')', $or);
    }

    /** @param callable(self):void $conditions */
    public function whereExists(string $table, string $alias, callable $conditions, bool $or = false, bool $negated = false): static {
        $subquery = self::fromTable($this->structuredDatabase(), $table, $alias);
        $subquery->columns = ['1'];
        // Общий счётчик параметров для вложенных выражений и внешней выборки.
        $subquery->params = $this->params;
        $conditions($subquery);
        $this->params = $subquery->params;
        return $this->appendPredicate(($negated ? 'NOT EXISTS (' : 'EXISTS (') . $subquery->buildQuery() . ')', $or);
    }

    /** Строка без гидратации, с исходными именами выбранных колонок и алиасов. @return array<string,mixed>|null */
    public function firstRow(): ?array {
        $db = $this->structuredDatabase();
        $query = clone $this;
        $query->limit = 1;
        self::$queryCounter++;
        return $db->fetchOne($query->buildQuery(), $query->params);
    }

    /** Ассоциативные строки структурированной выборки без гидратации. */
    public function rows(): array {
        $db = $this->structuredDatabase();
        self::$queryCounter++;
        return $db->fetchAll($this->buildQuery(), $this->params);
    }

    /**
     * Две ограниченные выборки в одном statement, без удаления дубликатов.
     * @param list<string> $columns
     * @param callable(self):void $conditions
     */
    public function boundedUnionRows(string $table, string $alias, array $columns, callable $conditions): array {
        $db = $this->structuredDatabase();
        $other = self::fromTable($db, $table, $alias, ...$columns);
        $other->params = $this->params;
        $conditions($other);
        if ($this->columns === [] || count($this->columns) !== count($other->columns)
            || $this->whereConditions === [] || $other->whereConditions === []
            || ($this->limit ?? 0) < 1 || ($other->limit ?? 0) < 1) {
            throw new LogicException('A bounded union requires two filtered, limited selections of equal width');
        }
        foreach (array_merge($this->columns, $other->columns) as $column) {
            if (str_contains($column, '*')) throw new LogicException('A bounded union requires explicit columns');
        }
        self::$queryCounter++;
        return $db->fetchAll('SELECT * FROM (' . $this->buildQuery() . ') AS orm_first'
            . ' UNION ALL SELECT * FROM (' . $other->buildQuery() . ') AS orm_second', $other->params);
    }

    /** Одна строка с блокировкой; транзакцией управляет вызывающая сторона. */
    public function firstRowForUpdate(): ?array {
        $db = $this->lockingReadDatabase();
        $query = clone $this;
        $query->limit = 1;
        self::$queryCounter++;
        return $db->fetchOne($query->buildQuery() . ' FOR UPDATE', $query->params);
    }

    /** Ограниченная страница текущих строк, без чтения из старого снимка. */
    public function rowsForUpdate(): array {
        $db = $this->lockingReadDatabase();
        if (($this->limit ?? 0) < 1) {
            throw new LogicException('A locking page requires a positive limit');
        }
        self::$queryCounter++;
        return $db->fetchAll($this->buildQuery() . ' FOR UPDATE', $this->params);
    }

    private function lockingReadDatabase(): DatabaseManager {
        $db = $this->structuredTransaction();
        if ($this->whereConditions === [] || $this->joins !== [] || $this->groupBy !== null || $this->offset !== null) {
            throw new LogicException('A locking read requires a filtered single-table query');
        }
        return $db;
    }

    /** @param non-empty-array<string,scalar|null> $values */
    public static function insertRow(DatabaseManager $db, string $table, #[\SensitiveParameter] array $values): int {
        if (!$db->getPdo()->inTransaction() || $values === []) {
            throw new LogicException('A structured insert requires values and an active transaction');
        }
        $columns = [];
        $params = [];
        foreach ($values as $column => $value) {
            if (!is_string($column) || (!is_scalar($value) && $value !== null)) {
                throw new InvalidArgumentException('Invalid ORM insert field');
            }
            $columns[] = self::quoteIdentifier($column);
            $params[':orm_' . count($params)] = $value;
        }
        self::$queryCounter++;
        return (int) $db->execute('INSERT INTO ' . self::quoteIdentifier($table)
            . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_keys($params)) . ')', $params);
    }

    /** Удаление по явному условию. Выражения и параметры те же, что у выборки. */
    public function deleteMatchingRows(): int {
        $db = $this->structuredTransaction();
        if ($this->whereConditions === [] || $this->joins !== [] || $this->groupBy !== null
            || $this->orderBy !== null || $this->limit !== null || $this->offset !== null) {
            throw new LogicException('A structured delete requires a filtered single-table query');
        }
        $alias = self::quoteIdentifier($this->tableAlias);
        self::$queryCounter++;
        return (int) $db->execute('DELETE ' . $alias . ' FROM ' . self::quoteIdentifier($this->_tablename)
            . ' AS ' . $alias . ' ' . implode(' ', $this->whereConditions), $this->params);
    }

    /** Обновление по явному условию в транзакции вызывающего кода. */
    public function updateMatchingRows(#[\SensitiveParameter] array $values): int {
        $db = $this->structuredTransaction();
        if ($values === [] || $this->whereConditions === [] || $this->joins !== [] || $this->groupBy !== null
            || $this->orderBy !== null || $this->limit !== null || $this->offset !== null) {
            throw new LogicException('A structured update requires values and a filtered single-table query');
        }
        $params = $this->params;
        $assignments = [];
        foreach ($values as $column => $value) {
            if (!is_string($column) || (!is_scalar($value) && $value !== null)) {
                throw new InvalidArgumentException('Invalid ORM update field');
            }
            $placeholder = ':orm_set_' . count($assignments);
            $assignments[] = self::quoteIdentifier($column) . ' = ' . $placeholder;
            $params[$placeholder] = $value;
        }
        self::$queryCounter++;
        return (int) $db->execute('UPDATE ' . self::quoteIdentifier($this->_tablename)
            . ' AS ' . self::quoteIdentifier($this->tableAlias)
            . ' SET ' . implode(', ', $assignments) . ' ' . implode(' ', $this->whereConditions), $params);
    }

    private function structuredTransaction(): DatabaseManager {
        $db = $this->structuredDatabase();
        if (!$db->getPdo()->inTransaction()) {
            throw new LogicException('An active transaction is required');
        }
        return $db;
    }

    private function rejectStructuredWrite(): void {
        if ($this->selectDatabase !== null) {
            throw new LogicException('ORM::fromTable supports SELECT only');
        }
    }

    private function structuredDatabase(): DatabaseManager {
        return $this->selectDatabase ?? throw new LogicException('Use ORM::fromTable for a structured SELECT');
    }

    private static function quoteIdentifier(string $name): string {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) !== 1) {
            throw new InvalidArgumentException('Invalid ORM identifier');
        }
        return chr(96) . $name . chr(96);
    }

    private static function quoteColumn(string $column, bool $allowWildcard = false): string {
        $parts = explode('.', $column);
        if (count($parts) > 2) {
            throw new InvalidArgumentException('Invalid ORM column');
        }
        $last = array_pop($parts);
        if ($last === '*' && $allowWildcard) {
            return $parts === [] ? '*' : self::quoteIdentifier($parts[0]) . '.*';
        }
        $parts[] = $last;
        return implode('.', array_map(self::quoteIdentifier(...), $parts));
    }

    private static function comparisonOperator(string $operator): string {
        if (!in_array($operator, ['=', '<>', '!=', '<', '<=', '>', '>='], true)) {
            throw new InvalidArgumentException('Invalid ORM comparison operator');
        }
        return $operator;
    }

    private function appendPredicate(string $predicate, bool $or): static {
        $prefix = $this->whereConditions === [] ? 'WHERE' : ($or ? 'OR' : 'AND');
        $this->whereConditions[] = $prefix . ' ' . $predicate;
        return $this;
    }

    private function boundPredicate(string $column, string $operator, mixed $value, bool $or): static {
        $quoted = self::quoteColumn($column);
        if ($value === null && strtoupper($operator) === 'IS') {
            return $this->appendPredicate($quoted . ' IS NULL', $or);
        }
        if ($value === null && strtoupper($operator) === 'IS NOT') {
            return $this->appendPredicate($quoted . ' IS NOT NULL', $or);
        }
        $operator = self::comparisonOperator($operator);
        if (!is_scalar($value) && $value !== null) {
            throw new InvalidArgumentException('Invalid ORM bound value');
        }
        $placeholder = ':orm_' . count($this->params);
        $this->params[$placeholder] = $value;
        return $this->appendPredicate($quoted . ' ' . $operator . ' ' . $placeholder, $or);
    }

    /**
     * Добавляет WHERE условие
     */
    public function where(string $col, string $operator, mixed $value): static {
        if ($this->selectDatabase !== null) return $this->boundPredicate($col, $operator, $value, false);
        $prefix = empty($this->whereConditions) ? 'WHERE' : 'AND';
        // Специальная обработка для оператора IS с NULL
        if (strtoupper($operator) === 'IS') {
            if ($value === null) {
                $this->whereConditions[] = "{$prefix} {$col} IS NULL";
                $this->log("[where] Добавлено условие: {$col} IS NULL", ORMLogLevel::DEBUG);
            } else {
                $this->whereConditions[] = "{$prefix} {$col} IS NOT NULL";
                $this->log("[where] Добавлено условие: {$col} IS NOT NULL", ORMLogLevel::DEBUG);
            }
            return $this;
        }

        $placeholder = $this->createPlaceholder($col);
        $this->whereConditions[] = "{$prefix} {$col} {$operator} {$placeholder}";
        $this->params[$placeholder] = $value;
        $this->log("[where] Добавлено условие: {$col} {$operator} ?", ORMLogLevel::DEBUG);
        return $this;
    }

    /**
     * Добавляет AND условие
     */
    public function whereAND(string $col, string $operator, mixed $value): static {
        if ($this->selectDatabase !== null) return $this->boundPredicate($col, $operator, $value, false);
        $placeholder = $this->createPlaceholder($col);
        $this->whereConditions[] = "AND {$col} {$operator} {$placeholder}";
        $this->params[$placeholder] = $value;
        $this->log("[whereAND] Добавлено AND условие: {$col} {$operator} ?", ORMLogLevel::DEBUG);
        return $this;
    }

    /**
     * Добавляет OR условие
     */
    public function whereOR(string $col, string $operator, mixed $value): static {
        if ($this->selectDatabase !== null) return $this->boundPredicate($col, $operator, $value, true);
        $placeholder = $this->createPlaceholder($col);
        $this->whereConditions[] = "OR {$col} {$operator} {$placeholder}";
        $this->params[$placeholder] = $value;
        $this->log("[whereOR] Добавлено OR условие: {$col} {$operator} ?", ORMLogLevel::DEBUG);
        return $this;
    }

    /**
     * Создает уникальный placeholder для параметра
     */
    private function createPlaceholder(string $col): string {
        $baseName = strpos($col, '.') !== false ? str_replace('.', '_', $col) : $col;
        return ':' . $baseName . '_' . count($this->params);
    }

    /**
     * Добавляет INNER JOIN
     * @param JoinDefinition $model
     */
    public function innerJoin(array $model, string $on, string $operator, string $equals): static {
        if ($this->selectDatabase !== null) throw new LogicException('Use joinTable for a structured SELECT');
        [$modelClass, $modelName] = $model;
        $tableName = (new $modelClass())->_tablename;
        $this->joins[$modelName] = "INNER JOIN {$tableName} AS {$modelName} ON {$on} {$operator} {$equals}";
        $this->log("[innerJoin] Добавлен INNER JOIN: {$tableName} AS {$modelName}", ORMLogLevel::DEBUG);
        return $this;
    }

    /**
     * Добавляет LEFT JOIN
     * @param JoinDefinition $model
     */
    public function leftJoin(array $model, string $on, string $operator, string $equals): static {
        if ($this->selectDatabase !== null) throw new LogicException('Use joinTable for a structured SELECT');
        [$modelClass, $modelName] = $model;
        $tableName = (new $modelClass())->_tablename;
        $this->joins[] = "LEFT JOIN {$tableName} AS {$modelName} ON {$on} {$operator} {$equals}";
        $this->log("[leftJoin] Добавлен LEFT JOIN: {$tableName} AS {$modelName}", ORMLogLevel::DEBUG);
        return $this;
    }

    /**
     * Устанавливает LIMIT
     */
    public function limit(int $limit): static {
        $this->limit = $limit;
        $this->log("[limit] Установлен LIMIT: {$limit}", ORMLogLevel::DEBUG);
        return $this;
    }

    /**
     * Устанавливает OFFSET
     */
    public function offset(int $offset): static {
        $this->offset = $offset;
        $this->log("[offset] Установлен OFFSET: {$offset}", ORMLogLevel::DEBUG);
        return $this;
    }

    /**
     * Устанавливает ORDER BY
     */
    public function orderBy(string $col, string $direction = 'ASC'): static {
        $direction = strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';
        if ($this->selectDatabase !== null) $col = self::quoteColumn($col);
        $this->orderBy = "{$col} {$direction}";
        $this->log("[orderBy] Установлен ORDER BY: {$col} {$direction}", ORMLogLevel::DEBUG);
        return $this;
    }

    /**
     * Устанавливает GROUP BY
     */
    public function groupBy(string $col): static {
        $this->groupBy = $this->selectDatabase === null ? $col : self::quoteColumn($col);
        $this->log("[groupBy] Установлен GROUP BY: {$col}", ORMLogLevel::DEBUG);
        return $this;
    }

    /**
     * Выполняет SELECT запрос и возвращает массив результатов
     * @return array<int, static>
     */
    public function get(): array {
        self::$queryCounter++;
        $queryId = self::$queryCounter;
        
        $sql = $this->buildQuery();
        $this->log("[get] #{$queryId} Выполнение запроса к {$this->_tablename}", ORMLogLevel::INFO);
        $this->log("[get] #{$queryId} SQL: " . $this->maskSql($sql), ORMLogLevel::DEBUG);
        
        $db = $this->getConnection();
        $stmt = $db->prepare($sql);
        
        foreach ($this->params as $key => $value) {
            $stmt->bindValue($key, $value, $this->getParamType($value));
        }

        $startTime = microtime(true);
        $stmt->execute();
        $execTime = round((microtime(true) - $startTime) * 1000, 2);
        
        $results = array_map(
            fn($row) => $this->mapRow($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
        
        $this->log("[get] #{$queryId} Получено записей: " . count($results) . ", время: {$execTime}мс", ORMLogLevel::INFO);
        
        return $results;
    }

    /**
     * Возвращает первую запись
     * @return static|null
     */
    public function first(): ?static {
        self::$queryCounter++;
        $queryId = self::$queryCounter;
        
        $sql = $this->buildQuery();
        $this->log("[first] #{$queryId} Поиск первой записи в {$this->_tablename}", ORMLogLevel::INFO);
        
        $db = $this->getConnection();
        $stmt = $db->prepare($sql);
        
        foreach ($this->params as $key => $value) {
            $stmt->bindValue($key, $value, $this->getParamType($value));
        }
        
        $startTime = microtime(true);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $execTime = round((microtime(true) - $startTime) * 1000, 2);
        
        if ($result) {
            $this->log("[first] #{$queryId} Запись найдена за {$execTime}мс", ORMLogLevel::INFO);
            return $this->mapRow($result);
        }
        
        $this->log("[first] #{$queryId} Запись не найдена за {$execTime}мс", ORMLogLevel::DEBUG);
        return null;
    }

    /**
     * Возвращает количество записей
     */
    public function count(): int {
        self::$queryCounter++;
        $queryId = self::$queryCounter;
        
        if ($this->selectDatabase !== null) {
            $query = clone $this;
            $query->columns = ['COUNT(*)'];
            $query->orderBy = $query->groupBy = $query->limit = $query->offset = null;
            return (int) $this->selectDatabase->fetchValue($query->buildQuery(), $query->params);
        }
        $countSql = "SELECT COUNT(*) FROM {$this->_tablename}";
        
        if (!empty($this->whereConditions)) {
            $countSql .= ' ' . implode(' ', $this->whereConditions);
        }
        
        $this->log("[count] #{$queryId} Подсчет записей в {$this->_tablename}", ORMLogLevel::INFO);
        
        $db = $this->getConnection();
        $stmt = $db->prepare($countSql);
        
        foreach ($this->params as $key => $value) {
            $stmt->bindValue($key, $value, $this->getParamType($value));
        }
        
        $startTime = microtime(true);
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();
        $execTime = round((microtime(true) - $startTime) * 1000, 2);
        
        $this->log("[count] #{$queryId} Найдено записей: {$count}, время: {$execTime}мс", ORMLogLevel::INFO);
        
        return $count;
    }

    /**
     * Строит SQL запрос
     */
    private function buildQuery(): string {
        // Формируем список колонок
        $columns = $this->columns;
        if ($this->selectDatabase === null && !empty($columns) && !empty($this->joins)) {
            $columns = array_map(function ($col) {
                // Если колонка уже содержит AS, пропускаем её
                if (stripos($col, ' AS ') !== false) {
                    return $col;
                }
                // Если колонка содержит точку (table.column), добавляем алиас
                if (strpos($col, '.') !== false) {
                    $alias = str_replace(['.', ' '], ['__', '_'], $col);
                    return "{$col} AS {$alias}";
                }
                return $col;
            }, $columns);
        }
        
        $columnStr = empty($columns) ? '*' : implode(', ', $columns);
        $from = $this->selectDatabase === null ? $this->_tablename
            : self::quoteIdentifier($this->_tablename) . ' AS ' . self::quoteIdentifier($this->tableAlias);
        $sql = "SELECT {$columnStr} FROM {$from}";

        // Добавляем JOIN'ы
        if (!empty($this->joins)) {
            $sql .= ' ' . implode(' ', $this->joins);
        }

        // Добавляем WHERE
        if (!empty($this->whereConditions)) {
            $sql .= ' ' . implode(' ', $this->whereConditions);
        }

        // Добавляем GROUP BY
        if ($this->groupBy !== null) {
            $sql .= ' GROUP BY ' . $this->groupBy;
        }

        // Добавляем ORDER BY
        if ($this->orderBy !== null) {
            $sql .= ' ORDER BY ' . $this->orderBy;
        }

        // Добавляем LIMIT и OFFSET
        if ($this->limit !== null) {
            $sql .= ' LIMIT ' . $this->limit;
        }

        if ($this->offset !== null) {
            $sql .= ' OFFSET ' . $this->offset;
        }

        return $sql;
    }

    /**
     * Маппинг строки результата в объект
     */
    private function mapRow(array $row): static {
        $object = new static();
        
        foreach ($row as $column => $value) {
            if (strpos($column, '__') !== false) {
                if (strpos($column, $this->_tablename . '__') === 0) {
                    // Колонка из основной таблицы
                    $columnName = substr($column, strlen($this->_tablename) + 2);
                    $object->$columnName = $value;
                } else {
                    // Колонка из JOIN'нутой таблицы
                    [$table, $col] = explode('__', $column, 2);
                    if (!isset($object->$table)) {
                        $object->$table = new \stdClass();
                    }
                    $object->$table->$col = $value;
                }
            } else {
                $object->$column = $value;
            }
        }
        
        return $object;
    }

    /**
     * Гидратация объекта данными
     */
    public function hydrate(array $data): static {
        $this->log("[hydrate] Гидратация объекта " . static::class . " полями: " . implode(', ', array_keys($data)), 'DEBUG');
        foreach ($data as $key => $value) {
            if (property_exists($this, $key)) {
                $this->$key = $value;
            }
        }
        return $this;
    }

    /**
     * Подготавливает данные для INSERT
     */
    public function insert(): array {
        $this->rejectStructuredWrite();
        if (!$this->_tablename) {
            throw new Exception("Table name is not defined in the model.");
        }

        $columns = [];
        $values = [];
        $parameters = [];

        $reflection = new ReflectionClass($this);
        
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();
            
            // Пропускаем служебные поля и объекты
            if ($name === '_tablename' || is_object($this->$name)) {
                continue;
            }
            
            $columns[] = $name;
            $values[] = ":{$name}";
            $parameters[$name] = $this->$name;
        }

        if (empty($columns)) {
            throw new Exception("No fields to insert.");
        }

        $query = sprintf(
            "INSERT INTO %s (%s) VALUES (%s)",
            $this->_tablename,
            implode(',', $columns),
            implode(',', $values)
        );
        
        $this->log("[insert] Подготовлен INSERT в {$this->_tablename}: " . implode(', ', $columns));

        return ['query' => $query, 'parameters' => $parameters];
    }

    /**
     * Подготавливает данные для UPDATE
     */
    public function update(): array {
        $this->rejectStructuredWrite();
        if (!$this->_tablename) {
            throw new Exception("Table name is not defined in the model.");
        }

        $updateFields = [];
        $parameters = [];

        $reflection = new ReflectionClass($this);
        
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();
            
            // Пропускаем служебные поля и id (он идет в WHERE)
            if ($name === '_tablename' || $name === 'id' || is_object($this->$name)) {
                continue;
            }
            
            $updateFields[] = "{$name} = :{$name}";
            $parameters[$name] = $this->$name;
        }

        if (empty($updateFields)) {
            throw new Exception("No fields to update.");
        }

        $parameters['id'] = $this->id;
        
        $query = sprintf(
            "UPDATE %s SET %s WHERE id = :id",
            $this->_tablename,
            implode(', ', $updateFields)
        );
        
        $this->log("[update] Подготовлен UPDATE в {$this->_tablename} WHERE id={$this->id}: " . implode(', ', array_keys($parameters)));

        return ['query' => $query, 'parameters' => $parameters];
    }

    /**
     * Подготавливает данные для DELETE
     */
    public function delete(): array {
        $this->rejectStructuredWrite();
        if (!$this->_tablename) {
            throw new Exception("Table name is not defined in the model.");
        }
        
        $this->log("[delete] Подготовлен DELETE из {$this->_tablename} WHERE id={$this->id}");

        return [
            'query' => "DELETE FROM {$this->_tablename} WHERE id = :id",
            'parameters' => ['id' => $this->id]
        ];
    }

    /**
     * Получает соединение с БД (с кэшированием)
     */
    private function getConnection(): PDO {
        if ($this->selectDatabase !== null) return $this->selectDatabase->getPdo();
        if (self::$connectionCache === null) {
            $this->log("[getConnection] Создание нового соединения с БД");
            self::$connectionCache = DatabaseManager::getInstance()->getPdo();
        } else {
            $this->log("[getConnection] Использование кэшированного соединения", 'DEBUG');
        }
        return self::$connectionCache;
    }

    /**
     * Определяет тип параметра для bindValue
     */
    private function getParamType(mixed $value): int {
        return match (true) {
            is_int($value) => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            is_null($value) => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };
    }

    /**
     * Сохраняет объект (INSERT или UPDATE)
     */
    public function save(): bool {
        $this->rejectStructuredWrite();
        $operation = $this->id > 0 ? 'UPDATE' : 'INSERT';
        $this->log("[save] Сохранение объекта " . static::class . " ({$operation})");
        
        $dbManager = DatabaseManager::getInstance();
        
        if ($this->id > 0) {
            $data = $this->update();
            $dbManager->queueUpdate($data['parameters'], $this->_tablename, $this->id);
        } else {
            $data = $this->insert();
            $dbManager->queueInsert($data['parameters'], $this->_tablename);
        }
        
        $result = $dbManager->commit();
        
        if ($result === false) {
            $this->log("[save] Ошибка сохранения", 'ERROR');
            return false;
        }
        
        $this->log("[save] Успешное сохранение");
        return true;
    }

    /**
     * Удаляет объект
     */
    public function remove(): bool {
        $this->rejectStructuredWrite();
        if ($this->id <= 0) {
            $this->log("[remove] Нельзя удалить объект с id <= 0", 'WARNING');
            return false;
        }
        
        $this->log("[remove] Удаление объекта " . static::class . " с id={$this->id}");
        
        $dbManager = DatabaseManager::getInstance();
        $dbManager->queueDelete($this->_tablename, $this->id);
        
        $result = $dbManager->commit();
        
        if ($result === false) {
            $this->log("[remove] Ошибка удаления", 'ERROR');
            return false;
        }
        
        $this->log("[remove] Успешное удаление");
        return true;
    }
    
    /**
     * Возвращает статистику запросов ORM
     */
    public static function getQueryStats(): int {
        return self::$queryCounter;
    }
    
    /**
     * Маскирует SQL для логирования
     */
    private function maskSql(string $sql): string {
        return DatabaseSqlInspector::diagnosticQuery($sql, $this->params);
    }
}
