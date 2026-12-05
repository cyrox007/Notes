<?php

declare(strict_types=1);

namespace Modules\Files;

use App\Services\PermissionService;
use Core\DatabaseManager;
use Core\RouteTemplate;
use App\Services\FileShareService;
use App\Services\Files\FileDownloadStream;
use App\Services\Files\FileSpaceAccessService;
use App\Services\Files\FileSpaceTransferService;
use Core\WorkspaceCalendarLinkTargetProvider;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

final class FilesCalendarLinkProvider implements WorkspaceCalendarLinkTargetProvider
{
    public function __construct(private ?DatabaseManager $db = null, private readonly bool $exactFileHref = false,
        private readonly bool $boardAttachments = false)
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
        $where = "user_id = :user_id AND is_deleted = 0 AND type <> 'folder' AND uid IS NOT NULL";
        if ($query !== '') {
            $where .= ' AND (name LIKE :name_search OR extension LIKE :extension_search)';
            $params[':name_search'] = $params[':extension_search'] = '%' . $query . '%';
        }

        $rows = $this->database()->fetchAll(
            'SELECT uid,name,extension,size FROM user_files WHERE ' . $where
            . ' ORDER BY updated_at DESC, id DESC LIMIT ' . $limit,
            $params
        );
        if ($this->exactFileHref || $this->boardAttachments) {
            return array_values($this->resolveCalendarLinkTargets($userId, array_column($rows, 'uid')));
        }
        return array_values(array_map(fn (array $row): array => $this->target($row), $rows));
    }

    public function resolveCalendarLinkTarget(int $userId, string $uid): array
    {
        $targets = $this->resolveCalendarLinkTargets($userId, [$uid]);
        return $targets[trim($uid)] ?? throw new DomainException('Файл не найден или недоступен', 404);
    }

    public function resolveCalendarLinkTargets(int $userId, array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $this->requireAccess($userId);
        $uids = array_values(array_unique(array_map($this->normalizeUid(...), $uids)));
        $targets = [];
        if ($this->boardAttachments) {
            $global = array_values(array_filter($uids, static fn (string $uid): bool => str_starts_with($uid, 'global:')));
            $uids = array_values(array_diff($uids, $global));
            if ($global !== []) $targets = $this->globalBoardTargets($userId, $global);
        }
        $detail = $this->exactFileHref ? ',target.id,target.user_id,target.parent_id,target.path' : '';
        if ($this->boardAttachments) $detail .= ',target.mime_type';
        $ancestors = $this->exactFileHref ? new FileShareService($this->database()) : null;
        foreach (array_chunk($uids, 100) as $batch) {
            // Сохраняем запрошенный UID и сравнение по collation таблицы:
            // возвращённый канонический UID может отличаться регистром.
            $requested = implode(' UNION ALL ', array_fill(0, count($batch), 'SELECT ? AS requested_uid'));
            $rows = $this->database()->fetchAll(
                "SELECT requested.requested_uid,target.uid,target.name,target.extension,target.size{$detail}
                 FROM user_files target
                 JOIN (" . $requested . ") requested
                   ON target.uid = CONVERT(requested.requested_uid USING utf8mb4) COLLATE utf8mb4_unicode_ci
                 WHERE target.user_id = ? AND target.is_deleted = 0 AND target.type <> 'folder'",
                [...$batch, $userId]
            );
            foreach ($rows as $row) {
                if ($ancestors !== null) {
                    if (empty($row['path'])) continue;
                    try { $ancestors->assertActiveAncestors($row); }
                    catch (DomainException) { continue; }
                }
                $target = $this->target($row);
                if ($ancestors !== null) $target['href'] = RouteTemplate::normalize('/files/get/' . (int) $row['id']);
                if ($this->boardAttachments && FileDownloadStream::supportsRasterPreview((string) $row['mime_type'], (int) $row['size'])) {
                    $target['preview_href'] = $target['href'];
                }
                $targets[(string) $row['requested_uid']] = $target;
            }
        }
        return $targets;
    }

    private function globalBoardTargets(int $userId, array $references): array
    {
        $db = $this->database();
        $service = new FileSpaceTransferService($db, new FileSpaceAccessService($db));
        $items = [];
        foreach ($references as $ref) {
            if (preg_match('/^global:([1-9][0-9]{0,17})$/D', $ref, $match) !== 1) continue;
            $id = (int) $match[1];
            try { $file = $service->download($userId, $id); }
            catch (DomainException) { continue; }
            catch (RuntimeException) {
                error_log('Не удалось разрешить общее вложение Notes Files');
                continue;
            }
            $href = RouteTemplate::normalize('/files/spaces/global/download/' . $id);
            $target = ['uid'=>$ref, 'title'=>$file['name'], 'subtitle'=>$this->formatBytes($file['size']), 'href'=>$href];
            if (FileDownloadStream::supportsRasterPreview($file['mime_type'], $file['size'])) $target['preview_href'] = $href . '?preview=1';
            $items[$ref] = $target;
        }
        return $items;
    }

    private function requireAccess(int $userId): void
    {
        if ($userId <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }
        (new PermissionService($this->database()))->requirePermission($userId, 'files.use');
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
            throw new InvalidArgumentException('Некорректный идентификатор файла');
        }
        return $uid;
    }

    /** @param array<string,mixed> $row @return array{uid:string,title:string,subtitle:string,href:string} */
    private function target(array $row): array
    {
        $extension = strtoupper(trim((string) ($row['extension'] ?? '')));
        $size = max(0, (int) ($row['size'] ?? 0));
        $subtitle = trim(($extension !== '' ? $extension . ' · ' : '') . $this->formatBytes($size));
        return [
            'uid' => (string) $row['uid'],
            'title' => (string) $row['name'],
            'subtitle' => $subtitle !== '' ? $subtitle : 'Файл',
            'href' => '/files/',
        ];
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' Б';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' КБ';
        }
        if ($bytes < 1073741824) {
            return round($bytes / 1048576, 1) . ' МБ';
        }
        return round($bytes / 1073741824, 1) . ' ГБ';
    }
}
