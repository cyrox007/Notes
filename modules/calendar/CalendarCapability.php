<?php

declare(strict_types=1);

namespace Modules\Calendar;

require_once dirname(__DIR__, 2) . '/core/CalendarAutomationSourceProvider.php';

use App\Services\PermissionService;
use App\Services\LicenseModuleEntitlementService;
use Core\DatabaseManager;
use Core\CalendarAutomationSourceProvider;
use Core\ModuleEntitlementResolver;
use Core\ModuleManifest;
use Core\ORM;
use Core\RouteTemplate;
use Core\WorkspaceCalendarLinkTargetProvider;
use Core\WorkspaceSearchProvider;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use Modules\Calendar\Services\CalendarReminderPlanner;
use Modules\Calendar\Services\CalendarReminderPublisher;
use Modules\Calendar\Services\CalendarReminderScheduler;

final class CalendarCapability implements WorkspaceCalendarLinkTargetProvider, WorkspaceSearchProvider, CalendarAutomationSourceProvider
{
    private const SEARCH_SEED_WINDOW = 50;
    private const SEARCH_VERIFY_LIMIT = 500;
    private const SEARCH_VERIFY_SNAPSHOT_LIMIT = 20_000;

    public function __construct(
        private ?CalendarReminderScheduler $scheduler = null,
        private ?CalendarReminderPublisher $publisher = null,
        private ?CalendarReminderPlanner $planner = null,
        private ?ModuleEntitlementResolver $searchEntitlements = null,
        private ?DatabaseManager $searchDb = null,
        private bool $usePublishedSearchIndex = false
    ) {
    }

    /** @param list<int> $offsetSeconds @return list<int> */
    public function scheduleOccurrenceReminders(
        int $eventId,
        DateTimeImmutable $occurrenceStart,
        array $offsetSeconds
    ): array {
        return $this->scheduler()->scheduleOccurrence($eventId, $occurrenceStart, $offsetSeconds);
    }

    /** @param list<DateTimeImmutable> $occurrences @param list<int> $offsetSeconds @return list<int> */
    public function scheduleRecurringOccurrenceReminders(
        int $eventId,
        array $occurrences,
        array $offsetSeconds
    ): array {
        return $this->scheduler()->scheduleOccurrences($eventId, $occurrences, $offsetSeconds);
    }

    /** @return array{selected:int,scheduled:int,failed:int} */
    public function maintainUpcomingReminders(int $limit = 20, ?DateTimeImmutable $now = null): array
    {
        return $this->planner()->maintainUpcoming($limit, $now);
    }

    /** @return array{locked:bool,throttled:bool,selected:int,published:int,failed:int,expired:int} */
    public function publishDueReminders(
        int $limit = 20,
        int $catchUpSeconds = 604800,
        ?DateTimeImmutable $now = null
    ): array {
        return $this->publisher()->run($limit, $catchUpSeconds, $now);
    }

    /** @return array{locked:bool,throttled:bool,selected:int,published:int,failed:int,expired:int} */
    public function runHttpFallback(?DateTimeImmutable $now = null): array
    {
        $result = $this->publisher()->runHttpFallback($now);
        if (!$result['throttled'] && !$result['locked']) {
            $this->planner()->maintainUpcoming(10, $now);
        }
        return $result;
    }

    private function scheduler(): CalendarReminderScheduler
    {
        return $this->scheduler ??= new CalendarReminderScheduler();
    }

    public function listCalendarLinkTargets(int $userId, string $query = '', int $limit = 20): array
    {
        $this->requireAccess($userId);
        $rows = DatabaseManager::getInstance()->fetchAll(
            "SELECT uid FROM calendar_events WHERE owner_user_id=:user AND status='active' AND title LIKE :query ORDER BY id DESC LIMIT " . max(1,min(50,$limit)),
            [':user' => $userId, ':query' => '%' . $query . '%']);
        return array_values($this->resolveCalendarLinkTargets($userId, array_column($rows,'uid')));
    }

