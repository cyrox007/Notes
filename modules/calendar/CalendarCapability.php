<?php

declare(strict_types=1);

namespace Modules\Calendar;

require_once dirname(__DIR__, 2) . '/core/CalendarAutomationSourceProvider.php';

use App\Services\PermissionService;
use Core\DatabaseManager;
use Core\CalendarAutomationSourceProvider;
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
    public function __construct(
        private ?CalendarReminderScheduler $scheduler = null,
        private ?CalendarReminderPublisher $publisher = null,
        private ?CalendarReminderPlanner $planner = null,
        private ?DatabaseManager $searchDb = null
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
        $this->requireAccess($actor, $this->searchDb);
        $rows = $this->searchMetadata($actor, 'e.uid')->whereContainsLiteral('e.title', $query)
            ->orderBy('e.id', 'DESC')->limit($limit)->rows();
        return array_values(array_filter(array_column($rows, 'uid'), self::isEventUid(...)));
    }

    public function resolveSearchResults(int $actor, array $uids, ?string $searchQuery = null): array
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
        $scope = $this->searchMetadata($actor, 'e.uid', 'e.title');
        if ($searchQuery !== null) $scope->whereContainsLiteral('e.title', $searchQuery);
        $rows = $scope->whereGroup(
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
