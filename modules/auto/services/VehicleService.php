<?php

declare(strict_types=1);

namespace Modules\Auto\Services;

use App\Services\AccountStateTransaction;
use App\Services\PermissionService;
use Core\DatabaseManager;
use Core\MutationCommandStore;
use Core\ORM;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use Modules\Auto\Models\Vehicle;
use Modules\Auto\Models\VehicleAssignment;
use Modules\Auto\Models\VehicleEvent;

final class VehicleService
{
    private const array COLUMNS = [
        'v.id', 'v.uid', 'v.owner_user_id', 'v.title', 'v.usage_mode', 'v.time_zone',
        'v.currency_code', 'v.archived', 'v.version',
    ];
    private const int PAGE = 40;

    private readonly PermissionService $permissions;
    private readonly MutationCommandStore $commands;

    public function __construct(private readonly DatabaseManager $db)
    {
        $this->permissions = new PermissionService($db);
        $this->commands = new MutationCommandStore();
    }

    private function vehicles(): ORM
    {
        return ORM::fromTable($this->db, 'auto_vehicles', 'v', ...self::COLUMNS);
    }

    private function readable(int $actor): ORM
    {
        return $this->vehicles()->whereGroup(static fn (ORM $access) => $access
            ->where('v.owner_user_id', '=', $actor)->whereExists(
                'auto_vehicle_assignments', 'a', static fn (ORM $assignment) => $assignment
                    ->whereColumn('a.vehicle_id', '=', 'v.id')
                    ->where('a.user_id', '=', $actor)->where('a.active_marker', '=', 1),
                true,
            ));
    }

    public function listing(int $actor, bool $archived, int $before = 0): array
    {
        $this->permissions->requirePermission($actor, 'auto.use');
        $query = $this->readable($actor)->where('v.archived', '=', (int) $archived);
        if ($before > 0) $query->where('v.id', '<', $before);
        $rows = $query->orderBy('v.id', 'DESC')->limit(self::PAGE + 1)->rows();
        $items = array_slice($rows, 0, self::PAGE);
        return ['items' => array_map($this->project(...), $items),
            'next_cursor' => count($rows) > self::PAGE ? (int) $items[array_key_last($items)]['id'] : null];
    }

    public function show(int $actor, string $uid, int $before = 0): array
    {
        $this->permissions->requirePermission($actor, 'auto.use');
        $vehicle = $this->readable($actor)->where('v.uid', '=', $this->uid($uid))->firstRow()
            ?? throw $this->notFound();
        $id = (int) $vehicle['id'];
        $owner = (int) $vehicle['owner_user_id'] === $actor;
        $role = $owner ? 'owner' : ($this->assignment($id, $actor)['role'] ?? throw $this->notFound());
        $query = ORM::fromTable($this->db, 'auto_vehicle_events', 'e',
            'e.id', 'e.event_type', 'e.actor_user_id', 'e.subject_user_id', 'e.version', 'e.created_at')
            ->where('e.vehicle_id', '=', $id);
        if (!$owner && $role !== 'manager') {
            $query->where('e.event_type', '<>', 'assigned')->where('e.event_type', '<>', 'revoked');
        }
        if ($before > 0) $query->where('e.id', '<', $before);
        $events = $query->orderBy('e.id', 'DESC')->limit(self::PAGE + 1)->rows();
        $history = array_map($this->named(...), array_slice($events, 0, self::PAGE));
        $result = ['vehicle' => $this->project($vehicle), 'role' => $role, 'history' => $history,
            'next_history_cursor' => count($events) > self::PAGE ? (int) $history[array_key_last($history)]['id'] : null];
        if ($owner || $role === 'manager') {
            $result['can_grant_finance'] = $owner || (int) ($this->assignment($id, $actor)['can_view_finance'] ?? 0) === 1;
            $roster = ORM::fromTable($this->db, 'auto_vehicle_assignments', 'a',
                'a.user_id', 'a.role', 'a.can_view_finance', 'a.started_at')
                ->where('a.vehicle_id', '=', $id)->where('a.active_marker', '=', 1)->where('a.user_id', 'IS NOT', null);
            if (!$owner) {
                $roster->where('a.role', '=', 'driver');
            }
            $result['assignments'] = array_map($this->named(...), $roster->orderBy('a.id', 'ASC')->limit(100)->rows());
        }
        // Recheck authorisation before returning history loaded separately.
        $this->permissions->requirePermission($actor, 'auto.use');
        if (!$owner && ($this->assignment($id, $actor)['role'] ?? null) !== $role) throw $this->notFound();
        return $result;
    }