    public function automationEvents(DatabaseManager $db, int $actor, string $query, int $offset): array
    {
        $this->requireAccess($actor, $db);
        $rows = ORM::fromTable($db,'calendar_events','e','e.uid','e.title')
            ->where('e.owner_user_id','=',$actor)->where('e.status','=','active');
        if ($query !== '') $rows->whereContainsLiteral('e.title',$query);
        return $rows->orderBy('e.id','DESC')->offset($offset)->limit(51)->rows();
    }

    public function assertAutomationSource(DatabaseManager $db, int $actor, string $uid): void
    {
        $this->requireAccess($actor, $db);
        (new \Modules\Calendar\Services\CalendarEventService($db))->detailForUser($actor, $uid);
    }

    public function resolveCalendarLinkTarget(int $userId, string $uid): array
    {
        $this->requireAccess($userId);
        $event = (new \Modules\Calendar\Services\CalendarEventService())->detailForUser($userId,$uid);
        return ['uid' => $uid, 'title' => (string)$event['title'], 'subtitle' => '', 'href' => '/calendar/'];
    }

    public function resolveCalendarLinkTargets(int $userId, array $uids): array
    {
        if (count($uids) > 100) throw new \InvalidArgumentException('Слишком много целей');
        $result = [];
        foreach (array_unique($uids) as $uid) {
            try { $result[$uid] = $this->resolveCalendarLinkTarget($userId,$uid); }
            catch (\DomainException) { /* Недоступная цель отсутствует. */ }
        }
        return $result;
    }

    /** @return array{uid:string,title:string} */
    public function readEventMetadata(int $actor, string $uid): array
    {
        $this->requireAccess($actor, $this->searchDb);
        $uid = strtolower(trim($uid));
        if (!self::isEventUid($uid)) {
            throw new InvalidArgumentException('Некорректный идентификатор события');
        }
        $row = $this->searchMetadata($actor, 'e.uid', 'e.title')
            ->where('e.uid', '=', $uid)->firstRow();
        if ($row === null) {
            throw new DomainException('Событие календаря не найдено', 404);
        }
        return ['uid' => (string) $row['uid'], 'title' => (string) $row['title']];
    }

    public function searchCandidateIds(int $actor, string $query, int $limit): array
    {
        $query = trim($query);
        if ($query === '' || !mb_check_encoding($query, 'UTF-8')
            || mb_strlen($query, 'UTF-8') > self::MAX_QUERY_LENGTH
            || preg_match('/[\x00-\x1f\x7f]/', $query) === 1
            || $limit < 1 || $limit > self::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Некорректный запрос поиска событий');
        }
        $db = $this->searchDb ?? DatabaseManager::getInstance();
        $this->requireAccess($actor, $db);
        $rows = $this->usePublishedSearchIndex ? $this->indexedSearchCandidates($db, $actor, $query, $limit) : null;
        $rows ??= $this->searchMetadata($actor, 'e.uid')->whereContainsLiteral('e.title', $query)
            ->orderBy('e.id', 'DESC')->limit($limit)->rows();
        if ($this->usePublishedSearchIndex) {
            $this->requireAccess($actor, $db);
        }
        return array_values(array_filter(array_column($rows, 'uid'), self::isEventUid(...)));
    }

    /** NULL означает резервный прямой поиск, [] — подтверждённое отсутствие совпадений. */
    private function indexedSearchCandidates(DatabaseManager $db, int $actor, string $query, int $limit): ?array
    {
        if ($db->inTransaction()) {
            return null;
        }
        try {
            if (!$db->beginReadSnapshot()) {
                return null;
            }
            try {
                $state = $this->searchRevisionRow($db, $actor)->firstRow();
                if ($state === null || $state['published_generation'] === null
                    || $state['published_revision'] === null
                    || (string) $state['revision'] !== (string) $state['published_revision']) {
                    return null;
                }
                // Для широкого запроса не соединяем и не сортируем весь индекс.
                // Проба до 51 UID отличает полный малый набор от неполного большого.
                $candidates = ORM::fromTable($db, 'workspace_search_metadata', 'i', 'i.resource_uid')
                    ->where('i.owner_user_id', '=', $actor)->where('i.module_id', '=', 'calendar')
                    ->where('i.generation', '=', $state['published_generation'])
                    ->whereContainsLiteral('i.title', $query)->limit(self::MAX_CANDIDATES + 1)->rows();
                $uids = array_column($candidates, 'resource_uid');
                if (count($uids) > self::MAX_CANDIDATES
                    || count(array_filter($uids, self::isEventUid(...))) !== count($candidates)) {
                    return null;
                }
                $rows = $uids === [] ? [] : ORM::fromTable($db, 'calendar_events', 'e', 'e.uid')
                    ->where('e.owner_user_id', '=', $actor)->where('e.status', '=', 'active')
                    ->whereContainsLiteral('e.title', $query)
                    ->whereGroup(static function (ORM $matches) use ($uids): void {
                        foreach ($uids as $uid) $matches->whereOR('e.uid', '=', $uid);
                    })->orderBy('e.id', 'DESC')->limit($limit)->rows();
            } finally {
                $db->endTransaction(false);
            }
            // Не использовать результат снимка, если писатель успел инвалидировать указатель.
            return $this->searchRevisionRow($db, $actor)->firstRow() === $state ? $rows : null;
        } catch (\PDOException | \LogicException) {
            // Отсутствие таблиц, ошибка проекции или неподдерживаемый снимок не ломают прямой поиск.
            return null;
        }
    }

