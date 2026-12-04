<?php

declare(strict_types=1);

namespace Modules\Auto\Services;

use Core\DatabaseManager;
use Core\MutationCommandStore;
use Core\ORM;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use Modules\Auto\Models\MaintenanceEntry;
use Modules\Auto\Models\MaintenanceReminder;

final class MaintenanceJournalService
{
    public const array KINDS = ['service', 'repair', 'part', 'expense', 'lpg_install', 'lpg_tune',
        'lpg_service', 'lpg_repair', 'lpg_inspection'];
    private const int LIMIT = 50;
    private readonly VehicleService $vehicles;
    private readonly MutationCommandStore $commands;

    public function __construct(private readonly DatabaseManager $db)
    {
        $this->vehicles = new VehicleService($db);
        $this->commands = new MutationCommandStore();
    }

    private function entries(int $id, string ...$columns): ORM
    {
        return ORM::fromTable($this->db, 'auto_maintenance', 'm', ...$columns)->where('m.vehicle_id', '=', $id);
    }

    public function listing(int $actor, string $uid, int $before): array
    {
        $access = $this->vehicles->journalAccess($actor, $uid);
        $vehicle = $access['vehicle'];
        $id = (int)$vehicle['id'];
        $columns = ['m.id', 'm.uid', 'm.kind', 'm.title', 'm.actor_user_id', 'm.occurred_at',
            'm.odometer_m', 'm.due_on', 'm.due_odometer_m'];
        if ($access['can_view_finance']) $columns = [...$columns, 'm.cost_amount', 'm.currency_code'];
        $query = $this->entries($id, ...$columns);
        if ($before > 0) $query->where('m.id', '<', $before);
        $rows = $query->orderBy('m.id', 'DESC')->limit(self::LIMIT + 1)->rows();
        $odometer = $this->vehicles->latestOdometerSnapshot($id);
        $today = new DateTimeImmutable('today', new DateTimeZone($vehicle['time_zone']));
        $items = array_map(static function (array $row) use ($odometer, $today, $access, $actor, $vehicle): array {
            $entry = array_filter($row, is_string(...), ARRAY_FILTER_USE_KEY);
            unset($entry['id']);
            $entry['can_correct_odometer'] = !(bool)$vehicle['archived']
                && VehicleService::canCorrectOdometer($actor,$access['role'],$entry['actor_user_id']);
            $entry['due_by_date'] = $entry['due_on'] !== null && $entry['due_on'] <= $today->format('Y-m-d');
            $entry['due_distance_previous_odometer'] = $entry['due_odometer_m'] !== null && $odometer['since'] !== null
                && $entry['occurred_at'] < $odometer['since'];
            $entry['due_by_distance'] = $entry['due_odometer_m'] !== null && !$entry['due_distance_previous_odometer']
                && (int)$entry['due_odometer_m'] <= $odometer['odometer_m'];
            return $entry;
        }, array_slice($rows, 0, self::LIMIT));
        $now = $this->vehicles->journalAccess($actor, $uid);
        if ($now['role'] !== $access['role'] || $now['can_view_finance'] !== $access['can_view_finance']) {
            throw new DomainException('Права на журнал изменились', 403);
        }
        if ((int)$now['vehicle']['version'] !== (int)$vehicle['version']) {
            throw new DomainException('Журнал изменился; обновите данные',409);
        }
        return ['entries' => $items, 'next_cursor' => count($rows) > self::LIMIT ? (int)$rows[self::LIMIT - 1]['id'] : null,
            'role' => $access['role'], 'can_view_finance' => $access['can_view_finance'], 'archived' => (bool)$vehicle['archived'],
            'time_zone' => $vehicle['time_zone'], 'odometer_m' => $odometer['odometer_m']];
    }

    public function record(int $actor, string $vehicleUid, array $input): array
    {
        $command = $input['command_id'] ?? null;
        $kind = $input['kind'] ?? null;
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        if (!is_string($command) || !in_array($kind, self::KINDS, true) || $title === ''
            || !mb_check_encoding($title, 'UTF-8') || mb_strlen($title) > 160 || preg_match('/[\x00-\x1F\x7F]/', $title)) {
            throw new InvalidArgumentException('Укажите категорию и название записи');
        }
        $uid = JournalInput::uid($input['uid'] ?? null);
        $odometer = JournalInput::milli($input['odometer_km'] ?? null);
        $dueOdometer = ($input['due_odometer_km'] ?? '') === '' ? null : JournalInput::milli($input['due_odometer_km']);
        if ($dueOdometer !== null && $dueOdometer <= $odometer) {
            throw new InvalidArgumentException('Пробег следующего обслуживания должен быть больше текущего');
        }
        $cost = JournalInput::cost($input['cost'] ?? null);
        return $this->vehicles->withJournalWrite($actor, $vehicleUid, function (array $access) use (
            $actor, $vehicleUid, $input, $uid, $kind, $title, $command, $odometer, $dueOdometer, $cost
        ): array {
            $vehicle = $access['vehicle'];
            if ((bool)$vehicle['archived']) throw new DomainException('Архивная машина доступна только для чтения', 409);
            $receipt = $this->commands->acquire($this->db, 'user:' . $actor, $command, 'auto', 'maintenance_record',
                'vehicle', $vehicleUid, $this->commands->requestHash($input));
            if (!$receipt['owner']) return $this->commands->storedResponse($receipt['record']);
            $time = JournalInput::time($input['at'] ?? null, $vehicle['time_zone']);
            $dueOn = JournalInput::date($input['due_on'] ?? null, $vehicle['time_zone']);
            $localDate = (new DateTimeImmutable($time, new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone($vehicle['time_zone']))->format('Y-m-d');
            if ($time > gmdate('Y-m-d H:i:s', time() + 300) || ($dueOn !== null && $dueOn <= $localDate)) {
                throw new InvalidArgumentException('Проверьте даты выполненной работы и следующего обслуживания');
            }
            $id = (int)$vehicle['id'];
            $this->vehicles->requireConsistentOdometer($id, $time, $odometer);
            $insert = (new MaintenanceEntry(['uid'=>$uid, 'vehicle_id'=>$id, 'actor_user_id'=>$actor, 'kind'=>$kind,
                'title'=>$title, 'occurred_at'=>$time, 'odometer_m'=>$odometer, 'due_on'=>$dueOn,
                'due_odometer_m'=>$dueOdometer, 'cost_amount'=>$cost, 'currency_code'=>$vehicle['currency_code']]))->insert();
            $this->db->execute($insert['query'], $insert['parameters']);
            if ($dueOn !== null || $dueOdometer !== null) {
                $entry = ORM::fromTable($this->db, 'auto_maintenance', 'm', 'm.id')
                    ->where('m.uid', '=', $uid)->where('m.vehicle_id', '=', $id)->firstRow();
                if ($entry === null) throw new DomainException('Не удалось запланировать срок обслуживания', 409);
                $reminder = (new MaintenanceReminder(['maintenance_id'=>(int)$entry['id']]))->insert();
                $this->db->execute($reminder['query'], $reminder['parameters']);
            }
            $result = ['uid'=>$uid, 'replayed'=>false];
            $this->commands->complete($this->db, (int)$receipt['record']['id'], $receipt['token'],
                MutationCommandStore::STATUS_APPLIED, $result, null);
            return $result;
        });
    }
}
