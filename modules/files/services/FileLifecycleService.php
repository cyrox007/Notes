<?php

declare(strict_types=1);

namespace App\Services;

use Core\DatabaseManager;
use Core\ModuleRuntimeLoader;
use Core\MutationCommandStore;
use Core\ORM;
use Core\WorkspaceSearchDraftStorage;
use App\Services\Notifications\DatabaseNotificationStore;
use App\Services\Notifications\NotificationEvent;
use App\Services\Notifications\NotificationService;
use DomainException;
use InvalidArgumentException;
use Throwable;

final class FileLifecycleService
{
    private DatabaseManager $db;

    public function __construct(?DatabaseManager $db = null)
    {
        $this->db = $db ?? DatabaseManager::getInstance();
    }

    /** Запись уже перенесённого файла и события в одной транзакции. */
    public function registerUploadedFile(array $file, ?string $commandId = null): array
    {
        $actor = (int) $file['user_id'];
        $path = $this->resolveStoredPath((string) $file['path']);
        if ($path === null || !is_file($path) || filesize($path) !== (int) $file['size']) {
            throw new \RuntimeException('Загруженный файл отсутствует или записан не полностью');
        }
        $commands = new MutationCommandStore();
        $fingerprint = null;
        if ($commandId !== null) {
            $hash = hash_file('sha256', $path);
            if ($hash === false) throw new \RuntimeException('Не удалось проверить содержимое файла');
            $payload = $file;
            unset($payload['uid'], $payload['path']);
            $fingerprint = $commands->requestHash($payload + ['content_sha256' => $hash]);
        }

        return (new AccountStateTransaction($this->db))->run([$actor], function () use ($file, $actor, $commandId, $commands, $fingerprint): array {
            WorkspaceSearchDraftStorage::lockState($this->db, $actor, 'files', requireIndexAccess: true);
            $folder = $file['parent_id'] === null ? null : $this->ownedUploadFolder($actor, (int) $file['parent_id'], true);
            $receipt = null;
            if ($commandId !== null) {
                $receipt = $commands->acquire($this->db, 'user:' . $actor, $commandId, 'files',
                    'files.upload', 'file', 'new', $fingerprint);
                if (!$receipt['owner']) {
                    $stored = $commands->storedResponse($receipt['record']);
                    $this->assertExistingUpload($actor, (string) $stored['uid'], $folder, true);
                    return ['id' => (int) $stored['id'], 'uid' => (string) $stored['uid'], 'replayed' => true];
                }
            }

            ORM::insertRow($this->db, 'user_files', $file);
            $id = (int) $this->db->lastInsertId();
            if ($id < 1) throw new \RuntimeException('Созданному файлу не назначен идентификатор');
            WorkspaceSearchDraftStorage::advanceRevision($this->db, $actor, 'files');
            if ($folder !== null) $this->publishUpload($actor, (string) $folder['uid'], (string) $file['uid']);
            $result = ['id' => $id, 'uid' => (string) $file['uid'], 'replayed' => false];
            if ($receipt !== null) {
                $commands->complete($this->db, (int) $receipt['record']['id'], $receipt['token'],
                    MutationCommandStore::STATUS_APPLIED, $result, null);
            }
            return $result;
        });
    }

    /** Переименование личного объекта под тем же барьером, что и перестроение поиска. */
    public function renamePersonalItem(int $actor, int $fileId, string $name): void
    {
        if ($actor <= 0 || $fileId <= 0 || trim($name) === '' || mb_strlen($name) > 190) {
            throw new InvalidArgumentException('Неверные данные');
        }
        (new AccountStateTransaction($this->db))->run([$actor], function () use ($actor, $fileId, $name): void {
            WorkspaceSearchDraftStorage::lockState($this->db, $actor, 'files', requireIndexAccess: true);
            $query = ORM::fromTable($this->db, 'user_files', 'f', 'f.id', 'f.uid', 'f.name', 'f.type', 'f.is_deleted')
                ->where('f.id', '=', $fileId)->where('f.user_id', '=', $actor);
            $row = $query->firstRowForUpdate();
            if ($row === null) {
                throw new DomainException('Файл не найден', 404);
            }
            if ($row['name'] === $name) {
                return;
            }
            if ($query->updateMatchingRows(['name' => $name]) !== 1) {
                throw new \RuntimeException('Не удалось переименовать файл');
            }
            if ((int) $row['is_deleted'] === 0 && $row['type'] !== 'folder' && $row['uid'] !== null) {
                WorkspaceSearchDraftStorage::advanceRevision($this->db, $actor, 'files');
            }
        });
    }

