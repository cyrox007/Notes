<?php

declare(strict_types=1);

namespace Core;

use App\Services\LicenseModuleEntitlementService;
use App\Services\PermissionService;
use DomainException;
use InvalidArgumentException;

/** Внутреннее хранилище производных метаданных. Не является поисковым API. */
final class WorkspaceSearchDraftStorage
{
    private static function moduleLabel(string $module): string
    {
        return match ($module) {
            'calendar' => 'Calendar',
            'notes' => 'Notes',
            'tasks' => 'Tasks',
            'files' => 'Files',
            default => throw new InvalidArgumentException('Неподдерживаемая поисковая проекция'),
        };
    }

    public const VERIFY_PAGE_LIMIT = 500;
    public const VERIFY_SNAPSHOT_LIMIT = 20_000;

    /** Сверка и ревизия читаются одним снимком; после него право проверяется повторно.
     * @param callable():('matched'|'different'|'too_large') $verify
     * @return array{status:string,revision:?int}
     */
    public static function verifySnapshotWithRevision(DatabaseManager $db, int $actor, string $module, int $generation, callable $verify): array
    {
        $label = self::moduleLabel($module);
        if ($generation < 1) {
            throw new InvalidArgumentException('Некорректное поколение проекции ' . $label);
        }
        if (!$db->beginReadSnapshot()) {
            throw new \RuntimeException('Не удалось открыть снимок черновика ' . $label);
        }
        $permissions = new PermissionService($db);
        try {
            $permissions->requirePermission($actor, $module . '.use');
            $state = self::revisionRow($db, $actor, $module)->firstRow();
            $revision = null;
            if ($state !== null) {
                $revision = filter_var($state['revision'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($revision === false) {
                    throw new \RuntimeException('Некорректная ревизия ' . $label);
                }
            }
            $status = $verify();
        } finally {
            $db->endTransaction(false);
        }
        // Снимок мог пережить отзыв права: не выдаём даже статус сверки.
        $permissions->requirePermission($actor, $module . '.use');
        return ['status' => $status, 'revision' => $status === 'matched' ? $revision : null];
    }

    /**
     * Сверка метаданных по ID-курсору внутри общего согласованного снимка.
     * Фильтр может только исключать недоступные строки исходной страницы.
     * @param null|callable(array):array $filterPage
     */
    public static function verifyMetadataPages(DatabaseManager $db, int $actor, string $module, int $generation,
        ORM $source, string $sourceAlias, string $titleColumn, callable $validUid, ?callable $filterPage = null): string
    {
        $draft = ORM::fromTable($db, 'workspace_search_metadata', 'i',
            'i.resource_uid', 'i.title', 'i.source_fingerprint')
            ->where('i.owner_user_id', '=', $actor)->where('i.module_id', '=', $module)
            ->where('i.generation', '=', $generation);
        $sourceCount = $source->count();
        $draftCount = $draft->count();
        if (max($sourceCount, $draftCount) > self::VERIFY_SNAPSHOT_LIMIT) {
            return 'too_large';
        }
        if (($filterPage === null && $sourceCount !== $draftCount) || $sourceCount < $draftCount) {
            return 'different';
        }
        // ID-курсор не зависит от различий collation UID источника и индекса.
        $after = 0;
        $scanned = 0;
        $checked = 0;
        while ($scanned < $sourceCount) {
            $rows = (clone $source)->where($sourceAlias . '.id', '>', $after)->orderBy($sourceAlias . '.id', 'ASC')
                ->limit(self::VERIFY_PAGE_LIMIT)->rows();
            if ($rows === []) return 'different';
            // Курсор идёт по исходным строкам, даже если доступных на странице нет.
            $scanned += count($rows);
            $after = (int) $rows[array_key_last($rows)]['id'];
            if ($filterPage !== null) {
                $rows = $filterPage($rows);
                if ($rows === []) continue;
            }
            $uids = array_column($rows, 'uid');
            foreach ($uids as $uid) {
                if (!$validUid($uid)) return 'different';
            }
            $indexed = array_column((clone $draft)->whereGroup(static function (ORM $matches) use ($uids): void {
                foreach ($uids as $uid) $matches->whereOR('i.resource_uid', '=', $uid);
            })->limit(count($uids))->rows(), null, 'resource_uid');
            foreach ($rows as $row) {
                $uid = $row['uid'];
                $entry = $indexed[$uid] ?? null;
                if ($entry === null || $entry['resource_uid'] !== $uid || $entry['title'] !== $row[$titleColumn]
                    || !hash_equals(self::fingerprint($uid, $row[$titleColumn]), $entry['source_fingerprint'])) {
                    return 'different';
                }
            }
            $checked += count($rows);
        }
        // Равные количества и точное соответствие каждого уникального UID исключают лишние строки.
        return $scanned === $sourceCount && $checked === $draftCount ? 'matched' : 'different';
    }

    /** NULL — прямой поиск; [] — подтверждённое отсутствие совпадений. */
    public static function indexedCandidates(DatabaseManager $db, int $actor, string $module, string $query,
        int $maxCandidates, callable $validUid, callable $resolve, ?callable $admit = null): ?array
    {
        self::moduleLabel($module);
        if ($db->inTransaction()) {
            return null;
        }
        try {
            if (!$db->beginReadSnapshot()) {
                return null;
            }
            try {
                $state = self::revisionRow($db, $actor, $module)->firstRow();
                if ($state === null || $state['published_generation'] === null
                    || $state['published_revision'] === null
                    || (string) $state['revision'] !== (string) $state['published_revision']) {
                    return null;
                }
                if ($admit !== null && !$admit()) {
                    return null;
                }
                // Не сортируем неполный набор широкого запроса.
                $candidates = ORM::fromTable($db, 'workspace_search_metadata', 'i', 'i.resource_uid')
                    ->where('i.owner_user_id', '=', $actor)->where('i.module_id', '=', $module)
                    ->where('i.generation', '=', $state['published_generation'])
                    ->whereContainsLiteral('i.title', $query)->limit($maxCandidates + 1)->rows();
                $uids = array_column($candidates, 'resource_uid');
                if (count($uids) > $maxCandidates || count(array_filter($uids, $validUid)) !== count($candidates)) {
                    return null;
                }
                $rows = $uids === [] ? [] : $resolve($uids);
            } finally {
                $db->endTransaction(false);
            }
            return self::revisionRow($db, $actor, $module)->firstRow() === $state ? $rows : null;
        } catch (\PDOException | \LogicException) {
            return null;
        }
    }

    /** Публикация повторно сверяет источник; ревизия извне не принимается. */
    public static function publishDraft(DatabaseManager $db, int $actor, string $module, int $generation,
        callable $verify, ?ModuleEntitlementResolver $entitlements = null): string
    {
        $label = self::moduleLabel($module);
        if ($module === 'files') {
            throw new DomainException('Публикация поколения Files пока запрещена', 409);
        }
        $verified = self::verifySnapshotWithRevision($db, $actor, $module, $generation, $verify);
        if ($verified['status'] !== 'matched') {
            return $verified['status'];
        }
        if ($verified['revision'] === null) {
            return 'no_state';
        }
        $manifest = ModuleManifest::fromFile(dirname(__DIR__) . '/modules/' . $module . '/module.json', $module);
        $resolver = $entitlements ?? new LicenseModuleEntitlementService();
        $requireEntitlement = static function () use ($resolver, $manifest, $label): void {
            if (!$resolver->decision($manifest)['entitled']) {
                throw new DomainException($label . ' не разрешён лицензией', 403);
            }
        };
        $requireEntitlement();
        if (!$db->beginTransaction()) {
            throw new \RuntimeException('Не удалось начать публикацию ' . $label);
        }
        try {
            $state = self::lockState($db, $actor, $module, requireIndexAccess: true);
            if ($state === null || (string) $state['revision'] !== (string) $verified['revision']) {
                return 'stale';
            }
            $lifecycle = ORM::fromTable($db, 'module_lifecycle', 'm', 'm.effective_state')
                ->where('m.module_id', '=', $module)->firstRowForUpdate();
            if (($lifecycle['effective_state'] ?? null) !== 'enabled') {
                throw new DomainException($label . ' не включён', 403);
            }
            $requireEntitlement();
            if ((string) $state['published_generation'] === (string) $generation
                && (string) $state['published_revision'] === (string) $verified['revision']) {
                return 'unchanged';
            }
            if (self::revisionRow($db, $actor, $module)->where('s.revision', '=', $verified['revision'])
                ->updateMatchingRows(['published_generation' => $generation, 'published_revision' => $verified['revision']]) !== 1) {
                throw new \RuntimeException('Не удалось опубликовать поколение ' . $label);
            }
            $db->endTransaction(true);
            return 'published';
        } finally {
            if ($db->inTransaction()) {
                $db->endTransaction(false);
            }
        }
    }

    /** Один транзакционный шаг общего перестроения; сверка полного снимка выполняется отдельно. */
    public static function advanceDraft(
        DatabaseManager $db, int $actor, string $module, int $generation, array $state,
        ORM $source, callable $seed, callable $sweep, bool $restart = false, ?callable $verify = null, string $sourceAlias = 's'
    ): array {
        $label = self::moduleLabel($module);
        if ($generation < 1) {
            throw new InvalidArgumentException('Некорректное поколение проекции ' . $label);
        }
        if (!$db->inTransaction()) {
            throw new \LogicException('An active transaction is required');
        }
        if ($restart && $state !== []) {
            throw new InvalidArgumentException('Перезапуск ' . $label . ' требует начального состояния');
        }
        self::lockState($db, $actor, $module, requireIndexAccess: true);
        if ($state === []) {
            self::lockDraftGeneration($db, $actor, $module, $generation);
            $draft = ORM::fromTable($db, 'workspace_search_metadata', 'i', 'i.resource_uid')
                ->where('i.owner_user_id', '=', $actor)->where('i.module_id', '=', $module)
                ->where('i.generation', '=', $generation)->firstRow();
            if ($draft !== null && !$restart) {
                throw new \RuntimeException('Для начала нужна новая пустая проекция ' . $label);
            }
            $last = (clone $source)->orderBy($sourceAlias . '.id', 'DESC')->firstRow();
            return ['state' => ['phase' => 'seed', 'through' => (int) ($last['id'] ?? 0), 'after' => 0],
                'verification' => null];
        }
        $phase = $state['phase'] ?? null;
        if ($phase === 'seed') {
            $through = $state['through'] ?? null;
            $after = $state['after'] ?? null;
            if (count($state) !== 3 || !is_int($through) || !is_int($after) || $after < 0 || $through < $after) {
                throw new InvalidArgumentException('Некорректный диапазон восстановления ' . $label);
            }
            $next = (clone $source)->where($sourceAlias . '.id', '>', $after)->where($sourceAlias . '.id', '<=', $through)
                ->orderBy($sourceAlias . '.id', 'ASC')->firstRow();
            if ($next === null) {
                return ['state' => ['phase' => 'sweep', 'after' => null], 'verification' => null];
            }
            $id = (int) $next['id'];
            $end = $id + min($through - $id, 49);
            $seed($id - 1, $end);
            return ['state' => ['phase' => 'seed', 'through' => $through, 'after' => $end], 'verification' => null];
        }
        if ($phase === 'sweep' && count($state) === 2 && array_key_exists('after', $state)
            && ($state['after'] === null || is_string($state['after']))) {
            $page = $sweep($state['after']);
            return ['state' => $page['next'] === null ? ['phase' => 'verify'] : ['phase' => 'sweep', 'after' => $page['next']],
                'verification' => null];
        }
        if ($phase === 'verify' && count($state) === 1 && $verify !== null) {
            return ['state' => $state, 'verification' => $verify()];
        }
        throw new InvalidArgumentException('Некорректный этап восстановления ' . $label);
    }

    /** Барьер владельца и ревизии до любых блокировок источника. */
    public static function lockRevision(DatabaseManager $db, int $actor, string $module, bool $requireIndexAccess = false): int
    {
        $state = self::lockState($db, $actor, $module, $requireIndexAccess);
        if ($state === null) {
            ORM::insertRow($db, 'workspace_search_generation_state', [
                'owner_user_id' => $actor, 'module_id' => $module,
            ]);
            return 0;
        }
        $revision = filter_var($state['revision'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($revision === false) {
            throw new \RuntimeException('Некорректная ревизия ' . self::moduleLabel($module));
        }
        return $revision;
    }

    /** Блокировка без создания состояния; публикация не создаёт строку задним числом. */
    public static function lockState(DatabaseManager $db, int $actor, string $module, bool $requireIndexAccess = false): ?array
    {
        self::moduleLabel($module);
        if ($requireIndexAccess && $actor <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }
        $owner = ORM::fromTable($db, 'users', 'u', 'u.id', 'u.is_active', 'u.account_status', 'u.anonymized_at')
            ->where('u.id', '=', $actor)->firstRowForUpdate();
        if ($owner === null) {
            if ($requireIndexAccess) {
                throw new DomainException('Недостаточно прав для операции', 403);
            }
            throw new DomainException('Владелец ' . self::moduleLabel($module) . ' не найден', 404);
        }
        // Текущее блокирующее чтение, а не ACL из ранее открытого снимка.
        if ((int) $owner['is_active'] !== 1 || $owner['account_status'] !== 'active'
            || $owner['anonymized_at'] !== null) {
            throw new DomainException('Владелец ' . self::moduleLabel($module) . ' неактивен', 403);
        }
        if ($requireIndexAccess) {
            (new PermissionService($db))->lockGrantsForUser($actor, $module . '.use');
        }
        return self::revisionRow($db, $actor, $module)->firstRowForUpdate();
    }

    /** Увеличение ревизии в той же транзакции, что и изменение источника/проекции. */
    public static function advanceRevision(DatabaseManager $db, int $actor, string $module): void
    {
        $revision = self::lockRevision($db, $actor, $module);
        if ($revision === PHP_INT_MAX) {
            throw new \RuntimeException('Исчерпана ревизия ' . self::moduleLabel($module));
        }
        if (self::revisionRow($db, $actor, $module)->updateMatchingRows(['revision' => $revision + 1]) !== 1) {
            throw new \RuntimeException('Не удалось изменить ревизию ' . self::moduleLabel($module));
        }
    }

    public static function revisionRow(DatabaseManager $db, int $actor, string $module): ORM
    {
        self::moduleLabel($module);
        return ORM::fromTable($db, 'workspace_search_generation_state', 's', 's.revision', 's.published_generation', 's.published_revision')
            ->where('s.owner_user_id', '=', $actor)->where('s.module_id', '=', $module);
    }

    /**
     * Проверка указателя только после общего барьера писателей, текущим чтением.
     * Даже устаревшее опубликованное поколение защищено от изменения.
     * Штатный CRUD вправе пропустить такой черновик, но не изменять его.
     */
    public static function lockDraftGeneration(DatabaseManager $db, int $actor, string $module, int $generation, bool $skipPublished = false): bool
    {
        if ($generation < 1) {
            throw new InvalidArgumentException('Некорректное поколение проекции');
        }
        self::lockRevision($db, $actor, $module, requireIndexAccess: true);
        $state = self::revisionRow($db, $actor, $module)->firstRowForUpdate();
        if ((string) ($state['published_generation'] ?? '') !== (string) $generation) {
            return true;
        }
        if ($skipPublished) {
            return false;
        }
        throw new DomainException('Опубликованное поколение ' . self::moduleLabel($module) . ' нельзя изменять как черновик', 409);
    }

    /**
     * Запись одной страницы черновика после общего барьера владельца и ACL.
     * Поставщик читает и проверяет страницу под блокировкой в той же транзакции.
     * Для источника с фильтрацией после чтения явный курсор относится к исходной странице.
     * @return array{written:int,unchanged:int,next:?int}
     */
    public static function savePage(DatabaseManager $db, int $actor, string $module, int $generation,
        int $limit, callable $readPage, string $titleColumn, bool $explicitCursor = false): array
    {
        self::lockDraftGeneration($db, $actor, $module, $generation);
        $page = $readPage();
        $rows = $explicitCursor ? $page['items'] : $page;
        $result = ['written' => 0, 'unchanged' => 0, 'next' => null];
        foreach ($rows as $row) {
            $result[self::writeMetadata($db, $actor, $module, $generation, $row['uid'], $row[$titleColumn])]++;
        }
        if ($result['written'] > 0) {
            self::advanceRevision($db, $actor, $module);
        }
        if ($explicitCursor) {
            $result['next'] = $page['next'];
        } elseif (count($rows) === $limit) {
            $result['next'] = (int) $rows[array_key_last($rows)]['id'];
        }
        return $result;
    }

    /**
     * Ограниченный обратный проход по уже сохранённым UID.
     * Поставщик читает живой источник под блокировкой и обновляет одну строку.
     * Курсор вычисляется до удаления и сохраняется только после коммита.
     * @param callable(string):('written'|'removed'|'unchanged') $refresh
     * @return array{written:int,removed:int,unchanged:int,next:?string}
     */
    public static function reconcilePage(
        DatabaseManager $db,
        int $actor,
        string $module,
        int $generation,
        callable $refresh,
        ?string $after = null
    ): array {
        if ($generation < 1 || ($after !== null && (strlen($after) > 128 || !mb_check_encoding($after, 'ASCII')))) {
            throw new InvalidArgumentException('Некорректный курсор сверки поисковой проекции');
        }
        if (!$db->inTransaction()) {
            throw new \LogicException('An active transaction is required');
        }
        self::lockDraftGeneration($db, $actor, $module, $generation);
        $draft = ORM::fromTable($db, 'workspace_search_metadata', 'i', 'i.resource_uid')
            ->where('i.owner_user_id', '=', $actor)->where('i.module_id', '=', $module)
            ->where('i.generation', '=', $generation);
        if ($after !== null) {
            $draft->where('i.resource_uid', '>', $after);
        }
        $window = 50;
        $uids = array_column(
            $draft->orderBy('i.resource_uid', 'ASC')->limit($window + 1)->rowsForUpdate(),
            'resource_uid'
        );
        $uidsToCheck = array_slice($uids, 0, $window);
        $result = ['written' => 0, 'removed' => 0, 'unchanged' => 0,
            'next' => count($uids) > $window ? $uidsToCheck[$window - 1] : null];
        foreach ($uidsToCheck as $uid) {
            $result[$refresh($uid)]++;
        }
        if ($result['written'] + $result['removed'] > 0) {
            self::advanceRevision($db, $actor, $module);
        }
        return $result;
    }

    public static function fingerprint(string $uid, string $title): string
    {
        return hash('sha256', $uid . ':' . $title, true);
    }

    /**
     * Внутренний писатель: вызывается только после lockDraftGeneration и
     * блокирующего чтения разрешённого источника в той же транзакции.
     * NULL означает отсутствующую запись; произвольные поля не принимаются.
     * @return 'written'|'removed'|'unchanged'
     */
    public static function writeMetadata(DatabaseManager $db, int $actor, string $module, int $generation, string $uid, ?string $title): string
    {
        self::moduleLabel($module);
        $projection = ORM::fromTable($db, 'workspace_search_metadata', 'i', 'i.title', 'i.source_fingerprint')
            ->where('i.owner_user_id', '=', $actor)->where('i.module_id', '=', $module)
            ->where('i.generation', '=', $generation)->where('i.resource_uid', '=', $uid);
        $current = $projection->firstRowForUpdate();
        if ($title === null) {
            if ($current === null) return 'unchanged';
            $projection->deleteMatchingRows();
            return 'removed';
        }
        $fingerprint = self::fingerprint($uid, $title);
        if ($current !== null && $current['title'] === $title
            && hash_equals($current['source_fingerprint'], $fingerprint)) {
            return 'unchanged';
        }

        if ($current !== null) $projection->deleteMatchingRows();
        ORM::insertRow($db, 'workspace_search_metadata', [
            'owner_user_id' => $actor, 'module_id' => $module, 'generation' => $generation,
            'resource_uid' => $uid, 'title' => $title, 'source_fingerprint' => $fingerprint,
        ]);
        return 'written';
    }

}
