<?php

declare(strict_types=1);

namespace Core;

use Exception;

/**
 * Stateless SQL inspection helpers used by DatabaseManager.
 *
 * Connection lifecycle and transaction semantics stay in DatabaseManager;
 * query classification, safe identifier validation and diagnostic rendering
 * live here so they can be tested independently.
 */
final class DatabaseSqlInspector
{
    public static function queryType(string $query): string
    {
        if (!preg_match('/^\s*([A-Za-z]+)/', $query, $matches)) {
            return 'UNKNOWN';
        }

        return strtoupper($matches[1]);
    }

    /** Только известный тип операции; неизвестный первый токен не является метаданными. */
    public static function diagnosticType(string $query): string
    {
        $type = self::queryType($query);
        return in_array($type, [
            'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'WITH', 'SHOW',
            'DESCRIBE', 'EXPLAIN', 'CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'SET',
            'BEGIN', 'COMMIT', 'ROLLBACK', 'START', 'SAVEPOINT', 'RELEASE', 'PRAGMA',
        ], true) ? $type : 'UNKNOWN';
    }

    /**
     * В журнале только класс SQL-операции и количество переданных параметров.
     * Ни текст SQL (включая литералы/комментарии), ни значения не выводятся.
     * @param array<int|string,mixed> $params
     */
    public static function diagnosticQuery(#[\SensitiveParameter] string $query, #[\SensitiveParameter] array $params): string
    {
        return self::diagnosticType($query) . ' (параметров: ' . count($params) . ')';
    }

    public static function assertIdentifier(string $identifier): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
            throw new Exception('Unsafe SQL identifier: ' . $identifier);
        }
    }
}
