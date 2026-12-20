<?php

declare(strict_types=1);

namespace Modules\Tasks;

use App\Services\PermissionService;
use Core\DatabaseManager;
use Core\ModuleEntitlementResolver;
use Core\ORM;
use Core\RouteTemplate;
use Core\WorkspaceCalendarLinkTargetProvider;
use Core\WorkspaceSearchProvider;
use Core\WorkspaceSearchDraftStorage;
use DomainException;
use InvalidArgumentException;

final class TasksCalendarLinkProvider implements WorkspaceCalendarLinkTargetProvider, WorkspaceSearchProvider
{
    public function __construct(private ?DatabaseManager $db = null, private ?ModuleEntitlementResolver $searchEntitlements = null,
        private bool $usePublishedSearchIndex = false)
    {
    }

    private function database(): DatabaseManager
    {
        return $this->db ??= DatabaseManager::getInstance();
    }

    public function listCalendarLinkTargets(int $userId, string $query = '', int $limit = 20): array
    {
        $this->requireAccess($userId);
        $query = $this->normalizeQuery($query);
        $limit = max(1, min(50, $limit));
        $params = [':user_id' => $userId];
        $where = 'user_id = :user_id AND is_deleted = 0';
        if ($query !== '') {
            $where .= ' AND title LIKE :query';
            $params[':query'] = '%' . $query . '%';
        }

        $rows = $this->database()->fetchAll(
            'SELECT uid,title,status,priority,due_date FROM tasks WHERE ' . $where
            . ' ORDER BY updated_at DESC, id DESC LIMIT ' . $limit,
            $params
        );
        return array_values(array_map(fn (array $row): array => $this->target($row), $rows));
    }

    public function resolveCalendarLinkTarget(int $userId, string $uid): array
    {
        $targets = $this->resolveCalendarLinkTargets($userId, [$uid]);
        return $targets[trim($uid)] ?? throw new DomainException('Задача не найдена или недоступна', 404);
    }

    public function resolveCalendarLinkTargets(int $userId, array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $this->requireAccess($userId);
        $uids = array_values(array_unique(array_map($this->normalizeUid(...), $uids)));
        $targets = [];
        foreach (array_chunk($uids, 100) as $batch) {
            // Сохраняем запрошенный UID и сравнение по collation таблицы:
            // возвращённый канонический UID может отличаться регистром.
            $requested = implode(' UNION ALL ', array_fill(0, count($batch), 'SELECT ? AS requested_uid'));
            $rows = $this->database()->fetchAll(
                "SELECT requested.requested_uid,target.uid,target.title,target.status,target.priority,target.due_date
                 FROM tasks target
                 JOIN (" . $requested . ") requested
                   ON target.uid = CONVERT(requested.requested_uid USING utf8mb4) COLLATE utf8mb4_unicode_ci
                 WHERE target.user_id = ? AND target.is_deleted = 0",
                [...$batch, $userId]
            );
            foreach ($rows as $row) {
                $targets[(string) $row['requested_uid']] = $this->target($row);
            }
        }
        return $targets;
    }

    public function searchCandidateIds(int $actor, string $query, int $limit): array
    {
        $query = trim($query);
        if ($query === '' || !mb_check_encoding($query, 'UTF-8')
            || mb_strlen($query, 'UTF-8') > self::MAX_QUERY_LENGTH
            || preg_match('/[\x00-\x1f\x7f]/', $query) === 1
            || $limit < 1 || $limit > self::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Некорректный запрос поиска задач');
        }
        $this->requireAccess($actor);
        $rows = $this->usePublishedSearchIndex ? $this->indexedSearchCandidates($actor, $query, $limit) : null;
        $rows ??= $this->searchMetadata($actor, 't.uid')->whereContainsLiteral('t.title', $query)
            ->orderBy('t.id', 'DESC')->limit($limit)->rows();
        if ($this->usePublishedSearchIndex) {
            $this->requireAccess($actor);
        }
        return array_values(array_filter(array_column($rows, 'uid'), self::isFocusedUid(...)));
    }

