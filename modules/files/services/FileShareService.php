<?php

declare(strict_types=1);

namespace App\Services;

use Core\DatabaseManager;
use Core\ORM;
use Core\RouteTemplate;
use Core\WorkspaceSearchProvider;
use Core\WorkspaceSearchDraftStorage;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

final class FileShareService
{
    public function __construct(private ?DatabaseManager $database = null)
    {
    }

    /** @return array<string,mixed> */
    public function create(int $userId, string $uid, ?string $expiresAt = null): array
    {
        $this->requireSharePermission($userId);
        $item = $this->ownedItem($userId, $uid);
        $expiresAt = $this->normalizeExpiry($expiresAt);

        if ((string) $item['type'] !== 'folder') {
            $path = $this->resolveStoredPath((string) ($item['path'] ?? ''));
            if ($path === null || !is_file($path) || !is_readable($path)) {
                throw new RuntimeException('Файл отсутствует в защищённом хранилище');
            }
        }

        if ($expiresAt === null) {
            $existing = $this->db()->fetchOne(
                'SELECT id,share_token,expires_at,created_at FROM file_shares '
                . 'WHERE file_id = :file_id AND owner_user_id = :owner_user_id '
                . 'AND is_active = 1 AND expires_at IS NULL ORDER BY id DESC LIMIT 1',
                [':file_id' => (int) $item['id'], ':owner_user_id' => $userId]
            );
            if ($existing) {
                return $this->sharePayload($existing, $item);
            }
        }

        $token = bin2hex(random_bytes(32));
        $createdAt = date('Y-m-d H:i:s');
        $this->db()->execute(
            'INSERT INTO file_shares (file_id,owner_user_id,share_token,expires_at,created_at,is_active) '
            . 'VALUES (:file_id,:owner_user_id,:share_token,:expires_at,:created_at,1)',
            [
                ':file_id' => (int) $item['id'],
                ':owner_user_id' => $userId,
                ':share_token' => $token,
                ':expires_at' => $expiresAt,
                ':created_at' => $createdAt,
            ]
        );

        $row = $this->db()->fetchOne(
            'SELECT id,share_token,expires_at,created_at FROM file_shares WHERE share_token = :token LIMIT 1',
            [':token' => $token]
        );
        if (!$row) {
            throw new RuntimeException('Не удалось сохранить публичную ссылку');
        }
        return $this->sharePayload($row, $item);
    }

    public const OWNER_SHARE_PAGE_SIZE = 50;

    /** @return list<array<string,mixed>> */
    public function listOwnerShares(int $userId, int $page = 1): array
    {
        $this->requireFilesUse($userId);
        $offset = (max(1, min($page, intdiv(PHP_INT_MAX, self::OWNER_SHARE_PAGE_SIZE))) - 1) * self::OWNER_SHARE_PAGE_SIZE;
        $rows = $this->db()->fetchAll(
            'SELECT fs.id,fs.share_token,fs.expires_at,fs.created_at,fs.is_active,'
            . 'uf.uid,uf.name,uf.extension,uf.type,uf.size,uf.is_deleted '
            . 'FROM file_shares fs INNER JOIN user_files uf ON uf.id = fs.file_id '
            . 'WHERE fs.owner_user_id = :owner_user_id '
            . 'ORDER BY fs.created_at DESC, fs.id DESC LIMIT ' . (self::OWNER_SHARE_PAGE_SIZE + 1)
            . ' OFFSET ' . $offset,
            [':owner_user_id' => $userId]
        );
        $now = time();
        foreach ($rows as &$row) {
            $expired = !empty($row['expires_at']) && strtotime((string) $row['expires_at']) < $now;
            $row['status'] = (int) $row['is_deleted'] === 1
                ? 'missing'
                : ((int) $row['is_active'] !== 1 ? 'revoked' : ($expired ? 'expired' : 'active'));
        }
        unset($row);
        return $rows;
    }

