<?php

declare(strict_types=1);

namespace Modules\Calendar;

use DateTimeImmutable;
use Modules\Calendar\Services\CalendarReminderPlanner;
use Modules\Calendar\Services\CalendarReminderPublisher;
use Modules\Calendar\Services\CalendarReminderScheduler;

final class CalendarCapability implements \Core\WorkspaceCalendarLinkTargetProvider
{
    public function __construct(
        private ?CalendarReminderScheduler $scheduler = null,
        private ?CalendarReminderPublisher $publisher = null,
        private ?CalendarReminderPlanner $planner = null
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
        (new \App\Services\PermissionService())->requirePermission($userId, 'calendar.use');
        $rows = \Core\DatabaseManager::getInstance()->fetchAll(
            "SELECT uid FROM calendar_events WHERE owner_user_id=:user AND status='active' AND title LIKE :query ORDER BY id DESC LIMIT " . max(1,min(50,$limit)),
            [':user' => $userId, ':query' => '%' . $query . '%']);
        return array_values($this->resolveCalendarLinkTargets($userId, array_column($rows,'uid')));
    }

    public function resolveCalendarLinkTarget(int $userId, string $uid): array
    {
        (new \App\Services\PermissionService())->requirePermission($userId, 'calendar.use');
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

    private function publisher(): CalendarReminderPublisher
    {
        return $this->publisher ??= new CalendarReminderPublisher();
    }

    private function planner(): CalendarReminderPlanner
    {
        return $this->planner ??= new CalendarReminderPlanner();
    }
}
