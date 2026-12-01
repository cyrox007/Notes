<?php

declare(strict_types=1);

namespace App\Services;

use Core\Request;

final class ListQuery
{
    public const PAGE_SIZE = 50;

    public static function pageNumber(mixed $value, int $limit = self::PAGE_SIZE): int
    {
        return filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, $limit)],
        ]) ?: 1;
    }

    /** @var list<int> */
    private const LIMITS = [10, 20, 50];

    /**
     * @param array<string,string> $sortColumns
     * @return array{q:string,page:int,limit:int,offset:int,sort:string,sort_column:string,direction:string,direction_sql:string}
     */
    public static function fromRequest(
        Request $request,
        array $sortColumns,
        string $defaultSort,
        int $defaultLimit = 20
    ): array {
        $q = trim((string) $request->get('q', ''));
        if (mb_strlen($q) > 100) {
            $q = mb_substr($q, 0, 100);
        }

        $requestedLimit = (int) $request->get('limit', $defaultLimit);
        $limit = in_array($requestedLimit, self::LIMITS, true) ? $requestedLimit : $defaultLimit;
        $page = self::pageNumber($request->get('page', 1), $limit);
        $sort = (string) $request->get('sort', $defaultSort);
        if (!array_key_exists($sort, $sortColumns)) {
            $sort = $defaultSort;
        }
        $direction = strtolower((string) $request->get('direction', 'desc')) === 'asc' ? 'asc' : 'desc';

        return [
            'q' => $q,
            'page' => $page,
            'limit' => $limit,
            'offset' => ($page - 1) * $limit,
            'sort' => $sort,
            'sort_column' => $sortColumns[$sort],
            'direction' => $direction,
            'direction_sql' => strtoupper($direction),
        ];
    }

    /** @return array{q:string,page:int,limit:int,total:int,total_pages:int,sort:string,direction:string} */
    public static function pagination(array $query, int $total): array
    {
        $totalPages = max(1, (int) ceil($total / max(1, (int) $query['limit'])));
        return [
            'q' => (string) $query['q'],
            'page' => min((int) $query['page'], $totalPages),
            'limit' => (int) $query['limit'],
            'total' => max(0, $total),
            'total_pages' => $totalPages,
            'sort' => (string) $query['sort'],
            'direction' => (string) $query['direction'],
        ];
    }
}