    public function revokeById(int $userId, int $shareId): void
    {
        $this->requireFilesUse($userId);
        if ($shareId <= 0) {
            throw new InvalidArgumentException('Некорректная ссылка');
        }
        $exists = $this->db()->fetchValue(
            'SELECT id FROM file_shares WHERE id = :id AND owner_user_id = :owner_user_id LIMIT 1',
            [':id' => $shareId, ':owner_user_id' => $userId]
        );
        if ($exists === null) {
            throw new DomainException('Ссылка не найдена', 404);
        }
        $this->db()->execute(
            'UPDATE file_shares SET is_active = 0 WHERE id = :id AND owner_user_id = :owner_user_id',
            [':id' => $shareId, ':owner_user_id' => $userId]
        );
    }

    public function revokeByUid(int $userId, string $uid): void
    {
        $this->requireFilesUse($userId);
        $item = $this->ownedItem($userId, $uid);
        $this->db()->execute(
            'UPDATE file_shares SET is_active = 0 WHERE file_id = :file_id AND owner_user_id = :owner_user_id AND is_active = 1',
            [':file_id' => (int) $item['id'], ':owner_user_id' => $userId]
        );
    }

    public function updateExpiry(int $userId, int $shareId, ?string $expiresAt): void
    {
        $this->requireSharePermission($userId);
        $expiresAt = $this->normalizeExpiry($expiresAt);
        $exists = $this->db()->fetchValue(
            'SELECT id FROM file_shares WHERE id = :id AND owner_user_id = :owner_user_id LIMIT 1',
            [':id' => $shareId, ':owner_user_id' => $userId]
        );
        if ($exists === null) {
            throw new DomainException('Ссылка не найдена', 404);
        }
        $this->db()->execute(
            'UPDATE file_shares SET expires_at = :expires_at WHERE id = :id AND owner_user_id = :owner_user_id',
            [':expires_at' => $expiresAt, ':id' => $shareId, ':owner_user_id' => $userId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function publishedProfileItems(int $ownerId, int $limit): array
    {
        if (!(new PermissionService($this->db()))->hasPermission($ownerId, 'files.use')) {
            return [];
        }
        $rows = $this->db()->fetchAll(
            "SELECT id,user_id,parent_id,uid,name,extension,type,size,updated_at FROM user_files
             WHERE user_id=:owner AND is_deleted=0 AND is_profile_public=1
               AND type<>'folder' AND uid IS NOT NULL
             ORDER BY updated_at DESC,id DESC LIMIT " . max(1, min(50, $limit)),
            [':owner' => $ownerId]
        );
        $result = [];
        foreach ($rows as $row) {
            try {
                $this->assertActiveAncestors($row);
            } catch (DomainException) {
                continue;
            }
            unset($row['id'], $row['user_id'], $row['parent_id']);
            $result[] = $row;
        }
        return $result;
    }

    /** @return array<string,mixed> */
    public function resolvePublishedFile(string $uid, int $viewerId): array
    {
        $this->requireFilesUse($viewerId);
        $file = $this->db()->fetchOne(
            "SELECT id,user_id,parent_id,uid,name,extension,type,mime_type,size,path FROM user_files
             WHERE uid=:uid AND is_deleted=0 AND is_profile_public=1 AND type<>'folder' LIMIT 1",
            [':uid' => $uid]
        );
        if (!$file || !(new PermissionService($this->db()))->hasPermission((int) $file['user_id'], 'files.use')) {
            throw new DomainException('Объект недоступен', 404);
        }
        $this->assertActiveAncestors($file);
        return $file;
    }

    /** @return array<string,mixed> */
    public function resolveRoot(string $token): array
    {
        $token = $this->normalizeToken($token);
        $row = $this->db()->fetchOne(
            'SELECT fs.id AS share_id,fs.share_token,fs.expires_at,fs.created_at,'
            . 'uf.id,uf.uid,uf.user_id,uf.parent_id,uf.name,uf.extension,uf.type,uf.mime_type,uf.size,uf.path '
            . 'FROM file_shares fs INNER JOIN user_files uf ON uf.id = fs.file_id AND uf.user_id = fs.owner_user_id '
            . 'WHERE fs.share_token = :token AND fs.is_active = 1 '
            . 'AND (fs.expires_at IS NULL OR fs.expires_at >= :now) AND uf.is_deleted = 0 LIMIT 1',
            [':token' => $token, ':now' => date('Y-m-d H:i:s')]
        );
        if (!$row) {
            throw new DomainException('Ссылка недействительна или истекла', 404);
        }
        // Публичная ссылка не должна обходить блокировку владельца
        // или отзыв права использования модуля. Причина отказа не раскрывается.
        if (!(new PermissionService($this->db()))->hasPermission((int) $row['user_id'], 'files.use')) {
            throw new DomainException('Ссылка недействительна или истекла', 404);
        }
        $this->assertActiveAncestors($row);
        if ((string) $row['type'] !== 'folder') {
            $path = $this->resolveStoredPath((string) ($row['path'] ?? ''));
            if ($path === null || !is_file($path) || !is_readable($path)) {
                throw new DomainException('Файл недоступен', 404);
            }
            $row['path'] = $path;
        }
        return $row;
    }

    /** @return array{root:array<string,mixed>,current:array<string,mixed>,items:list<array<string,mixed>>,breadcrumb:list<array<string,mixed>>} */
    public function folderView(string $token, ?string $folderUid = null, int $page = 1): array
    {
        $root = $this->resolveRoot($token);
        if ((string) $root['type'] !== 'folder') {
            throw new DomainException('Ссылка ведёт на файл, а не на папку', 404);
        }

        $current = $root;
        if ($folderUid !== null && trim($folderUid) !== '' && !hash_equals((string) $root['uid'], trim($folderUid))) {
            $candidate = $this->itemByUid((int) $root['user_id'], trim($folderUid));
            if ((string) $candidate['type'] !== 'folder' || !$this->isDescendant((int) $root['id'], $candidate)) {
                throw new DomainException('Папка недоступна по этой ссылке', 404);
            }
            $current = $candidate;
        }

        $page = ListQuery::pageNumber($page);
        $offset = ($page - 1) * ListQuery::PAGE_SIZE;
        $items = $this->db()->fetchAll(
            'SELECT id,uid,parent_id,name,extension,type,mime_type,size,updated_at '
            . 'FROM user_files WHERE user_id = :user_id AND parent_id = :parent_id AND is_deleted = 0 '
            . 'ORDER BY type DESC,name ASC,id ASC LIMIT ' . (ListQuery::PAGE_SIZE + 1) . ' OFFSET ' . $offset,
            [':user_id' => (int) $root['user_id'], ':parent_id' => (int) $current['id']]
        );

        $hasMore = count($items) > ListQuery::PAGE_SIZE;
        if ($hasMore) {
            array_pop($items);
        }
        return [
            'root' => $root,
            'current' => $current,
            'items' => $items,
            'page' => $page,
            'has_more' => $hasMore,
            'breadcrumb' => $this->sharedBreadcrumb((int) $root['id'], $current),
        ];
    }

    /** @return array<string,mixed> */
    public function sharedFile(string $token, string $uid): array
    {
        $root = $this->resolveRoot($token);
        if ((string) $root['type'] !== 'folder') {
            if (!hash_equals((string) $root['uid'], trim($uid))) {
                throw new DomainException('Файл недоступен по этой ссылке', 404);
            }
            return $root;
        }

        $item = $this->itemByUid((int) $root['user_id'], trim($uid));
        if ((string) $item['type'] === 'folder' || !$this->isDescendant((int) $root['id'], $item)) {
            throw new DomainException('Файл недоступен по этой ссылке', 404);
        }
        $path = $this->resolveStoredPath((string) ($item['path'] ?? ''));
        if ($path === null || !is_file($path) || !is_readable($path)) {
            throw new DomainException('Файл недоступен', 404);
        }
        $item['path'] = $path;
        return $item;
    }

    /** @return array<string,mixed> */
    private function ownedItem(int $userId, string $uid): array
    {
        $this->requireFilesUse($userId);
        $uid = trim($uid);
        if ($uid === '' || strlen($uid) > 64) {
            throw new InvalidArgumentException('Некорректный идентификатор файла или папки');
        }
        $row = $this->db()->fetchOne(
            'SELECT id,uid,user_id,parent_id,name,extension,type,mime_type,size,path FROM user_files '
            . 'WHERE uid = :uid AND user_id = :user_id AND is_deleted = 0 LIMIT 1',
            [':uid' => $uid, ':user_id' => $userId]
        );
        if (!$row) {
            throw new DomainException('Файл или папка не найдены', 404);
        }
        return $row;
    }

    /** @return array<string,mixed> */
    private function itemByUid(int $ownerId, string $uid): array
    {
        if ($uid === '' || strlen($uid) > 64) {
            throw new InvalidArgumentException('Некорректный идентификатор');
        }
        $row = $this->db()->fetchOne(
            'SELECT id,uid,user_id,parent_id,name,extension,type,mime_type,size,path,updated_at FROM user_files '
            . 'WHERE uid = :uid AND user_id = :user_id AND is_deleted = 0 LIMIT 1',
            [':uid' => $uid, ':user_id' => $ownerId]
        );
        if (!$row) {
            throw new DomainException('Объект не найден', 404);
        }
        return $row;
    }

    private static function isSearchUid(mixed $uid): bool
    {
        return is_string($uid) && preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/D', $uid) === 1;
    }

    private function activePersonalFiles(int $userId, string ...$columns): ORM
    {
        return ORM::fromTable($this->db(), 'user_files', 'f', ...$columns)
            ->where('f.user_id', '=', $userId)->where('f.is_deleted', '=', 0)
            ->where('f.type', '<>', 'folder')->where('f.uid', 'IS NOT', null);
    }

    /**
     * Внутренний источник черновика Files: только ID, UID и имя без расширения.
     * Курсор продвигается по прочитанным строкам, даже если вся страница скрыта ACL.
     * Права, файлы и цепочки папок блокируются до конца транзакции вызывающего кода.
     * @return array{items:list<array{id:int,uid:string,name:string}>,next:?int}
     */
    public function readSearchDraftPage(int $actor, int $after = 0, int $limit = WorkspaceSearchProvider::MAX_CANDIDATES, ?int $through = null): array
    {
        if ($after < 0 || $limit < 1 || $limit > WorkspaceSearchProvider::MAX_CANDIDATES || ($through !== null && $through < $after)) {
            throw new InvalidArgumentException('Некорректная страница черновика Files');
        }
        (new PermissionService($this->db()))->lockGrantsForUser($actor, 'files.use');
        $query = $this->activePersonalFiles($actor, 'f.id', 'f.uid', 'f.parent_id', 'f.user_id', 'f.name')
            ->where('f.id', '>', $after);
        if ($through !== null) {
            $query->where('f.id', '<=', $through);
        }
        $rows = $query->orderBy('f.id', 'ASC')->limit($limit)->rowsForUpdate();
        $next = count($rows) === $limit ? (int) $rows[array_key_last($rows)]['id'] : null;
        $items = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'uid' => $row['uid'], 'name' => $row['name'],
        ], $this->authorizedSearchItems($actor, $rows, lock: true));
        return ['items' => $items, 'next' => $next];
    }

    /** Сохранить только разрешённую страницу непубличного поколения; транзакцией управляет вызывающая сторона. */
    public function saveSearchDraftPage(int $actor, int $generation, int $after = 0, int $limit = WorkspaceSearchProvider::MAX_CANDIDATES, ?int $through = null): array
    {
        if ($generation < 1 || $after < 0 || $limit < 1 || $limit > WorkspaceSearchProvider::MAX_CANDIDATES || ($through !== null && $through < $after)) {
            throw new InvalidArgumentException('Некорректная страница сохранения черновика Files');
        }
        return WorkspaceSearchDraftStorage::savePage($this->db(), $actor, 'files', $generation, $limit,
            fn (): array => $this->readSearchDraftPage($actor, $after, $limit, $through), 'name', explicitCursor: true);
    }

    /** Сверка только существующих UID выбранного черновика, под общим барьером владельца. */
    public function reconcileSearchMetadataDraftPage(int $actor, int $generation, ?string $after = null): array
    {
        $db = $this->db();
        return WorkspaceSearchDraftStorage::reconcilePage($db, $actor, 'files', $generation,
            fn (string $uid): string => WorkspaceSearchDraftStorage::writeMetadata(
                $db, $actor, 'files', $generation, $uid, $this->searchDraftTitle($actor, $uid)), $after);
    }

    /** Один транзакционный шаг непубличного перестроения Files. */
    public function advanceSearchMetadataDraft(int $actor, int $generation, array $state, bool $restart = false): array
    {
        $db = $this->db();
        return WorkspaceSearchDraftStorage::advanceDraft($db, $actor, 'files', $generation, $state,
            $this->activePersonalFiles($actor, 'f.id'),
            fn (int $after, int $through): array => $this->saveSearchDraftPage($actor, $generation, $after, through: $through),
            fn (?string $after): array => $this->reconcileSearchMetadataDraftPage($actor, $generation, $after),
            $restart, sourceAlias: 'f');
    }

    /** Сверяет черновик с доступными файлами, не публикуя его. */
    public function verifySearchMetadataDraftSnapshotWithRevision(int $actor, int $generation): array
    {
        $db = $this->db();
        return WorkspaceSearchDraftStorage::verifySnapshotWithRevision($db, $actor, 'files', $generation,
            fn (): string => WorkspaceSearchDraftStorage::verifyMetadataPages($db, $actor, 'files', $generation,
                $this->activePersonalFiles($actor, 'f.id', 'f.uid', 'f.parent_id', 'f.user_id', 'f.name'),
                'f', 'name', self::isSearchUid(...),
                fn (array $rows): array => $this->authorizedSearchItems($actor, $rows)));
    }

    private function searchDraftTitle(int $actor, string $uid): ?string
    {
        if (!self::isSearchUid($uid)) {
            return null;
        }
        $row = $this->activePersonalFiles($actor, 'f.id', 'f.uid', 'f.user_id', 'f.parent_id', 'f.name')
            ->where('f.uid', '=', $uid)->firstRowForUpdate();
        if ($row === null || $row['uid'] !== $uid) {
            return null;
        }
        return $this->authorizedSearchItems($actor, [$row], lock: true) === [] ? null : $row['name'];
    }

    public function searchCandidateIds(int $userId, string $query, int $limit): array
    {
        $query = trim($query);
        if ($query === '' || !mb_check_encoding($query, 'UTF-8')
            || mb_strlen($query, 'UTF-8') > WorkspaceSearchProvider::MAX_QUERY_LENGTH
            || preg_match('/[\x00-\x1f\x7f]/', $query) === 1
            || $limit < 1 || $limit > WorkspaceSearchProvider::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Некорректный запрос поиска файлов');
        }
        $this->requireFilesUse($userId);
        $uids = [];
        $before = null;
        $remaining = 4 * WorkspaceSearchProvider::MAX_CANDIDATES;
        while ($remaining > 0) {
            // Обычный поиск без скрытых строк по-прежнему читает только один небольшой пакет.
            $pageSize = min($remaining, $before === null ? $limit : WorkspaceSearchProvider::MAX_CANDIDATES);
            $page = $this->activePersonalFiles($userId, 'f.uid', 'f.id', 'f.parent_id', 'f.user_id')
                ->whereContainsLiteral('f.name', $query);
            if ($before !== null) {
                $page->where('f.id', '<', $before);
            }
            $rows = $page->orderBy('f.id', 'DESC')->limit($pageSize)->rows();
            $remaining -= count($rows);
            foreach ($this->authorizedSearchItems($userId, $rows) as $row) {
                $uids[] = $row['uid'];
                if (count($uids) === $limit) return $uids;
            }
            if (count($rows) < $pageSize) break;
            // Курсор идёт по исходным совпадениям, даже если весь пакет скрыт ACL.
            $before = (int) $rows[array_key_last($rows)]['id'];
        }
        return $uids;
    }

    public function resolveSearchResults(int $userId, array $uids, ?string $searchQuery = null): array
    {
        if (!array_is_list($uids) || count($uids) > WorkspaceSearchProvider::MAX_CANDIDATES
            || array_filter($uids, static fn (mixed $uid): bool => !self::isSearchUid($uid)) !== []) {
            throw new InvalidArgumentException('Некорректный пакет поиска файлов');
        }
        $this->requireFilesUse($userId);
        if ($uids === []) return [];
        $wanted = array_fill_keys($uids, true);
        $scope = $this->activePersonalFiles($userId, 'f.uid', 'f.id', 'f.parent_id', 'f.user_id', 'f.name', 'f.extension');
        if ($searchQuery !== null) $scope->whereContainsLiteral('f.name', $searchQuery);
        $rows = $scope
            ->whereGroup(static function (ORM $matches) use ($wanted): void {
                foreach (array_keys($wanted) as $uid) $matches->whereOR('f.uid', '=', (string) $uid);
            })->limit(WorkspaceSearchProvider::MAX_CANDIDATES)->rows();
        $result = [];
        foreach ($this->authorizedSearchItems($userId, $rows) as $row) {
            $uid = $row['uid'];
            if (!isset($wanted[$uid])) continue;
            $result[$uid] = ['uid' => $uid, 'title' => self::displayFileName($row),
                'href' => RouteTemplate::normalize('/files') . '?file=' . rawurlencode($uid)];
        }
        return $result;
    }

    /** @return array{uid:string,title:string} */
    public function readFileMetadata(int $actor, string $uid): array
    {
        $item = $this->resolveSearchResults($actor, [$uid])[$uid]
            ?? throw new DomainException('Файл не найден или недоступен', 404);
        return ['uid' => $item['uid'], 'title' => $item['title']];
    }

    private static function displayFileName(array $row): string
    {
        $extension = (string) ($row['extension'] ?? '');
        return (string) $row['name'] . ($extension !== '' ? '.' . $extension : '');
    }

    /** @return array<string,mixed>|null */
    public function personalFileCard(int $userId, mixed $uid): ?array
    {
        $this->requireFilesUse($userId);
        if (!self::isSearchUid($uid)) return null;
        $row = $this->activePersonalFiles($userId, 'f.id', 'f.uid', 'f.user_id', 'f.parent_id',
            'f.name', 'f.type', 'f.mime_type', 'f.size', 'f.extension')->where('f.uid', '=', $uid)->firstRow();
        if ($row === null || $row['uid'] !== $uid) return null;
        try {
            $this->assertActiveAncestors($row);
        } catch (DomainException) {
            return null;
        }
        return $row;
    }

    /**
     * Загружает родительские папки одним запросом на уровень, не по запросу на результат.
     * Права и ограничение глубины проверяются тем же методом, что у обычного открытия.
     */
    private function authorizedSearchItems(int $userId, array $rows, bool $lock = false): array
    {
        $parents = [];
        $frontier = array_column($rows, 'parent_id');
        for ($depth = 0; $depth < 100; $depth++) {
            $needed = [];
            foreach ($frontier as $id) {
                $id = (int) $id;
                if ($id > 0 && !array_key_exists($id, $parents)) $needed[$id] = true;
            }
            if ($needed === []) break;
            foreach ($needed as $id => $_) $parents[$id] = null;
            $query = ORM::fromTable($this->db(), 'user_files', 'p', 'p.id', 'p.parent_id')
                ->where('p.user_id', '=', $userId)->where('p.type', '=', 'folder')->where('p.is_deleted', '=', 0)
                ->whereGroup(static function (ORM $matches) use ($needed): void {
                    foreach (array_keys($needed) as $id) $matches->whereOR('p.id', '=', $id);
                });
            $found = $lock ? $query->limit(count($needed))->rowsForUpdate() : $query->rows();
            $frontier = [];
            foreach ($found as $parent) {
                $parents[(int) $parent['id']] = $parent;
                $frontier[] = $parent['parent_id'];
            }
        }
        $result = [];
        foreach ($rows as $item) {
            if (!self::isSearchUid($item['uid'])) continue;
            try {
                $this->assertAncestorChain($item, $parents);
                $result[] = $item;
            } catch (DomainException) {
                continue;
            }
        }
        return $result;
    }

    /** Проверяет цепочку от объекта до корня личного хранилища. */
    public function assertActiveAncestors(array $item, bool $lock = false): void
    {
        $this->assertAncestorChain($item, null, $lock);
    }

    private function assertAncestorChain(array $item, ?array $parents = null, bool $lock = false): void
    {
        $parentId = (int) ($item['parent_id'] ?? 0);
        $seen = [(int) $item['id'] => true];
        $depth = 0;
        while ($parentId > 0) {
            if (++$depth > 100 || isset($seen[$parentId])) {
                throw new DomainException('Объект недоступен', 404);
            }
            $seen[$parentId] = true;
            $parent = $parents !== null ? ($parents[$parentId] ?? null) : $this->db()->fetchOne(
                "SELECT parent_id FROM user_files WHERE id=:id AND user_id=:owner AND type='folder' AND is_deleted=0 LIMIT 1"
                    . ($lock ? ' FOR UPDATE' : ''),
                [':id' => $parentId, ':owner' => (int) $item['user_id']]
            );
            if (!$parent) throw new DomainException('Объект недоступен', 404);
            $parentId = (int) ($parent['parent_id'] ?? 0);
        }
    }

    /** @param array<string,mixed> $item */
    private function isDescendant(int $rootId, array $item): bool
    {
        if ((int) $item['id'] === $rootId) {
            return true;
        }
        $parentId = (int) ($item['parent_id'] ?? 0);
        $visited = [];
        for ($depth = 0; $depth < 100 && $parentId > 0; $depth++) {
            if ($parentId === $rootId) {
                return true;
            }
            if (isset($visited[$parentId])) {
                return false;
            }
            $visited[$parentId] = true;
            $row = $this->db()->fetchOne(
                'SELECT id,parent_id FROM user_files WHERE id = :id AND user_id = :user_id AND type = \'folder\' AND is_deleted = 0 LIMIT 1',
                [':id' => $parentId, ':user_id' => (int) $item['user_id']]
            );
            if (!$row) {
                return false;
            }
            $parentId = (int) ($row['parent_id'] ?? 0);
        }
        return false;
    }

    /** @param array<string,mixed> $current @return list<array<string,mixed>> */
    private function sharedBreadcrumb(int $rootId, array $current): array
    {
        $trail = [];
        $node = $current;
        $visited = [];
        for ($depth = 0; $depth < 100; $depth++) {
            $id = (int) $node['id'];
            $trail[] = ['uid' => (string) $node['uid'], 'name' => (string) $node['name'], 'id' => $id];
            if ($id === $rootId) {
                return array_reverse($trail);
            }
            $parentId = (int) ($node['parent_id'] ?? 0);
            if ($parentId <= 0 || isset($visited[$parentId])) {
                break;
            }
            $visited[$parentId] = true;
            $parent = $this->db()->fetchOne(
                'SELECT id,uid,user_id,parent_id,name FROM user_files '
                . 'WHERE id = :id AND user_id = :user_id AND is_deleted = 0 LIMIT 1',
                [':id' => $parentId, ':user_id' => (int) $current['user_id']]
            );
            if (!$parent) {
                break;
            }
            $node = $parent;
        }
        throw new DomainException('Папка больше не входит в опубликованное дерево', 404);
    }

    private function requireSharePermission(int $userId): void
    {
        $this->requireFilesUse($userId);
        if (!(bool) (new RolePolicyService($this->db()))->effectiveValue($userId, 'files', 'can_share')) {
            throw new DomainException('Создание публичных ссылок запрещено политикой роли', 403);
        }
    }

    private function requireFilesUse(int $userId): void
    {
        if ($userId <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }
        (new PermissionService($this->db()))->requirePermission($userId, 'files.use');
    }

    private function normalizeExpiry(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $timestamp = strtotime($value);
        if ($timestamp === false || $timestamp <= time()) {
            throw new InvalidArgumentException('Срок действия ссылки должен быть в будущем');
        }
        if ($timestamp > time() + 366 * 86400) {
            throw new InvalidArgumentException('Срок действия ссылки не может превышать один год');
        }
        return date('Y-m-d H:i:s', $timestamp);
    }

    private function normalizeToken(string $token): string
    {
        $token = strtolower(trim($token));
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            throw new InvalidArgumentException('Некорректная ссылка');
        }
        return $token;
    }

