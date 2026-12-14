<?php

declare(strict_types=1);

namespace Modules\Auto\Services;

use App\Services\Notifications\NotificationEvent;
use App\Services\Notifications\NotificationService;
use Core\DatabaseManager;
use Core\ORM;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Modules\Auto\Models\MaintenanceReminder;

final class MaintenanceReminderService
{
    private readonly VehicleService $vehicles;

    public function __construct(private readonly DatabaseManager $db, private readonly NotificationService $notifications)
    {
        $this->vehicles = new VehicleService($db);
    }

    private function reminderRows(): ORM
    {
        return ORM::fromTable($this->db, 'auto_maintenance_reminders', 'r', 'r.id', 'r.maintenance_id', 'm.uid AS entry_uid',
            'm.due_on','m.due_odometer_m','m.occurred_at','v.uid AS vehicle_uid','v.owner_user_id','v.time_zone','r.sent_at')
            ->joinTable('auto_maintenance','m','r.maintenance_id','m.id')
            ->joinTable('auto_vehicles','v','m.vehicle_id','v.id')
            ->joinTable('users','u','v.owner_user_id','u.id')
            ->where('u.is_active','=',1)->where('u.account_status','=','active')
            ->where('v.archived','=',0);
    }

    private function dueRows(): ORM
    {
        return $this->reminderRows()->where('r.sent_at','IS',null);
    }

    /** Проверяем тот же срок и пробег, что и при штатной публикации. */
    private function isDue(array $row, int $vehicleId, DateTimeImmutable $now): bool
    {
        $today = $now->setTimezone(new DateTimeZone($row['time_zone']))->format('Y-m-d');
        if ($row['due_on'] !== null && $row['due_on'] <= $today) return true;
        if ($row['due_odometer_m'] === null) return false;
        $odometer = $this->vehicles->latestOdometerSnapshot($vehicleId);
        return ($odometer['since'] === null || $row['occurred_at'] >= $odometer['since'])
            && (int)$row['due_odometer_m'] <= $odometer['odometer_m'];
    }

    /** Источник остаётся доступным владельцу, а факт отправки и порог не устарели. */
    public function assertPublishedSource(int $actor, string $vehicleUid, string $entryUid,
        string $occurredAt, bool $lock = true): void
    {
        $vehicle = $this->vehicles->automationVehicle($actor, $vehicleUid, $lock);
        // ORM разрешает блокировку только одной таблицы за запрос.
        // Владелец и автомобиль уже проверены; далее блокируем запись ТО и её напоминание.
        $vehicleId = (int)$vehicle['id'];
        $entryQuery = ORM::fromTable($this->db, 'auto_maintenance', 'm',
            'm.id', 'm.due_on', 'm.due_odometer_m', 'm.occurred_at')
            ->where('m.vehicle_id','=', $vehicleId)->where('m.uid','=', $entryUid);
        $entry = $lock ? $entryQuery->firstRowForUpdate() : $entryQuery->firstRow();
        if ($entry === null) {
            throw new DomainException('Напоминание о ТО недоступно или неактуально', 404);
        }
        $reminderQuery = ORM::fromTable($this->db, 'auto_maintenance_reminders', 'r', 'r.id')
            ->where('r.maintenance_id','=', (int)$entry['id'])->where('r.sent_at','=', $occurredAt);
        $reminder = $lock ? $reminderQuery->firstRowForUpdate() : $reminderQuery->firstRow();
        if ($reminder === null || !$this->isDue($entry + ['time_zone'=>$vehicle['time_zone']], $vehicleId,
            new DateTimeImmutable($occurredAt, new DateTimeZone('UTC')))) {
            throw new DomainException('Напоминание о ТО недоступно или неактуально', 404);
        }
    }

    /** Один ограниченный проход даты машины и последнего известного общего одометра. */
    public function run(int $limit = 20, ?DateTimeImmutable $now = null): int
    {
        $limit = max(1,min(100,$limit));
        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'));
        $dateRows = $this->dueRows()->where('m.due_on','<=',$now->modify('+1 day')->format('Y-m-d'))
            ->orderBy('m.due_on','ASC')->orderBy('r.id','ASC')->limit($limit * 3)->rows();
        $distanceRows = $this->dueRows()->where('m.due_odometer_m','IS NOT',null)
            ->whereExists('auto_odometer_events','o', static fn(ORM $q): ORM => $q
                ->whereColumn('o.vehicle_id','=','m.vehicle_id')->where('o.event_type','=','replaced')
                ->whereColumn('o.occurred_at','>','m.occurred_at'), negated:true)
            ->whereGroup(static fn (ORM $group): ORM => $group
                ->whereExists('auto_maintenance','mp', static fn(ORM $q): ORM => $q
                    ->whereColumn('mp.vehicle_id','=','m.vehicle_id')->whereColumn('mp.odometer_m','>=','m.due_odometer_m')
                    ->whereColumn('mp.occurred_at','>=','m.occurred_at'))
                ->whereExists('auto_refuels','rf', static fn(ORM $q): ORM => $q
                    ->joinTable('auto_fuel_systems','sf','rf.fuel_system_id','sf.id')
                    ->whereColumn('sf.vehicle_id','=','m.vehicle_id')->whereColumn('rf.odometer_m','>=','m.due_odometer_m')
                    ->whereColumn('rf.occurred_at','>=','m.occurred_at'), true))
            ->orderBy('r.id','ASC')->limit($limit * 2)->rows();

        $seen = [];
        $published = 0;
        foreach ([...$dateRows,...$distanceRows] as $row) {
            $id = (int)$row['id'];
            if (isset($seen[$id])) continue;
            $seen[$id] = true;
            if ($this->publishRow($row,$now)) ++$published;
            if ($published >= $limit) break;
        }
        return $published;
    }

    private function publishRow(array $row, DateTimeImmutable $now): bool
    {
        $actor = (int)$row['owner_user_id'];
        try {
            return $this->vehicles->withJournalWrite($actor, $row['vehicle_uid'], function (array $access) use ($row,$actor,$now): bool {
                if ($access['role'] !== 'owner' || (bool)$access['vehicle']['archived']) return false;
                $current = $this->dueRows()->where('r.id','=', (int)$row['id'])
                    ->where('v.owner_user_id','=', $actor)->firstRow();
                if ($current === null) return false;
                if (!$this->isDue($current, (int)$access['vehicle']['id'], $now)) return false;
                $this->notifications->publish(new NotificationEvent(
                    name:'auto.maintenance_due', version:1, idempotencyKey:'auto:maintenance:' . $current['entry_uid'],
                    source:'auto', category:'auto.maintenance', importance:NotificationEvent::IMPORTANCE_NORMAL,
                    title:'Наступил срок обслуживания автомобиля',
                    body:'Откройте автомобильный журнал, чтобы проверить срок.',
                    recipientUserIds:[$actor],
                    payload:$access['vehicle']['usage_mode'] === 'personal' ? [
                        'vehicle_uid'=>$current['vehicle_uid'], 'maintenance_uid'=>$current['entry_uid'],
                    ] : [],
                    targetPath:'/auto/?vehicle=' . $current['vehicle_uid'], occurredAt:$now
                ));
                $update = (new MaintenanceReminder(['id'=>(int)$current['id'],
                    'maintenance_id'=>(int)$current['maintenance_id'],'sent_at'=>$now->format('Y-m-d H:i:s')]))->update();
                $this->db->execute($update['query'],$update['parameters']);
                return true;
            });
        } catch (DomainException $error) {
            if (in_array($error->getCode(), [403,404], true)) return false;
            throw $error;
        }
    }
}