    public function automationFolders(int $actor, string $query, int $offset): array
    {
        (new PermissionService($this->db))->requirePermission($actor,'files.use');
        $rows = ORM::fromTable($this->db,'user_files','f','f.uid','f.name AS title','f.id','f.parent_id','f.user_id')
            ->where('f.user_id','=',$actor)->where('f.type','=','folder')->where('f.is_deleted','=',0);
        if ($query !== '') $rows->whereContainsLiteral('f.name',$query);
        $ancestors = new FileShareService($this->db);
        return array_map(static function (array $row) use ($ancestors): ?array {
            if (preg_match('/^[a-f0-9]{64}$/D',(string)$row['uid']) !== 1) return null;
            try { $ancestors->assertActiveAncestors($row); }
            catch (DomainException $error) { if ($error->getCode() === 404) return null; throw $error; }
            return ['uid'=>$row['uid'],'title'=>$row['title']];
        },$rows->orderBy('f.id','DESC')->offset($offset)->limit(51)->rows());
    }

    /** Проверяем личную папку, включая цепочку родителей. */
    public function automationFolder(int $actor, string $uid, bool $lock = true): array
    {
        (new PermissionService($this->db))->requirePermission($actor, 'files.use');
        return $this->ownedUploadFolder($actor, $uid, $lock);
    }

    public function assertUploadedSource(int $actor, string $folderUid, string $fileUid, bool $lock = true): void
    {
        $folder = $this->automationFolder($actor, $folderUid, $lock);
        $this->assertExistingUpload($actor, $fileUid, $folder, $lock);
    }

    private function ownedUploadFolder(int $actor, int|string $identifier, bool $lock): array
    {
        $column = is_int($identifier) ? 'id' : 'uid';
        $folder = $this->db->fetchOne(
            "SELECT id,uid,parent_id,user_id FROM user_files WHERE $column=:identifier
                AND user_id=:owner AND type='folder' AND is_deleted=0 LIMIT 1" . ($lock ? ' FOR UPDATE' : ''),
            [':identifier' => $identifier, ':owner' => $actor]
        );
        if ($folder === null) throw new DomainException('Личная папка недоступна', 404);
        (new FileShareService($this->db))->assertActiveAncestors($folder, $lock);
        return $folder;
    }

    private function assertExistingUpload(int $actor, string $uid, ?array $folder, bool $lock): void
    {
        $file = $this->db->fetchOne(
            "SELECT parent_id,path,size FROM user_files WHERE uid=:uid AND user_id=:owner
                AND type<>'folder' AND is_deleted=0 LIMIT 1" . ($lock ? ' FOR UPDATE' : ''),
            [':uid' => $uid, ':owner' => $actor]
        );
        if ($file === null || (int) ($file['parent_id'] ?? 0) !== (int) ($folder['id'] ?? 0)) {
            throw new DomainException('Загруженный файл недоступен', 404);
        }
        $path = $this->resolveStoredPath((string) $file['path']);
        if ($path === null || !is_file($path) || filesize($path) !== (int) $file['size']) {
            throw new DomainException('Загруженный файл недоступен', 404);
        }
    }