    /** @param array<string,mixed> $share @param array<string,mixed> $item @return array<string,mixed> */
    private function sharePayload(array $share, array $item): array
    {
        return [
            'id' => (int) $share['id'],
            'token' => (string) $share['share_token'],
            'expires_at' => $share['expires_at'] !== null ? (string) $share['expires_at'] : null,
            'created_at' => (string) ($share['created_at'] ?? ''),
            'item' => [
                'uid' => (string) $item['uid'],
                'name' => (string) $item['name'],
                'extension' => (string) ($item['extension'] ?? ''),
                'type' => (string) ($item['type'] ?? 'file'),
                'mime_type' => (string) ($item['mime_type'] ?? 'application/octet-stream'),
                'size' => max(0, (int) ($item['size'] ?? 0)),
            ],
        ];
    }

    private function resolveStoredPath(string $storedPath): ?string
    {
        if ($storedPath === '') {
            return null;
        }
        $absolute = str_starts_with($storedPath, '/')
            || str_starts_with($storedPath, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $storedPath) === 1;
        $candidate = $absolute
            ? $storedPath
            : rtrim(SITEPATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($storedPath, '/\\');
        $realPath = realpath($candidate);
        if ($realPath === false) {
            return null;
        }

        $allowedRoots = [];
        $configured = getenv('PRIVATE_STORAGE_PATH');
        $private = is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : dirname(SITEPATH) . DIRECTORY_SEPARATOR . 'notes-private-storage';
        $privateRoot = realpath($private);
        if ($privateRoot !== false) {
            $allowedRoots[] = rtrim($privateRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        }
        $legacyRoot = realpath(rtrim(SITEPATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'file_manager');
        if ($legacyRoot !== false) {
            $allowedRoots[] = rtrim($legacyRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        }

        $candidatePrefix = rtrim($realPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        foreach ($allowedRoots as $root) {
            if (str_starts_with($candidatePrefix, $root)) {
                return $realPath;
            }
        }
        return null;
    }

    private function db(): DatabaseManager
    {
        return $this->database ??= DatabaseManager::getInstance();
    }
}