    /** Текущие права на журнал, без получения данных топлива или расходов. */
    public function journalAccess(int $actor, string $uid): array
    {
        $this->permissions->requirePermission($actor, 'auto.use');
        $vehicle = $this->readable($actor)->where('v.uid', '=', $this->uid($uid))->firstRow()
            ?? throw $this->notFound();
        $owner = (int) $vehicle['owner_user_id'] === $actor;
        $assignment = $owner ? null : ($this->assignment((int) $vehicle['id'], $actor) ?? throw $this->notFound());
        return ['vehicle'=>$this->named($vehicle), 'role'=>$owner ? 'owner' : $assignment['role'],
            'can_view_finance'=>$owner || (int) ($assignment['can_view_finance'] ?? 0) === 1];
    }

    /** Запись журнала и отзыв доступа используют ту же блокировку владельца. */
    public function withJournalWrite(int $actor, string $uid, callable $operation): mixed
    {
        $snapshot = $this->journalAccess($actor, $uid);
        $owner = (int) $snapshot['vehicle']['owner_user_id'];
        if ($owner < 1) throw new DomainException('У машины нет активного владельца', 409);
        return (new AccountStateTransaction($this->db))->run([$owner, $actor],
            function () use ($owner, $actor, $uid, $operation): mixed {
                $access = $this->journalAccess($actor, $uid);
                if ((int) $access['vehicle']['owner_user_id'] !== $owner) throw $this->notFound();
                return $operation($access);
            });
    }

    public function latestKnownOdometer(int $vehicle): int
    {
        $maintenance = ORM::fromTable($this->db, 'auto_maintenance', 'm', 'm.odometer_m')
            ->where('m.vehicle_id', '=', $vehicle)->orderBy('m.odometer_m','DESC')->firstRow();
        $fuel = ORM::fromTable($this->db, 'auto_refuels', 'r', 'r.odometer_m')
            ->joinTable('auto_fuel_systems', 's', 'r.fuel_system_id', 's.id')
            ->where('s.vehicle_id', '=', $vehicle)->orderBy('r.odometer_m','DESC')->firstRow();
        return max((int)($maintenance['odometer_m'] ?? 0), (int)($fuel['odometer_m'] ?? 0));
    }

    /** Проверяется при общей блокировке машины для обоих журналов. */
    public function requireConsistentOdometer(int $vehicle, string $time, int $distance): void
    {
        foreach ([['<=', '>'], ['>=', '<']] as [$timeOp, $odometerOp]) {
            $fuel = ORM::fromTable($this->db, 'auto_refuels', 'r', 'r.id')
                ->joinTable('auto_fuel_systems', 's', 'r.fuel_system_id', 's.id')
                ->where('s.vehicle_id', '=', $vehicle)->where('r.occurred_at', $timeOp, $time)
                ->where('r.odometer_m', $odometerOp, $distance)->limit(1)->firstRow();
            $maintenance = ORM::fromTable($this->db, 'auto_maintenance', 'm', 'm.id')
                ->where('m.vehicle_id', '=', $vehicle)->where('m.occurred_at', $timeOp, $time)
                ->where('m.odometer_m', $odometerOp, $distance)->limit(1)->firstRow();
            if ($fuel !== null || $maintenance !== null) {
                throw new DomainException('Общий одометр конфликтует с журналом машины', 409);
            }
        }
    }