    private function publishUpload(int $actor, string $folderUid, string $fileUid): void
    {
        if (!class_exists(ModuleRuntimeLoader::class) || !ModuleRuntimeLoader::isBooted()) return;
        $rules = new AutomationRuleService($this->db, ModuleRuntimeLoader::getInstance());
        if (!$rules->hasFileUploadRule($actor, $folderUid)) return;
        $event = new NotificationEvent(
            'files.personal_uploaded', 1, 'files.personal_uploaded:' . $fileUid,
            'files', 'files.automation', NotificationEvent::IMPORTANCE_LOW,
            'Файл загружен', 'Зарегистрирована загрузка для правила автоматизации.', [$actor],
            ['folder_uid' => $folderUid, 'file_uid' => $fileUid]
        );
        (new NotificationService(new DatabaseNotificationStore($this->db)))->publish($event);
    }

    /**
     * Soft-delete a file or folder subtree first, then best-effort remove physical files.
     *
     * @return array{deleted_records:int,deleted_files:int,cleanup_failures:int}
     */
    public function softDeleteTree(int $userId, int $rootId): array
    {
        if ($userId <= 0 || $rootId <= 0) {
            throw new InvalidArgumentException('Некорректный идентификатор');
        }

        $this->db->beginTransaction();
        try {
            WorkspaceSearchDraftStorage::lockState($this->db, $userId, 'files', requireIndexAccess: true);
            $root = ORM::fromTable($this->db, 'user_files', 'f', 'f.id', 'f.parent_id', 'f.type', 'f.path')
                ->where('f.id', '=', $rootId)->where('f.user_id', '=', $userId)
                ->where('f.is_deleted', '=', 0)->firstRowForUpdate();
            if ($root === null) {
                throw new DomainException('Файл не найден', 404);
            }
            $rows = $this->collectSubtree($userId, $root);
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            foreach (array_chunk($ids, 200) as $chunk) {
                $params = [':user_id' => $userId];
                $placeholders = [];
                foreach ($chunk as $index => $id) {
                    $name = ':id_' . $index;
                    $placeholders[] = $name;
                    $params[$name] = $id;
                }

                $this->db->execute(
                    'UPDATE user_files SET is_deleted = 1, updated_at = CURRENT_TIMESTAMP '
                    . 'WHERE user_id = :user_id AND is_deleted = 0 AND id IN (' . implode(',', $placeholders) . ')',
                    $params
                );
            }
            // Папки не индексируются, но удаление дерева скрывает его файлы.
            if (array_filter($rows, static fn (array $row): bool => $row['type'] !== 'folder') !== []) {
                WorkspaceSearchDraftStorage::advanceRevision($this->db, $userId, 'files');
            }
            $this->db->endTransaction(true);
        } catch (Throwable $e) {
            $this->db->endTransaction(false);
            throw $e;
        }

        $deletedFiles = 0;
        $cleanupFailures = 0;
        foreach ($rows as $row) {
            if ((string) ($row['type'] ?? '') === 'folder' || empty($row['path'])) {
                continue;
            }

            $path = $this->resolveStoredPath((string) $row['path']);
            if ($path === null || !is_file($path)) {
                continue;
            }

            if (@unlink($path)) {
                $deletedFiles++;
                continue;
            }

            $cleanupFailures++;
            error_log('File Manager cleanup pending for path: ' . $path);
        }

        return [
            'deleted_records' => count($ids),
            'deleted_files' => $deletedFiles,
            'cleanup_failures' => $cleanupFailures,
        ];
    }

