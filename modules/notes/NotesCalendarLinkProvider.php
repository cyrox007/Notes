<?php

declare(strict_types=1);

namespace Modules\Notes;

use App\Services\PermissionService;
use Core\DatabaseManager;
use Core\ORM;
use Core\WorkspaceCalendarLinkTargetProvider;
use Core\WorkspaceSearchProvider;
use DomainException;
use InvalidArgumentException;

final class NotesCalendarLinkProvider implements WorkspaceCalendarLinkTargetProvider, WorkspaceSearchProvider
{
    public function __construct(private ?DatabaseManager $db = null)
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
        return array_column($this->searchMetadata($actor, 'n.uid')->whereContainsLiteral('n.notename', $query)
            ->orderBy('n.id', 'DESC')->limit($limit)->rows(), 'uid');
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
    public function readSearchDraftPage(int $actor, int $after = 0, int $limit = self::MAX_CANDIDATES): array
    {
        if ($after < 0 || $limit < 1 || $limit > self::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Некорректная страница черновика Notes');
        }
        $db = $this->database();
        (new PermissionService($db))->lockGrantsForUser($actor, 'notes.use');
        return $this->searchMetadata($actor, 'n.id', 'n.uid', 'n.notename')
            ->where('n.id', '>', $after)->orderBy('n.id', 'ASC')->limit($limit)->rowsForUpdate();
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
