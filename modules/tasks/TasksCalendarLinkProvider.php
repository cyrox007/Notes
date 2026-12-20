<?php

declare(strict_types=1);

namespace Modules\Tasks;

use App\Services\PermissionService;
use Core\DatabaseManager;
use Core\ORM;
use Core\RouteTemplate;
use Core\WorkspaceCalendarLinkTargetProvider;
use Core\WorkspaceSearchProvider;
use DomainException;
use InvalidArgumentException;

final class TasksCalendarLinkProvider implements WorkspaceCalendarLinkTargetProvider, WorkspaceSearchProvider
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
        return array_column($this->searchMetadata($actor, 't.uid')->whereContainsLiteral('t.title', $query)
            ->orderBy('t.id', 'DESC')->limit($limit)->rows(), 'uid');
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