    /**
     * Compare DB metadata with File Manager physical storage.
     * Deleted leftovers can optionally be removed; active missing files are report-only.
     *
     * @return array{active_missing:list<int>,deleted_leftovers:list<int>,deleted_cleaned:int,blocked_paths:list<int>}
     */
    public function reconcile(bool $cleanupDeleted = false): array
    {
        $rows = $this->db->fetchAll(
            "SELECT id,path,is_deleted FROM user_files WHERE type <> 'folder' AND path IS NOT NULL AND path <> ''"
        );

        $activeMissing = [];
        $deletedLeftovers = [];
        $blockedPaths = [];
        $deletedCleaned = 0;

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $path = $this->resolveStoredPath((string) $row['path']);
            if ($path === null) {
                $blockedPaths[] = $id;
                continue;
            }

            $exists = is_file($path);
            if ((int) $row['is_deleted'] === 0) {
                if (!$exists) {
                    $activeMissing[] = $id;
                }
                continue;
            }

            if (!$exists) {
                continue;
            }

            $deletedLeftovers[] = $id;
            if ($cleanupDeleted && @unlink($path)) {
                $deletedCleaned++;
            }
        }

        return [
            'active_missing' => $activeMissing,
            'deleted_leftovers' => $deletedLeftovers,
            'deleted_cleaned' => $deletedCleaned,
            'blocked_paths' => $blockedPaths,
        ];
    }

    /** @param array<string,mixed> $root @return list<array<string,mixed>> */
    private function collectSubtree(int $userId, array $root): array
    {
        $rows = [$root];
        $frontier = [(int) $root['id']];
        $seen = [(int) $root['id'] => true];

        while ($frontier !== []) {
            $params = [':user_id' => $userId];
            $placeholders = [];
            foreach ($frontier as $index => $parentId) {
                $name = ':parent_' . $index;
                $placeholders[] = $name;
                $params[$name] = $parentId;
            }

            $children = $this->db->fetchAll(
                'SELECT id,parent_id,type,path FROM user_files '
                . 'WHERE user_id = :user_id AND is_deleted = 0 AND parent_id IN (' . implode(',', $placeholders) . ')',
                $params
            );

            $frontier = [];
            foreach ($children as $child) {
                $id = (int) $child['id'];
                if ($id <= 0 || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $rows[] = $child;
                // The schema does not constrain parent_id to folders. Traverse every
                // child id so legacy or malformed descendants cannot stay active.
                $frontier[] = $id;
            }
        }

        return $rows;
    }

    private function resolveStoredPath(string $storedPath): ?string
    {
        $candidate = $this->isAbsolutePath($storedPath)
            ? $storedPath
            : rtrim(SITEPATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($storedPath, '/\\');

        $roots = [
            $this->privateStorageRoot(),
            rtrim(SITEPATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'file_manager',
        ];

        $managedRoot = null;
        foreach ($roots as $root) {
            if ($this->isPathWithin($candidate, $root)) {
                $managedRoot = $root;
                break;
            }
        }
        if ($managedRoot === null) {
            error_log('Blocked File Manager path outside storage roots: ' . $storedPath);
            return null;
        }

        $realPath = realpath($candidate);
        if ($realPath === false) {
            // The path may legitimately be missing during reconciliation. Lexical root
            // validation above is sufficient because no filesystem action will occur.
            return $candidate;
        }

        $realRoot = realpath($managedRoot);
        if ($realRoot === false || !$this->isPathWithin($realPath, $realRoot)) {
            error_log('Blocked File Manager symlink/path escape: ' . $storedPath);
            return null;
        }

        return $realPath;
    }

    private function privateStorageRoot(): string
    {
        $configured = getenv('PRIVATE_STORAGE_PATH');
        $root = is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : dirname(SITEPATH) . DIRECTORY_SEPARATOR . 'notes-private-storage';
        return rtrim($root, DIRECTORY_SEPARATOR);
    }

    private function isPathWithin(string $candidate, string $root): bool
    {
        $candidate = $this->normalizePath($candidate);
        $root = rtrim($this->normalizePath($root), '/');
        return $candidate === $root || str_starts_with($candidate, $root . '/');
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $parts = [];
        foreach (explode('/', $normalized) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        $prefix = str_starts_with($normalized, '/') ? '/' : '';
        if (preg_match('/^[A-Za-z]:\//', $normalized) === 1 && $parts !== []) {
            $prefix = '';
        }
        return $prefix . implode('/', $parts);
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
