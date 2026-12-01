<?php

declare(strict_types=1);

namespace Modules\Notes;

use App\Services\PermissionService;
use Core\DatabaseManager;
use Core\WorkspaceCalendarLinkTargetProvider;
use DomainException;
use InvalidArgumentException;

final class NotesCalendarLinkProvider implements WorkspaceCalendarLinkTargetProvider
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
