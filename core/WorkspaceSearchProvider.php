<?php

declare(strict_types=1);

namespace Core;

/**
 * Модуль явно объявляет workspace.search.<module> в существующем реестре.
 *
 * Кандидаты принадлежат только этому поставщику и не являются разрешением.
 * Выдача строится только по свежей проекции для текущего пользователя. Ни одна
 * операция не читает тела E2EE, вложения, закрытые имена или общие счётчики.
 */
interface WorkspaceSearchProvider
{
    public const CAPABILITY_PREFIX = 'workspace.search.';
    public const MAX_QUERY_LENGTH = 100;
    public const MAX_CANDIDATES = 50;

    /**
     * Поиск буквального непустого запроса, стабильный порядок модуля, до 50 UID.
     * Поставщик проверяет доступ и не возвращает текст или число совпадений.
     * @return list<string>
     */
    public function searchCandidateIds(int $actor, string $query, int $limit): array;

    /**
     * Повторная проверка текущих прав на пакет до 50 кандидатов.
     * Закрытые, удалённые и не участвующие в поиске UID отсутствуют.
     * Для запроса из общей выдачи актуальное название должно по-прежнему совпадать;
     * null сохраняет чтение метаданных по UID без поискового фильтра.
     * @param list<string> $uids
     * @return array<string,array{uid:string,title:string,href:string}>
     */
    public function resolveSearchResults(int $actor, array $uids, ?string $searchQuery = null): array;
}