    private function indexedSearchCandidates(int $actor, string $query, int $limit): ?array
    {
        $db = $this->database();
        return WorkspaceSearchDraftStorage::indexedCandidates($db, $actor, 'tasks', $query, self::MAX_CANDIDATES,
            self::isFocusedUid(...),
            function (array $uids) use ($actor, $query, $limit): ?array {
                $rows = $this->searchMetadata($actor, 't.uid')->whereContainsLiteral('t.title', $query)
                    ->whereGroup(static function (ORM $matches) use ($uids): void {
                        foreach ($uids as $uid) $matches->whereOR('t.uid', '=', $uid);
                    })->orderBy('t.id', 'DESC')->limit(count($uids))->rows();
                // UID источника сравнивается без учёта регистра; индекс допустим только при точном совпадении.
                if (count($rows) !== count($uids)) {
                    return null;
                }
                foreach ($rows as $row) {
                    if (!in_array($row['uid'], $uids, true)) return null;
                }
                return array_slice($rows, 0, $limit);
            }, static fn (): bool => (int) $db->fetchValue("SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND COLLATION_NAME='utf8mb4_unicode_ci'
                AND ((TABLE_NAME='tasks' AND COLUMN_NAME='title')
                    OR (TABLE_NAME='workspace_search_metadata' AND COLUMN_NAME='title'))") === 2);
    }

    public function resolveSearchResults(int $actor, array $uids, ?string $searchQuery = null): array
    {
        if (!array_is_list($uids) || count($uids) > self::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Некорректный пакет поиска задач');
        }
        $this->requireAccess($actor);
        if ($uids === []) return [];
        foreach ($uids as $uid) {
            if (!self::isFocusedUid($uid)) throw new InvalidArgumentException('Некорректный идентификатор задачи');
        }
        $uids = array_fill_keys($uids, true);
        $scope = $this->searchMetadata($actor, 't.uid', 't.title');
        if ($searchQuery !== null) $scope->whereContainsLiteral('t.title', $searchQuery);
        $rows = $scope->whereGroup(
            static function (ORM $matches) use ($uids): void {
                foreach (array_keys($uids) as $uid) $matches->whereOR('t.uid', '=', (string) $uid);
            }
        )->limit(self::MAX_CANDIDATES)->rows();
        $result = [];
        foreach ($rows as $row) {
            if (!isset($uids[$row['uid']])) continue;
            $result[$row['uid']] = ['uid' => $row['uid'], 'title' => $row['title'],
                'href' => RouteTemplate::normalize('/tasks') . '?task=' . rawurlencode($row['uid'])];
        }
        return $result;
    }

    /**
     * Источник непубличного черновика Tasks: только метаданные личных задач.
     * Текущие права и строки удерживаются до конца транзакции вызывающего кода.
     * @return list<array{id:int|string,uid:string,title:string}>
     */
    public function readSearchDraftPage(int $actor, int $after = 0, int $limit = self::MAX_CANDIDATES, ?int $through = null): array
    {
        if ($after < 0 || $limit < 1 || $limit > self::MAX_CANDIDATES || ($through !== null && $through < $after)) {
            throw new InvalidArgumentException('Некорректная страница черновика Tasks');
        }
        $db = $this->database();
        (new PermissionService($db))->lockGrantsForUser($actor, 'tasks.use');
        $query = $this->searchMetadata($actor, 't.id', 't.uid', 't.title')->where('t.id', '>', $after);
        if ($through !== null) {
            $query->where('t.id', '<=', $through);
        }
        $rows = $query->orderBy('t.id', 'ASC')->limit($limit)->rowsForUpdate();
        foreach ($rows as $row) {
            if (!self::isFocusedUid($row['uid'])) {
                throw new InvalidArgumentException('Некорректный UID источника Tasks');
            }
        }
        return $rows;
    }

    /**
     * Один транзакционный шаг наполнения непубличного поколения Tasks.
     * Курсор сохраняется только после коммита вызывающей стороны.
     * @return array{written:int,unchanged:int,next:?int}
     */
    public function saveSearchDraftPage(int $actor, int $generation, int $after = 0, int $limit = self::MAX_CANDIDATES, ?int $through = null): array
    {
        if ($generation < 1 || $after < 0 || $limit < 1 || $limit > self::MAX_CANDIDATES || ($through !== null && $through < $after)) {
            throw new InvalidArgumentException('Некорректная страница сохранения черновика Tasks');
        }
        return WorkspaceSearchDraftStorage::savePage($this->database(), $actor, 'tasks', $generation, $limit,
            fn () => $this->readSearchDraftPage($actor, $after, $limit, $through), 'title');
    }

    /**
     * Сверка непубличного поколения Tasks с текущими разрешёнными задачами.
     * @return array{written:int,removed:int,unchanged:int,next:?string}
     */
    public function reconcileSearchMetadataDraftPage(int $actor, int $generation, ?string $after = null): array
    {
        $db = $this->database();
        return WorkspaceSearchDraftStorage::reconcilePage($db, $actor, 'tasks', $generation,
            fn (string $uid): string => WorkspaceSearchDraftStorage::writeMetadata(
                $db, $actor, 'tasks', $generation, $uid, $this->searchDraftTitle($actor, $uid)), $after);
    }

    /** Один шаг непубличного перестроения; транзакцией управляет вызывающая сторона. */
    public function advanceSearchMetadataDraft(int $actor, int $generation, array $state, bool $restart = false): array
    {
        $db = $this->database();
        $source = ORM::fromTable($db, 'tasks', 's', 's.id')
            ->where('s.user_id', '=', $actor)->where('s.is_deleted', '=', 0)->where('s.archived_at', 'IS', null);
        return WorkspaceSearchDraftStorage::advanceDraft($db, $actor, 'tasks', $generation, $state, $source,
            fn (int $after, int $through): array => $this->saveSearchDraftPage($actor, $generation, $after, through: $through),
            fn (?string $after): array => $this->reconcileSearchMetadataDraftPage($actor, $generation, $after), $restart);
    }

    /** Полная сверка черновика без публикации или изменения источника.
     * @return array{status:string,revision:?int}
     */
    public function verifySearchMetadataDraftSnapshotWithRevision(int $actor, int $generation): array
    {
        $db = $this->database();
        return WorkspaceSearchDraftStorage::verifySnapshotWithRevision($db, $actor, 'tasks', $generation,
            fn (): string => $this->verifySearchDraftPages($actor, $generation));
    }

    /** Операторская публикация не переключает прямой поиск. */
    public function publishSearchMetadataDraft(int $actor, int $generation): string
    {
        return WorkspaceSearchDraftStorage::publishDraft($this->database(), $actor, 'tasks', $generation,
            fn (): string => $this->verifySearchDraftPages($actor, $generation), $this->searchEntitlements);
    }

    private function verifySearchDraftPages(int $actor, int $generation): string
    {
        return WorkspaceSearchDraftStorage::verifyMetadataPages($this->database(), $actor, 'tasks', $generation,
            $this->searchMetadata($actor, 't.id', 't.uid', 't.title'), 't', 'title', self::isFocusedUid(...));
    }

    private function searchDraftTitle(int $actor, string $uid): ?string
    {
        if (!self::isFocusedUid($uid)) {
            return null;
        }
        $row = $this->searchMetadata($actor, 't.uid', 't.title')
            ->where('t.uid', '=', $uid)->firstRowForUpdate();
        // В проекции UID сравнивается побайтно, независимо от collation источника.
        return $row !== null && $row['uid'] === $uid ? $row['title'] : null;
    }

    private function searchMetadata(int $actor, string ...$columns): ORM
    {
        return ORM::fromTable($this->database(), 'tasks', 't', ...$columns)
            ->where('t.user_id', '=', $actor)->where('t.is_deleted', '=', 0)->where('t.archived_at', 'IS', null);
    }

    private static function isFocusedUid(mixed $uid): bool
    {
        return is_string($uid) && preg_match('/^[a-f0-9]{32}$/D', $uid) === 1;
    }

    private function requireAccess(int $userId): void
    {
        if ($userId <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }
        (new PermissionService($this->database()))->requirePermission($userId, 'tasks.use');
    }

    private function normalizeQuery(string $query): string
    {
        $query = trim($query);
        if (mb_strlen($query) > 190) {
            throw new InvalidArgumentException('Слишком длинный поисковый запрос');
        }
        return $query;
    }

    private function normalizeUid(string $uid): string
    {
        $uid = trim($uid);
        if ($uid === '' || strlen($uid) > 64) {
            throw new InvalidArgumentException('Некорректный идентификатор задачи');
        }
        return $uid;
    }

    /** @param array<string,mixed> $row @return array{uid:string,title:string,subtitle:string,href:string} */
    private function target(array $row): array
    {
        $status = match ((string) ($row['status'] ?? '')) {
            'completed' => 'Выполнена',
            'in_progress' => 'В работе',
            'review' => 'На проверке',
            'studying' => 'Изучение',
            default => 'Ожидает',
        };
        $due = trim((string) ($row['due_date'] ?? ''));
        $subtitle = $due !== '' ? $status . ' · срок ' . $due : $status;

        return [
            'uid' => (string) $row['uid'],
            'title' => (string) $row['title'],
            'subtitle' => $subtitle,
            'href' => '/tasks/',
        ];
    }
}