    public function command(int $actor, string $uid, array $input): array
    {
        $this->permissions->requirePermission($actor, 'auto.use');
        $uid = $this->uid($uid);
        $action = $input['action'] ?? null;
        $command = $input['command_id'] ?? null;
        $version = $input['expected_version'] ?? null;
        if (!is_string($command) || !is_int($version) || !is_string($action)
            || !in_array($action, ['create','rename','archive','restore','assign','revoke'], true)
            || ($action === 'create' ? $version !== 0 : $version < 1)) {
            throw new InvalidArgumentException('Укажите действие, идентификатор команды и текущую версию');
        }
        $title = in_array($action, ['create','rename'], true) ? $this->title($input['title'] ?? null) : null;
        $target = in_array($action, ['assign','revoke'], true) ? ($input['user_id'] ?? null) : null;
        if (in_array($action, ['assign','revoke'], true) && (!is_int($target) || $target < 1 || $target === $actor)) {
            throw new InvalidArgumentException('Укажите существующего участника');
        }
        $newRole = $action === 'assign' ? ($input['role'] ?? null) : null;
        $finance = $action === 'assign' ? ($input['can_view_finance'] ?? false) : false;
        if ($action === 'assign' && (!in_array($newRole, ['family','manager','driver'], true) || !is_bool($finance))) {
            throw new InvalidArgumentException('Некорректная роль или доступ к расходам');
        }
        $mode = $action === 'create' ? ($input['usage_mode'] ?? null) : null;
        $zone = $action === 'create' ? ($input['time_zone'] ?? 'UTC') : null;
        $currency = $action === 'create' ? ($input['currency_code'] ?? 'RUB') : null;
        if ($action === 'create') {
            self::validateSettings($mode, $zone, $currency);
        }
        $snapshot = $action === 'create' ? null : $this->readable($actor)->where('v.uid', '=', $uid)->firstRow();
        if ($action !== 'create' && $snapshot === null) throw $this->notFound();
        $owner = $action === 'create' ? $actor : (int) $snapshot['owner_user_id'];
        if ($owner <= 0) throw new DomainException('У машины нет активного владельца', 409);
        // Все записи и отзывы этой машины берут одну блокировку владельца до чтения ACL.
        $accounts = $target !== null ? [$owner, $actor, $target] : [$owner, $actor];
        return (new AccountStateTransaction($this->db))->run($accounts, function () use (
            $actor, $owner, $uid, $action, $command, $version, $target, $title, $newRole, $finance, $mode, $zone, $currency
        ): array {
            $this->permissions->requirePermission($actor, 'auto.use');
            $row = $this->vehicles()->where('v.uid', '=', $uid)->firstRow();
            $id = (int) ($row['id'] ?? 0);
            if ($action === 'create') {
                if ($row !== null && (int) $row['owner_user_id'] !== $actor) throw $this->notFound();
            } else {
                if ($row === null || (int) $row['owner_user_id'] !== $owner) throw $this->notFound();
                $member = $actor === $owner ? null : $this->assignment($id, $actor);
                $currentRole = $actor === $owner ? 'owner' : ($member['role'] ?? null);
                if ($currentRole === null) throw $this->notFound();
                if ($target === $owner) throw new InvalidArgumentException('Владелец не назначается через состав');
                if ($currentRole === 'manager' && in_array($action, ['assign','revoke'], true)) {
                    $targetRole = $this->assignment($id, $target)['role'] ?? null;
                    if (($action === 'assign' ? $newRole !== 'driver' || ($targetRole !== null && $targetRole !== 'driver')
                        : $targetRole !== 'driver') || ($finance && (int) $member['can_view_finance'] !== 1)) {
                        throw new DomainException('Управляющий может изменять только назначения водителей без расширения своих прав', 403);
                    }
                } elseif ($currentRole !== 'owner' && !($currentRole === 'manager' && $action === 'rename')) {
                    throw new DomainException('Недостаточно прав для изменения машины', 403);
                }
            }

            $hash = $this->commands->requestHash(compact('action','uid','version','title','target','newRole','finance','mode','zone','currency'));
            $receipt = $this->commands->acquire($this->db, 'user:' . $actor, $command, 'auto',
                $action, 'vehicle', $uid, $hash);
            if (!$receipt['owner']) return $this->commands->storedResponse($receipt['record']);

            if ($action === 'create' ? $row !== null : (int) $row['version'] !== $version) {
                throw new DomainException('Версия карточки изменилась; обновите данные', 409);
            }
            $archived = (bool) ($row['archived'] ?? false);
            if ($archived && !in_array($action, ['restore','revoke'], true) || !$archived && $action === 'restore') {
                throw new DomainException('Действие недоступно в текущем состоянии машины', 409);
            }
            $newVersion = $version + 1;
            if ($action === 'create') {
                $id = $this->insertOwnedVehicle($actor, $uid, $title, $mode, $zone, $currency);
            } else {
                if ($action === 'assign') {
                    if ($row['usage_mode'] === 'personal' ? $newRole !== 'family' : $newRole === 'family') {
                        throw new InvalidArgumentException('Роль не соответствует режиму машины');
                    }
                    $this->permissions->requirePermission($target, 'auto.use');
                    $active = ORM::fromTable($this->db, 'auto_vehicle_assignments', 'a', 'a.id')
                        ->where('a.vehicle_id', '=', $id)->where('a.active_marker', '=', 1)->limit(100)->rows();
                    if (count($active) >= 100 && $this->assignment($id, $target) === null) {
                        throw new DomainException('Достигнут предел назначений этой машины', 409);
                    }
                }
                if (in_array($action, ['assign','revoke'], true)) {
                    $assignment = $this->assignment($id, $target);
                    if ($assignment !== null) {
                        $assignment['ended_at'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
                        $assignment['active_marker'] = null;
                        $this->write((new VehicleAssignment($this->named($assignment)))->update());
                    } elseif ($action === 'revoke') {
                        throw new DomainException('Участник уже отозван', 409);
                    }
                    if ($action === 'assign') {
                        $this->write((new VehicleAssignment(['vehicle_id'=>$id,'user_id'=>$target,
                            'role'=>$newRole,'can_view_finance'=>(int) $finance,'assigned_by'=>$actor]))->insert());
                    }
                }
                $row['version'] = $newVersion;
                if ($action === 'rename') $row['title'] = $title;
                if ($action === 'archive' || $action === 'restore') $row['archived'] = (int) ($action === 'archive');
                $this->write((new Vehicle($this->named($row)))->update());
            }
            $events = ['create'=>'created','rename'=>'renamed','archive'=>'archived',
                'restore'=>'restored','assign'=>'assigned','revoke'=>'revoked'];
            if ($action !== 'create') {
                $this->write((new VehicleEvent(['vehicle_id'=>$id,'actor_user_id'=>$actor,
                    'event_type'=>$events[$action],'subject_user_id'=>$target,'version'=>$newVersion]))->insert());
            }
            $result = ['uid'=>$uid,'version'=>$newVersion,'replayed'=>false];
            $this->commands->complete($this->db, (int) $receipt['record']['id'], $receipt['token'],
                MutationCommandStore::STATUS_APPLIED, $result, $newVersion);
            return $result;
        });
    }

    /** Используется командами создания и восстановления личной копии. */
    public static function validateSettings(mixed $mode, mixed $zone, mixed $currency): void
    {
        if (!in_array($mode, ['personal','fleet'], true) || !is_string($zone)
            || !in_array($zone, DateTimeZone::listIdentifiers(), true) || !is_string($currency)
            || !preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new InvalidArgumentException('Укажите режим, часовой пояс IANA и код валюты');
        }
    }

    /** Вызывать только в действующей транзакции с блокировкой аккаунта владельца. */
    public function insertOwnedVehicle(int $actor, string $uid, string $title, string $mode, string $zone,
        string $currency, bool $archived = false): int
    {
        if (!$this->db->inTransaction()) throw new \LogicException('Нужна транзакция создания машины');
        $this->permissions->requirePermission($actor, 'auto.use');
        self::validateSettings($mode,$zone,$currency);
        $this->write((new Vehicle(['uid'=>$this->uid($uid),'owner_user_id'=>$actor,'title'=>$this->title($title),
            'usage_mode'=>$mode,'time_zone'=>$zone,'currency_code'=>$currency,'archived'=>(int)$archived]))->insert());
        $id = (int)$this->db->lastInsertId();
        $this->write((new VehicleEvent(['vehicle_id'=>$id,'actor_user_id'=>$actor,
            'event_type'=>'created','version'=>1]))->insert());
        return $id;
    }

    private function assignment(int $vehicle, int $user): ?array
    {
        return ORM::fromTable($this->db, 'auto_vehicle_assignments', 'a', 'a.id', 'a.vehicle_id', 'a.user_id',
            'a.role', 'a.can_view_finance', 'a.assigned_by', 'a.ended_at', 'a.active_marker')
            ->where('a.vehicle_id', '=', $vehicle)->where('a.user_id', '=', $user)
            ->where('a.active_marker', '=', 1)->firstRow();
    }

    private function named(array $row): array
    {
        return array_filter($row, is_string(...), ARRAY_FILTER_USE_KEY);
    }

    private function write(array $query): void
    {
        $this->db->execute($query['query'], $query['parameters']);
    }

    private function project(array $row): array
    {
        return ['uid'=>$row['uid'],'title'=>$row['title'],'usage_mode'=>$row['usage_mode'],
            'time_zone'=>$row['time_zone'],'currency_code'=>$row['currency_code'],
            'archived'=>(bool) $row['archived'],'version'=>(int) $row['version']];
    }

    private function uid(string $uid): string
    {
        if (!preg_match('/^[0-9a-f]{32}$/D', $uid)) throw $this->notFound();
        return $uid;
    }

    private function title(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('Укажите название машины');
        }
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 120 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException('Укажите название до 120 символов');
        }
        return $value;
    }

    private function notFound(): DomainException
    {
        return new DomainException('Машина не найдена или недоступна', 404);
    }
}