    public function resolveSearchResults(int $actor, array $uids): array
    {
        if (!array_is_list($uids) || count($uids) > self::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Некорректный пакет поиска событий');
        }
        $this->requireAccess($actor, $this->searchDb);
        if ($uids === []) return [];
        foreach ($uids as $uid) {
            if (!self::isEventUid($uid)) throw new InvalidArgumentException('Некорректный идентификатор события');
        }
        $wanted = array_fill_keys($uids, true);
        $rows = $this->searchMetadata($actor, 'e.uid', 'e.title')->whereGroup(
            static function (ORM $matches) use ($wanted): void {
                foreach (array_keys($wanted) as $uid) $matches->whereOR('e.uid', '=', $uid);
            }
        )->limit(self::MAX_CANDIDATES)->rows();
        $result = [];
        foreach ($rows as $row) {
            $uid = $row['uid'];
            if (!isset($wanted[$uid])) continue;
            $result[$uid] = ['uid' => $uid, 'title' => $row['title'],
                'href' => RouteTemplate::normalize('/calendar') . '?event=' . rawurlencode($uid)];
        }
        return $result;
    }

    /**
     * Внутренний транзакционный барьер для штатных писателей Calendar.
     * Сначала блокируется владелец, затем состояние: это сериализует и первое
     * создание строки без гонки INSERT. Вызывающий код уже проверил право операции.
     * До этого вызова нельзя захватывать строки событий или проекции.
     */
    public function lockSearchRevision(DatabaseManager $db, int $actor, bool $requireIndexAccess = false): int
    {
        $state = $this->lockSearchState($db, $actor, $requireIndexAccess);
        if ($state === null) {
            ORM::insertRow($db, 'workspace_search_generation_state', [
                'owner_user_id' => $actor, 'module_id' => 'calendar',
            ]);
            return 0;
        }
        $revision = filter_var($state['revision'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($revision === false) {
            throw new \RuntimeException('Некорректная ревизия Calendar');
        }
        return $revision;
    }

    /** Блокировка без создания состояния; публикация не создаёт строку задним числом. */
    private function lockSearchState(DatabaseManager $db, int $actor, bool $requireIndexAccess = false): ?array
    {
        if ($requireIndexAccess && $actor <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }
        $owner = ORM::fromTable($db, 'users', 'u', 'u.id', 'u.is_active', 'u.account_status', 'u.anonymized_at')
            ->where('u.id', '=', $actor)->firstRowForUpdate();
        if ($owner === null) {
            if ($requireIndexAccess) {
                throw new DomainException('Недостаточно прав для операции', 403);
            }
            throw new DomainException('Владелец Calendar не найден', 404);
        }
        // Текущее блокирующее чтение, а не ACL из ранее открытого снимка.
        if ((int) $owner['is_active'] !== 1 || $owner['account_status'] !== 'active'
            || $owner['anonymized_at'] !== null) {
            throw new DomainException('Владелец Calendar неактивен', 403);
        }
        if ($requireIndexAccess) {
            (new PermissionService($db))->lockGrantsForUser($actor, 'calendar.use');
        }
        return $this->searchRevisionRow($db, $actor)->firstRowForUpdate();
    }

    /** Увеличение ревизии в той же транзакции, что и изменение источника/проекции. */
    public function advanceSearchRevision(DatabaseManager $db, int $actor): void
    {
        $revision = $this->lockSearchRevision($db, $actor);
        if ($revision === PHP_INT_MAX) {
            throw new \RuntimeException('Исчерпана ревизия Calendar');
        }
        if ($this->searchRevisionRow($db, $actor)->updateMatchingRows(['revision' => $revision + 1]) !== 1) {
            throw new \RuntimeException('Не удалось изменить ревизию Calendar');
        }
    }

    private function searchRevisionRow(DatabaseManager $db, int $actor): ORM
    {
        return ORM::fromTable($db, 'workspace_search_generation_state', 's', 's.revision', 's.published_generation', 's.published_revision')
            ->where('s.owner_user_id', '=', $actor)->where('s.module_id', '=', 'calendar');
    }

    /**
     * Проверка указателя только после общего барьера писателей, текущим чтением.
     * Даже устаревшее опубликованное поколение защищено от изменения.
     * Штатный CRUD вправе пропустить такой черновик, но не изменять его.
     */
    private function lockDraftGeneration(DatabaseManager $db, int $actor, int $generation, bool $skipPublished = false): bool
    {
        $this->lockSearchRevision($db, $actor, requireIndexAccess: true);
        $state = $this->searchRevisionRow($db, $actor)->firstRowForUpdate();
        if ((string) ($state['published_generation'] ?? '') !== (string) $generation) {
            return true;
        }
        if ($skipPublished) {
            return false;
        }
        throw new DomainException('Опубликованное поколение Calendar нельзя изменять как черновик', 409);
    }

    /**
     * Обновить одну запись отдельной проекции в транзакции вызывающего кода.
     * Штатный CRUD может пропустить опубликованное поколение; ревизия источника
     * увеличивается независимо в той же транзакции. Оператору изменение запрещено.
     * @return 'written'|'removed'|'unchanged'
     */
    public function refreshSearchMetadata(DatabaseManager $db, int $actor, string $uid, int $generation, bool $skipPublished = false): string
    {
        if (!self::isEventUid($uid) || $generation < 1) {
            throw new InvalidArgumentException('Некорректный ключ проекции события');
        }
        if (!$this->lockDraftGeneration($db, $actor, $generation, $skipPublished)) {
            return 'unchanged';
        }
        $result = $this->writeSearchMetadata($db, $actor, $uid, $generation);
        if ($result !== 'unchanged') {
            $this->advanceSearchRevision($db, $actor);
        }
        return $result;
    }

    /**
     * Заполнить диапазон ID (after, through] в новом, не опубликованном поколении.
     * Вызывающий код управляет транзакцией и границами прохода. Это не снимок:
     * после прохода изменения источника нужно сверить отдельно до публикации.
     * @return array{written:int,removed:int,unchanged:int}
     */
    public function seedSearchMetadataRange(
        DatabaseManager $db,
        int $actor,
        int $generation,
        int $after,
        int $through
    ): array {
        if ($generation < 1 || $after < 0 || $through <= $after || $through - $after > self::SEARCH_SEED_WINDOW) {
            throw new InvalidArgumentException('Некорректный диапазон проекции событий');
        }
        if (!$db->inTransaction()) {
            throw new \LogicException('An active transaction is required');
        }
        $this->lockDraftGeneration($db, $actor, $generation);
        $rows = ORM::fromTable($db, 'calendar_events', 'e', 'e.uid')
            ->where('e.owner_user_id', '=', $actor)->where('e.id', '>', $after)
            ->where('e.id', '<=', $through)->orderBy('e.id', 'ASC')->limit(self::SEARCH_SEED_WINDOW)->rows();
        $result = ['written' => 0, 'removed' => 0, 'unchanged' => 0];
        foreach ($rows as $row) {
            $uid = $row['uid'];
            if (!self::isEventUid($uid)) continue;
            $result[$this->writeSearchMetadata($db, $actor, $uid, $generation)]++;
        }
        if ($result['written'] + $result['removed'] > 0) {
            $this->advanceSearchRevision($db, $actor);
        }
        return $result;
    }

    /**
     * Повторно сверить одну страницу уже записанного черновика по курсору UID.
     * Дополняет заполнение из источника: только эта сторона прохода видит следы
     * физически удалённых событий, которых уже нет в диапазонах calendar_events.
     * Курсор передаётся дальше только после коммита; публикация требует отдельной сверки.
     * @return array{written:int,removed:int,unchanged:int,next:?string}
     */
    public function reconcileSearchMetadataDraftPage(
        DatabaseManager $db,
        int $actor,
        int $generation,
        ?string $after = null
    ): array {
        if ($generation < 1 || ($after !== null && (strlen($after) > 128 || !mb_check_encoding($after, 'ASCII')))) {
            throw new InvalidArgumentException('Некорректный курсор сверки проекции событий');
        }
        if (!$db->inTransaction()) {
            throw new \LogicException('An active transaction is required');
        }
        $this->lockDraftGeneration($db, $actor, $generation);
        $draft = ORM::fromTable($db, 'workspace_search_metadata', 'i', 'i.resource_uid')
            ->where('i.owner_user_id', '=', $actor)->where('i.module_id', '=', 'calendar')
            ->where('i.generation', '=', $generation);
        if ($after !== null) {
            $draft->where('i.resource_uid', '>', $after);
        }
        $uids = array_column(
            $draft->orderBy('i.resource_uid', 'ASC')->limit(self::SEARCH_SEED_WINDOW + 1)->rows(),
            'resource_uid'
        );
        $uidsToCheck = array_slice($uids, 0, self::SEARCH_SEED_WINDOW);
        $result = ['written' => 0, 'removed' => 0, 'unchanged' => 0,
            'next' => count($uids) > self::SEARCH_SEED_WINDOW ? $uidsToCheck[self::SEARCH_SEED_WINDOW - 1] : null];
        foreach ($uidsToCheck as $uid) {
            $result[$this->writeSearchMetadata($db, $actor, $uid, $generation)]++;
        }
        if ($result['written'] + $result['removed'] > 0) {
            $this->advanceSearchRevision($db, $actor);
        }
        return $result;
    }

    /**
     * Один шаг восстановления непубличного черновика. Пустое состояние только
     * фиксирует верхнюю границу, не пишет проекцию. После падения вызывающий
     * код повторяет шаг со старым курсором, пока новый не сохранён после коммита.
     * Явный перезапуск снимает требование пустого черновика: новый проход
     * обновляет строки и убирает устаревшие, не удаляя поколение целиком.
     * Результат сверки действителен только в момент чтения.
     * @param array<string,mixed> $state
     * @return array{state:array<string,mixed>,verification:?string}
     */
    public function advanceSearchMetadataDraft(DatabaseManager $db, int $actor, int $generation, array $state, bool $restart = false): array
    {
        if ($generation < 1) {
            throw new InvalidArgumentException('Некорректное поколение проекции событий');
        }
        if (!$db->inTransaction()) {
            throw new \LogicException('An active transaction is required');
        }
        if ($restart && $state !== []) {
            throw new InvalidArgumentException('Перезапуск Calendar требует начального состояния');
        }
        // Даже чтение курсора не должно использовать прежнее разрешение.
        $this->lockSearchState($db, $actor, requireIndexAccess: true);
        $source = static fn (): ORM => ORM::fromTable($db, 'calendar_events', 'e', 'e.id')
            ->where('e.owner_user_id', '=', $actor);

        if ($state === []) {
            $this->lockDraftGeneration($db, $actor, $generation);
            $draft = ORM::fromTable($db, 'workspace_search_metadata', 'i', 'i.resource_uid')
                ->where('i.owner_user_id', '=', $actor)->where('i.module_id', '=', 'calendar')
                ->where('i.generation', '=', $generation)->firstRow();
            if ($draft !== null && !$restart) {
                throw new \RuntimeException('Для начала нужна новая пустая проекция Calendar');
            }
            $last = $source()->orderBy('e.id', 'DESC')->firstRow();
            return ['state' => ['phase' => 'seed', 'through' => (int) ($last['id'] ?? 0), 'after' => 0],
                'verification' => null];
        }

        $phase = $state['phase'] ?? null;
        if ($phase === 'seed') {
            $through = $state['through'] ?? null;
            $after = $state['after'] ?? null;
            if (count($state) !== 3 || !is_int($through) || !is_int($after) || $after < 0 || $through < $after) {
                throw new InvalidArgumentException('Некорректный диапазон восстановления Calendar');
            }
            // Глобальные ID могут иметь большие разрывы между событиями одного владельца.
            $next = $source()->where('e.id', '>', $after)->where('e.id', '<=', $through)
                ->orderBy('e.id', 'ASC')->firstRow();
            if ($next === null) {
                return ['state' => ['phase' => 'sweep', 'after' => null], 'verification' => null];
            }
            $id = (int) $next['id'];
            $end = $id + min($through - $id, self::SEARCH_SEED_WINDOW - 1);
            $this->seedSearchMetadataRange($db, $actor, $generation, $id - 1, $end);
            return ['state' => ['phase' => 'seed', 'through' => $through, 'after' => $end], 'verification' => null];
        }
        if ($phase === 'sweep' && count($state) === 2 && array_key_exists('after', $state)
            && ($state['after'] === null || is_string($state['after']))) {
            $page = $this->reconcileSearchMetadataDraftPage($db, $actor, $generation, $state['after']);
            return ['state' => $page['next'] === null ? ['phase' => 'verify'] : ['phase' => 'sweep', 'after' => $page['next']],
                'verification' => null];
        }
        if ($phase === 'verify' && count($state) === 1) {
            return ['state' => $state, 'verification' => $this->verifySearchMetadataDraft($db, $actor, $generation)];
        }
        throw new InvalidArgumentException('Некорректный этап восстановления Calendar');
    }

    /**
     * Сверить черновик с активными событиями в одном снимке чтения InnoDB.
     * Результат не публикует поколение и ничего не обещает о более поздней записи.
     * @return 'matched'|'different'|'too_large'
     */
    public function verifySearchMetadataDraft(DatabaseManager $db, int $actor, int $generation): string
    {
        if ($generation < 1) {
            throw new InvalidArgumentException('Некорректное поколение проекции событий');
        }
        // В транзакции вызывающего кода обычный SELECT может видеть уже отозванное право.
        if ($db->inTransaction()) {
            (new PermissionService($db))->lockGrantsForUser($actor, 'calendar.use');
        } else {
            $this->requireAccess($actor, $db);
        }
        [$active, $indexed] = $this->searchMetadataVerificationPage($db, $actor, $generation, self::SEARCH_VERIFY_LIMIT + 1);
        if (!$db->inTransaction()) {
            $this->requireAccess($actor, $db);
        }
        if (count($active) > self::SEARCH_VERIFY_LIMIT || count($indexed) > self::SEARCH_VERIFY_LIMIT) {
            return 'too_large';
        }
        if ($active !== $indexed) {
            return 'different';
        }
        foreach (array_keys($active) as $uid) {
            if (!self::isEventUid($uid)) {
                return 'different';
            }
        }
        return 'matched';
    }

    /**
     * Операторская сверка большого черновика страницами внутри одного снимка
     * БД. Не хранит частичные результаты и не публикует поколение.
     * @return 'matched'|'different'|'too_large'
     */
    public function verifySearchMetadataDraftSnapshot(DatabaseManager $db, int $actor, int $generation): string
    {
        return $this->verifySearchMetadataDraftSnapshotWithRevision($db, $actor, $generation)['status'];
    }

    /**
     * Сверка и ревизия читаются одним снимком; это не подтверждение публикации.
     * Ревизия отсутствует при несовпадении или если состояние ещё не создано.
     * @return array{status:'matched'|'different'|'too_large',revision:?int}
     */
    public function verifySearchMetadataDraftSnapshotWithRevision(DatabaseManager $db, int $actor, int $generation): array
    {
        if ($generation < 1) {
            throw new InvalidArgumentException('Некорректное поколение проекции событий');
        }
        if (!$db->beginReadSnapshot()) {
            throw new \RuntimeException('Не удалось открыть снимок черновика Calendar');
        }
        try {
            $this->requireAccess($actor, $db);
            $state = $this->searchRevisionRow($db, $actor)->firstRow();
            $revision = null;
            if ($state !== null) {
                $revision = filter_var($state['revision'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($revision === false) {
                    throw new \RuntimeException('Некорректная ревизия Calendar');
                }
            }
            $result = ['status' => 'matched', 'revision' => $revision];
            $after = '';
            $total = 0;
            do {
                $limit = min(self::SEARCH_VERIFY_LIMIT, self::SEARCH_VERIFY_SNAPSHOT_LIMIT - $total + 1);
                [$active, $indexed] = $this->searchMetadataVerificationPage($db, $actor, $generation, $limit, $after);
                if ($total + max(count($active), count($indexed)) > self::SEARCH_VERIFY_SNAPSHOT_LIMIT) {
                    $result = ['status' => 'too_large', 'revision' => null];
                    break;
                }
                if ($active !== $indexed || count(array_filter(array_keys($active), self::isEventUid(...))) !== count($active)) {
                    $result = ['status' => 'different', 'revision' => null];
                    break;
                }
                $count = count($active);
                $total += $count;
                if ($count === $limit) {
                    $after = array_key_last($active);
                }
            } while ($count === $limit);
        } finally {
            $db->endTransaction(false);
        }
        // Снимок согласован по данным, но мог пережить отзыв права. Не выдаём даже статус сверки.
        $this->requireAccess($actor, $db);
        return $result;
    }

    /**
     * Примитив явной операторской публикации через CLI; не подключён к HTTP.
     * Ревизия никогда не принимается от вызывающего кода: сверка выполняется заново.
     * @return 'published'|'unchanged'|'stale'|'no_state'|'different'|'too_large'
     */
    public function publishSearchMetadataDraft(DatabaseManager $db, int $actor, int $generation): string
    {
        $verified = $this->verifySearchMetadataDraftSnapshotWithRevision($db, $actor, $generation);
        if ($verified['status'] !== 'matched') {
            return $verified['status'];
        }
        if ($verified['revision'] === null) {
            return 'no_state';
        }
        $this->requireSearchPublicationEntitlement();
        if (!$db->beginTransaction()) {
            throw new \RuntimeException('Не удалось начать публикацию Calendar');
        }
        try {
            $state = $this->lockSearchState($db, $actor, requireIndexAccess: true);
            if ($state === null || (string) $state['revision'] !== (string) $verified['revision']) {
                return 'stale';
            }
            $module = ORM::fromTable($db, 'module_lifecycle', 'm', 'm.effective_state')
                ->where('m.module_id', '=', 'calendar')->firstRowForUpdate();
            if (($module['effective_state'] ?? null) !== 'enabled') {
                throw new DomainException('Calendar не включён', 403);
            }
            $this->requireSearchPublicationEntitlement();
            if ((string) $state['published_generation'] === (string) $generation
                && (string) $state['published_revision'] === (string) $verified['revision']) {
                return 'unchanged';
            }
            $updated = $this->searchRevisionRow($db, $actor)
                ->where('s.revision', '=', $verified['revision'])
                ->updateMatchingRows(['published_generation' => $generation, 'published_revision' => $verified['revision']]);
            if ($updated !== 1) {
                throw new \RuntimeException('Не удалось опубликовать поколение Calendar');
            }
            $db->endTransaction(true);
            return 'published';
        } finally {
            if ($db->inTransaction()) {
                $db->endTransaction(false);
            }
        }
    }

    private function requireSearchPublicationEntitlement(): void
    {
        $manifest = ModuleManifest::fromFile(__DIR__ . '/module.json', 'calendar');
        $resolver = $this->searchEntitlements ?? new LicenseModuleEntitlementService();
        if (!$resolver->decision($manifest)['entitled']) {
            throw new DomainException('Calendar не разрешён лицензией', 403);
        }
    }

    /** @return array{array<string,array{string,string}>,array<string,array{string,string}>} */
    private function searchMetadataVerificationPage(
        DatabaseManager $db, int $actor, int $generation, int $limit, ?string $after = null
    ): array {
        $source = ORM::fromTable($db, 'calendar_events', 'e',
            'e.uid AS uid', 'e.title AS title', 'e.status AS source_kind', 'e.uid AS fingerprint')
            ->where('e.owner_user_id', '=', $actor)->where('e.status', '=', 'active')->limit($limit);
        if ($after !== null) {
            if ($after !== '') $source->where('e.uid', '>', $after);
            $source->orderBy('e.uid', 'ASC');
        }
        $rows = $source->boundedUnionRows('workspace_search_metadata', 'i',
            ['i.resource_uid', 'i.title', 'i.module_id', 'i.source_fingerprint'],
            static function (ORM $draft) use ($actor, $generation, $limit, $after): void {
                $draft->where('i.owner_user_id', '=', $actor)->where('i.module_id', '=', 'calendar')
                    ->where('i.generation', '=', $generation)->limit($limit);
                if ($after !== null) {
                    if ($after !== '') $draft->where('i.resource_uid', '>', $after);
                    $draft->orderBy('i.resource_uid', 'ASC');
                }
            });
        $active = $indexed = [];
        foreach ($rows as $row) {
            $uid = $row['uid'];
            if ($row['source_kind'] === 'active') {
                $active[$uid] = [$row['title'], self::searchFingerprint($uid, $row['title'])];
            } else {
                // UNION может расширить BINARY(32) до ширины ветки с UID и дополнить нулями.
                $indexed[$uid] = [$row['title'], substr($row['fingerprint'], 0, 32)];
            }
        }
        ksort($active, SORT_STRING);
        ksort($indexed, SORT_STRING);
        return [$active, $indexed];
    }

    private static function searchFingerprint(string $uid, string $title): string
    {
        return hash('sha256', $uid . ':' . $title, true);
    }

    /** @return 'written'|'removed'|'unchanged' */
    private function writeSearchMetadata(DatabaseManager $db, int $actor, string $uid, int $generation): string
    {
        $source = self::isEventUid($uid)
            ? ORM::fromTable($db, 'calendar_events', 'e', 'e.title', 'e.status')
                ->where('e.owner_user_id', '=', $actor)->where('e.uid', '=', $uid)->firstRowForUpdate()
            : null;
        $projection = ORM::fromTable($db, 'workspace_search_metadata', 'i', 'i.title', 'i.source_fingerprint')
            ->where('i.owner_user_id', '=', $actor)->where('i.module_id', '=', 'calendar')
            ->where('i.generation', '=', $generation)->where('i.resource_uid', '=', $uid);
        $current = $projection->firstRowForUpdate();
        if ($source === null || $source['status'] !== 'active') {
            if ($current === null) return 'unchanged';
            $projection->deleteMatchingRows();
            return 'removed';
        }
        $title = $source['title'];
        $fingerprint = self::searchFingerprint($uid, $title);
        if ($current !== null && $current['title'] === $title
            && hash_equals($current['source_fingerprint'], $fingerprint)) {
            return 'unchanged';
        }

        if ($current !== null) $projection->deleteMatchingRows();
        ORM::insertRow($db, 'workspace_search_metadata', [
            'owner_user_id' => $actor, 'module_id' => 'calendar', 'generation' => $generation,
            'resource_uid' => $uid, 'title' => $title, 'source_fingerprint' => $fingerprint,
        ]);
        return 'written';
    }

    private function searchMetadata(int $actor, string ...$columns): ORM
    {
        // Та же область, что и у detailForUser; не читаем описание, место или повторы.
        return ORM::fromTable($this->searchDb ?? DatabaseManager::getInstance(), 'calendar_events', 'e', ...$columns)
            ->where('e.owner_user_id', '=', $actor)->where('e.status', '=', 'active');
    }

    private static function isEventUid(mixed $uid): bool
    {
        return is_string($uid) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $uid) === 1;
    }

    private function requireAccess(int $actor, ?DatabaseManager $db = null): void
    {
        (new PermissionService($db))->requirePermission($actor, 'calendar.use');
    }

    private function publisher(): CalendarReminderPublisher
    {
        return $this->publisher ??= new CalendarReminderPublisher();
    }

    private function planner(): CalendarReminderPlanner
    {
        return $this->planner ??= new CalendarReminderPlanner();
    }
}
