<?php

declare(strict_types=1);

namespace Modules\Notes;

require_once dirname(__DIR__, 2) . '/core/WorkspaceSearchDraftStorage.php';

use App\Services\PermissionService;
use Core\DatabaseManager;
use Core\ModuleEntitlementResolver;
use Core\ORM;
use Core\WorkspaceCalendarLinkTargetProvider;
use Core\WorkspaceSearchProvider;
use Core\WorkspaceSearchDraftStorage;
use DomainException;
use InvalidArgumentException;

final class NotesCalendarLinkProvider implements WorkspaceCalendarLinkTargetProvider, WorkspaceSearchProvider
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
            $where .= ' AND notename LIKE :query';
            $params[':query'] = '%' . $query . '%';
        }

        $rows = $this->database()->fetchAll(
            'SELECT uid,notename,updated_note FROM notes WHERE ' . $where
            . ' ORDER BY updated_note DESC, id DESC LIMIT ' . $limit,
            $params
        );
        return array_values(array_map(fn (array $row): array => $this->target($row), $rows));
    }

    public function resolveCalendarLinkTarget(int $userId, string $uid): array
    {
        $targets = $this->resolveCalendarLinkTargets($userId, [$uid]);
        return $targets[trim($uid)] ?? throw new DomainException('Заметка не найдена или недоступна', 404);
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
                "SELECT requested.requested_uid,target.uid,target.notename,target.updated_note
                 FROM notes target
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
            throw new InvalidArgumentException('Некорректный запрос поиска заметок');
        }
        $this->requireAccess($actor);
        $rows = $this->usePublishedSearchIndex ? $this->indexedSearchCandidates($actor, $query, $limit) : null;
        $rows ??= $this->searchMetadata($actor, 'n.uid')->whereContainsLiteral('n.notename', $query)
            ->orderBy('n.id', 'DESC')->limit($limit)->rows();
        if ($this->usePublishedSearchIndex) {
            $this->requireAccess($actor);
        }
        return array_column($rows, 'uid');
    }

    private function indexedSearchCandidates(int $actor, string $query, int $limit): ?array
    {
        $db = $this->database();
        return WorkspaceSearchDraftStorage::indexedCandidates($db, $actor, 'notes', $query, self::MAX_CANDIDATES,
            static fn (mixed $uid): bool => is_string($uid) && preg_match('/^[\x21-\x7e]{1,64}$/D', $uid) === 1,
            function (array $uids) use ($actor, $query, $limit): ?array {
                $rows = $this->searchMetadata($actor, 'n.uid')->whereContainsLiteral('n.notename', $query)
                    ->whereGroup(static function (ORM $matches) use ($uids): void {
                        foreach ($uids as $uid) $matches->whereOR('n.uid', '=', $uid);
                    })->orderBy('n.id', 'DESC')->limit(count($uids))->rows();
                // Исходная БД сравнивает UID без учёта регистра. Проверяем весь малый набор побайтно до LIMIT.
                if (count($rows) !== count($uids)) {
                    return null;
                }
                foreach ($rows as $row) {
                    if (!in_array($row['uid'], $uids, true)) return null;
                }
                return array_slice($rows, 0, $limit);
            }, static fn (): bool => (int) $db->fetchValue("SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND COLLATION_NAME='utf8mb4_unicode_ci'
                AND ((TABLE_NAME='notes' AND COLUMN_NAME='notename')
                    OR (TABLE_NAME='workspace_search_metadata' AND COLUMN_NAME='title'))") === 2);
    }

    public function resolveSearchResults(int $actor, array $uids): array
    {
        if (!array_is_list($uids) || count($uids) > self::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Некорректный пакет поиска заметок');
        }
        $this->requireAccess($actor);
        if ($uids === []) return [];
        foreach ($uids as $uid) {
            if (!is_string($uid)) throw new InvalidArgumentException('Некорректный идентификатор заметки');
            $this->normalizeUid($uid);
        }
        $uids = array_fill_keys($uids, true);
        $rows = $this->searchMetadata($actor, 'n.uid', 'n.notename')->whereGroup(
            static function (ORM $matches) use ($uids): void {
                foreach (array_keys($uids) as $uid) $matches->whereOR('n.uid', '=', (string) $uid);
            }
        )->limit(self::MAX_CANDIDATES)->rows();
        $result = [];
        foreach ($rows as $row) {
            // Search candidates are canonical current UIDs, not arbitrary Calendar links.
            if (!isset($uids[$row['uid']])) continue;
            $target = $this->target($row);
            unset($target['subtitle']);
            $result[$target['uid']] = $target;
        }
        return $result;
    }

    /**
     * Источник непубличного черновика Notes. Только UID и исходный заголовок,
     * без содержимого, вложений и чужих/удалённых заметок.
     * Права и исходные строки удерживаются до завершения транзакции вызывающего
     * кода; обычный SELECT из прежнего снимка для подготовки индекса непригоден.
     * @return list<array{id:int|string,uid:string,notename:string}>
     */
    public function readSearchDraftPage(int $actor, int $after = 0, int $limit = self::MAX_CANDIDATES, ?int $through = null): array
    {
        if ($after < 0 || $limit < 1 || $limit > self::MAX_CANDIDATES || ($through !== null && $through < $after)) {
            throw new InvalidArgumentException('Некорректная страница черновика Notes');
        }
        $db = $this->database();
        (new PermissionService($db))->lockGrantsForUser($actor, 'notes.use');
        $query = $this->searchMetadata($actor, 'n.id', 'n.uid', 'n.notename')->where('n.id', '>', $after);
        if ($through !== null) {
            $query->where('n.id', '<=', $through);
        }
        return $query->orderBy('n.id', 'ASC')->limit($limit)->rowsForUpdate();
    }

    /**
     * Один шаг наполнения непубличного поколения. Курсор сохраняется только
     * после коммита вызывающей стороны; повтор страницы безопасен.
     * Обратный проход удаления и публикация в эту операцию не входят.
     * @return array{written:int,unchanged:int,next:?int}
     */
    public function saveSearchDraftPage(int $actor, int $generation, int $after = 0, int $limit = self::MAX_CANDIDATES, ?int $through = null): array
    {
        if ($generation < 1 || $after < 0 || $limit < 1 || $limit > self::MAX_CANDIDATES || ($through !== null && $through < $after)) {
            throw new InvalidArgumentException('Некорректная страница сохранения черновика Notes');
        }
        $db = $this->database();
        WorkspaceSearchDraftStorage::lockDraftGeneration($db, $actor, 'notes', $generation);
        $rows = $this->readSearchDraftPage($actor, $after, $limit, $through);
        foreach ($rows as $row) {
            if (preg_match('/^[\x21-\x7e]{1,64}$/D', $row['uid']) !== 1) {
                throw new InvalidArgumentException('Некорректный UID источника Notes');
            }
        }
        $result = ['written' => 0, 'unchanged' => 0, 'next' => null];
        foreach ($rows as $row) {
            $result[WorkspaceSearchDraftStorage::writeMetadata($db, $actor, 'notes', $generation,
                $row['uid'], $row['notename'])]++;
        }
        if ($result['written'] > 0) {
            WorkspaceSearchDraftStorage::advanceRevision($db, $actor, 'notes');
        }
        if (count($rows) === $limit) {
            $result['next'] = (int) $rows[array_key_last($rows)]['id'];
        }
        return $result;
    }

    /**
     * Сверка сохранённых UID, включая исчезнувшие из исходной таблицы заметки.
     * Соседние поколения, чужие записи и текущая поисковая выдача не меняются.
     * @return array{written:int,removed:int,unchanged:int,next:?string}
     */
    public function reconcileSearchMetadataDraftPage(int $actor, int $generation, ?string $after = null): array
    {
        $db = $this->database();
        return WorkspaceSearchDraftStorage::reconcilePage($db, $actor, 'notes', $generation,
            fn (string $uid): string => WorkspaceSearchDraftStorage::writeMetadata(
                $db, $actor, 'notes', $generation, $uid, $this->searchDraftTitle($actor, $uid)), $after);
    }

    /** Один шаг операторского перестроения; полная сверка выполняется вне транзакции записи. */
    public function advanceSearchMetadataDraft(int $actor, int $generation, array $state, bool $restart = false): array
    {
        $db = $this->database();
        $source = ORM::fromTable($db, 'notes', 's', 's.id')->where('s.user_id', '=', $actor)->where('s.is_deleted', '=', 0);
        return WorkspaceSearchDraftStorage::advanceDraft($db, $actor, 'notes', $generation, $state, $source,
            fn (int $after, int $through): array => $this->saveSearchDraftPage($actor, $generation, $after, through: $through),
            fn (?string $after): array => $this->reconcileSearchMetadataDraftPage($actor, $generation, $after), $restart);
    }

    /** Полная сверка непубличного поколения; не меняет источник, индекс или указатель.
     * @return array{status:string,revision:?int}
     */
    public function verifySearchMetadataDraftSnapshotWithRevision(int $actor, int $generation): array
    {
        $db = $this->database();
        return WorkspaceSearchDraftStorage::verifySnapshotWithRevision($db, $actor, 'notes', $generation,
            fn (): string => $this->verifySearchDraftPages($actor, $generation));
    }

    /** Явная операторская публикация, не переключающая штатный поиск. */
    public function publishSearchMetadataDraft(int $actor, int $generation): string
    {
        return WorkspaceSearchDraftStorage::publishDraft($this->database(), $actor, 'notes', $generation,
            fn (): string => $this->verifySearchDraftPages($actor, $generation), $this->searchEntitlements);
    }

    private function verifySearchDraftPages(int $actor, int $generation): string
    {
        $source = $this->searchMetadata($actor, 'n.id', 'n.uid', 'n.notename');
        $draft = ORM::fromTable($this->database(), 'workspace_search_metadata', 'i',
            'i.resource_uid', 'i.title', 'i.source_fingerprint')
            ->where('i.owner_user_id', '=', $actor)->where('i.module_id', '=', 'notes')
            ->where('i.generation', '=', $generation);
        $sourceCount = $source->count();
        $draftCount = $draft->count();
        if (max($sourceCount, $draftCount) > WorkspaceSearchDraftStorage::VERIFY_SNAPSHOT_LIMIT) {
            return 'too_large';
        }
        if ($sourceCount !== $draftCount) {
            return 'different';
        }
        // ID-курсор не зависит от различий collation UID источника и индекса.
        $after = 0;
        $checked = 0;
        while ($checked < $sourceCount) {
            $rows = (clone $source)->where('n.id', '>', $after)->orderBy('n.id', 'ASC')
                ->limit(WorkspaceSearchDraftStorage::VERIFY_PAGE_LIMIT)->rows();
            if ($rows === []) return 'different';
            $uids = array_column($rows, 'uid');
            foreach ($uids as $uid) {
                if (preg_match('/^[\x21-\x7e]{1,64}$/D', $uid) !== 1) return 'different';
            }
            $indexed = array_column((clone $draft)->whereGroup(static function (ORM $matches) use ($uids): void {
                foreach ($uids as $uid) $matches->whereOR('i.resource_uid', '=', $uid);
            })->limit(count($uids))->rows(), null, 'resource_uid');
            foreach ($rows as $row) {
                $uid = $row['uid'];
                $entry = $indexed[$uid] ?? null;
                if ($entry === null || $entry['resource_uid'] !== $uid || $entry['title'] !== $row['notename']
                    || !hash_equals(WorkspaceSearchDraftStorage::fingerprint($uid, $row['notename']), $entry['source_fingerprint'])) {
                    return 'different';
                }
            }
            $checked += count($rows);
            $after = (int) $rows[array_key_last($rows)]['id'];
        }
        // Равные количества и точное соответствие каждого уникального UID исключают лишние строки.
        return $checked === $sourceCount ? 'matched' : 'different';
    }

    private function searchDraftTitle(int $actor, string $uid): ?string
    {
        if (preg_match('/^[\x21-\x7e]{1,64}$/D', $uid) !== 1) {
            return null;
        }
        $row = $this->searchMetadata($actor, 'n.uid', 'n.notename')
            ->where('n.uid', '=', $uid)->firstRowForUpdate();
        // Исходная таблица сравнивает UID без учёта регистра, индекс — побайтно.
        return $row !== null && $row['uid'] === $uid ? $row['notename'] : null;
    }

    private function searchMetadata(int $actor, string ...$columns): ORM
    {
        return ORM::fromTable($this->database(), 'notes', 'n', ...$columns)
            ->where('n.user_id', '=', $actor)->where('n.is_deleted', '=', 0);
    }

    private function requireAccess(int $userId): void
    {
        if ($userId <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }
        (new PermissionService($this->database()))->requirePermission($userId, 'notes.use');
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
            throw new InvalidArgumentException('Некорректный идентификатор заметки');
        }
        return $uid;
    }

    /** @param array<string,mixed> $row @return array{uid:string,title:string,subtitle:string,href:string} */
    private function target(array $row): array
    {
        $uid = (string) $row['uid'];
        $title = trim((string) ($row['notename'] ?? ''));
        return [
            'uid' => $uid,
            'title' => $title !== '' ? $title : 'Без названия',
            'subtitle' => 'Заметка',
            'href' => '/notes/' . rawurlencode($uid) . '/edit',
        ];
    }
}
