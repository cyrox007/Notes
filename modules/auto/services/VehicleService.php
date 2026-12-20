<?php

declare(strict_types=1);

namespace Modules\Auto\Services;

use App\Services\AccountStateTransaction;
use App\Services\PermissionService;
use Core\DatabaseManager;
use Core\MutationCommandStore;
use Core\ORM;
use Core\RouteTemplate;
use Core\WorkspaceSearchProvider;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use Modules\Auto\Models\MaintenanceEntry;
use Modules\Auto\Models\OdometerEvent;
use Modules\Auto\Models\Refuel;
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

    private function vehicles(string ...$columns): ORM
    {
        return ORM::fromTable($this->db, 'auto_vehicles', 'v', ...($columns === [] ? self::COLUMNS : $columns));
    }

    private function readable(int $actor, string ...$columns): ORM
    {
        return $this->vehicles(...$columns)->whereGroup(static fn (ORM $access) => $access
            ->where('v.owner_user_id', '=', $actor)->whereExists(
                'auto_vehicle_assignments', 'a', static fn (ORM $assignment) => $assignment
                    ->whereColumn('a.vehicle_id', '=', 'v.id')
                    ->where('a.user_id', '=', $actor)->where('a.active_marker', '=', 1),
                true,
            ));
    }

    public function searchCandidateIds(int $actor, string $query, int $limit): array
    {
        $query = trim($query);
        if ($query === '' || !mb_check_encoding($query, 'UTF-8')
            || mb_strlen($query, 'UTF-8') > WorkspaceSearchProvider::MAX_QUERY_LENGTH
            || preg_match('/[\x00-\x1f\x7f]/', $query) === 1
            || $limit < 1 || $limit > WorkspaceSearchProvider::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Некорректный запрос поиска машин');
        }
        $this->permissions->requirePermission($actor, 'auto.use');
        $rows = $this->readable($actor, 'v.uid')->where('v.archived', '=', 0)
            ->whereContainsLiteral('v.title', $query)->orderBy('v.id', 'DESC')->limit($limit)->rows();
        return array_values(array_filter(array_column($rows, 'uid'), self::isVehicleUid(...)));
    }

    public function resolveSearchResults(int $actor, array $uids, ?string $searchQuery = null): array
    {
        if (!array_is_list($uids) || count($uids) > WorkspaceSearchProvider::MAX_CANDIDATES
            || array_filter($uids, static fn (mixed $uid): bool => !self::isVehicleUid($uid)) !== []) {
            throw new InvalidArgumentException('Некорректный пакет поиска машин');
        }
        $this->permissions->requirePermission($actor, 'auto.use');
        if ($uids === []) return [];
        $wanted = array_fill_keys($uids, true);
        $scope = $this->readable($actor, 'v.uid', 'v.title')->where('v.archived', '=', 0);
        if ($searchQuery !== null) $scope->whereContainsLiteral('v.title', $searchQuery);
        $rows = $scope
            ->whereGroup(static function (ORM $matches) use ($wanted): void {
                foreach (array_keys($wanted) as $uid) $matches->whereOR('v.uid', '=', (string) $uid);
            })->limit(WorkspaceSearchProvider::MAX_CANDIDATES)->rows();
        $result = [];
        foreach ($rows as $row) {
            $uid = $row['uid'];
            if (!isset($wanted[$uid])) continue;
            $result[$uid] = ['uid' => $uid, 'title' => $row['title'],
                'href' => RouteTemplate::normalize('/auto') . '?vehicle=' . rawurlencode($uid)];
        }
        return $result;
    }

    /** @return array{uid:string,title:string} */
    public function readVehicleMetadata(int $actor, string $uid): array
    {
        $value = $this->resolveSearchResults($actor, [$uid])[$uid] ?? throw $this->notFound();
        return ['uid' => $value['uid'], 'title' => $value['title']];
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

    public function automationVehicles(int $actor, string $query, int $offset): array
    {
        $this->permissions->requirePermission($actor,'auto.use');
        $rows = $this->vehicles('v.uid','v.title')->where('v.owner_user_id','=',$actor)
            ->where('v.usage_mode','=','personal')->where('v.archived','=',0);
        if ($query !== '') $rows->whereContainsLiteral('v.title',$query);
        return $rows->orderBy('v.id','DESC')->offset($offset)->limit(51)->rows();
    }

    /** Автоматизация ТО доступна только владельцу активного личного автомобиля. */
    public function automationVehicle(int $actor, string $uid, bool $lock = true): array
    {
        $this->permissions->requirePermission($actor, 'auto.use');
        $query = $this->vehicles()->where('v.uid', '=', $this->uid($uid))
            ->where('v.owner_user_id', '=', $actor)->where('v.usage_mode', '=', 'personal')->where('v.archived', '=', 0);
        return ($lock ? $query->firstRowForUpdate() : $query->firstRow()) ?? throw $this->notFound();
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

    private function odometerReplacements(int $vehicle): ORM
    {
        return ORM::fromTable($this->db,'auto_odometer_events','o','o.id','o.occurred_at',
            'o.old_odometer_m','o.new_odometer_m')
            ->where('o.vehicle_id','=',$vehicle)->where('o.event_type','=','replaced');
    }

    /** Минута замены принадлежит новому счётчику. Старый журнал переопределять не нужно. */
    public function odometerEpochAt(int $vehicle, string $time): int
    {
        return (int)($this->odometerReplacements($vehicle)->where('o.occurred_at','<=',$time)
            ->orderBy('o.occurred_at','DESC')->firstRow()['id'] ?? 0);
    }

    /** При отсутствии замен старые строки относятся к исходному счётчику (эпоха 0). */
    public function annotateOdometerEpochs(int $vehicle, array $rows): array
    {
        if ($rows === []) return $rows;
        $times = array_column($rows,'occurred_at');
        $from = min($times);
        $until = max($times);
        $epoch = $this->odometerEpochAt($vehicle,$from);
        $changes = $this->odometerReplacements($vehicle)->where('o.occurred_at','>',$from)
            ->where('o.occurred_at','<=',$until)->orderBy('o.occurred_at','ASC')->limit(501)->rows();
        if (count($changes) > 500) {
            throw new DomainException('Сократите период: слишком много замен счётчика',409);
        }
        foreach ($rows as &$row) {
            $row['odometer_epoch'] = $epoch;
            foreach ($changes as $change) {
                if ($change['occurred_at'] > $row['occurred_at']) break;
                $row['odometer_epoch'] = (int)$change['id'];
            }
        }
        unset($row);
        return $rows;
    }

    /** Два журнала используют одни ограничения выборки и проверки общего пробега. */
    private function odometerSamples(int $vehicle, string $journal, string ...$columns): ORM
    {
        if ($journal === 'refuel') {
            return ORM::fromTable($this->db,'auto_refuels','j',...$columns)
                ->joinTable('auto_fuel_systems','s','j.fuel_system_id','s.id')
                ->where('s.vehicle_id','=',$vehicle);
        }
        return ORM::fromTable($this->db,'auto_maintenance','j',...$columns)->where('j.vehicle_id','=',$vehicle);
    }

    /** Показание и граница текущей эпохи из одного снимка для сроков ТО. */
    public function latestOdometerSnapshot(int $vehicle): array
    {
        $boundary = $this->odometerReplacements($vehicle)->orderBy('o.occurred_at','DESC')->firstRow();
        $latest = ['occurred_at'=>$boundary['occurred_at'] ?? '', 'odometer_m'=>$boundary['new_odometer_m'] ?? 0];
        foreach (['refuel','maintenance'] as $journal) {
            $samples = $this->odometerSamples($vehicle,$journal,'j.occurred_at','j.odometer_m');
            if ($boundary !== null) $samples->where('j.occurred_at','>=',$boundary['occurred_at']);
            $sample = $samples->orderBy('j.occurred_at','DESC')->firstRow();
            if ($sample !== null && $sample['occurred_at'] >= $latest['occurred_at']) $latest = $sample;
        }
        return ['odometer_m'=>(int)$latest['odometer_m'],'since'=>$boundary['occurred_at'] ?? null];
    }

    public function latestKnownOdometer(int $vehicle): int
    {
        return $this->latestOdometerSnapshot($vehicle)['odometer_m'];
    }

    /** Проверяется при общей блокировке машины для обоих журналов.
     * При исправлении не сверяем запись с её прежним показанием. */
    public function requireConsistentOdometer(int $vehicle, string $time, int $distance,
        ?string $skipJournal = null, ?string $skipUid = null): void
    {
        $from = $this->odometerReplacements($vehicle)->where('o.occurred_at','<=',$time)
            ->orderBy('o.occurred_at','DESC')->firstRow();
        $until = $this->odometerReplacements($vehicle)->where('o.occurred_at','>',$time)
            ->orderBy('o.occurred_at','ASC')->firstRow();
        if (($from !== null && ($distance < (int)$from['new_odometer_m']
                || ($time === $from['occurred_at'] && $distance !== (int)$from['new_odometer_m'])))
            || ($until !== null && $distance > (int)$until['old_odometer_m'])) {
            throw new DomainException('Показание выходит за границы работы этого счётчика',409);
        }
        foreach ([['<=','>'],['>=','<']] as [$timeOp,$odometerOp]) {
            foreach (['refuel','maintenance'] as $journal) {
                $sample = $this->odometerSamples($vehicle,$journal,'j.id')
                    ->where('j.occurred_at',$timeOp,$time)->where('j.odometer_m',$odometerOp,$distance);
                if ($from !== null) $sample->where('j.occurred_at','>=',$from['occurred_at']);
                if ($until !== null) $sample->where('j.occurred_at','<',$until['occurred_at']);
                if ($skipJournal === $journal && $skipUid !== null) $sample->where('j.uid','<>',$skipUid);
                if ($sample->firstRow() !== null) {
                    throw new DomainException('Общий одометр конфликтует с журналом машины',409);
                }
            }
        }
    }

    public static function canCorrectOdometer(int $actor, string $role, mixed $author): bool
    {
        return in_array($role,['owner','manager'],true) || $actor === (int)$author;
    }

    public function odometerHistory(int $actor, string $uid, int $before): array
    {
        $access = $this->journalAccess($actor,$uid);
        $vehicle = $access['vehicle'];
        $id = (int)$vehicle['id'];
        $query = ORM::fromTable($this->db,'auto_odometer_events','o','o.id','o.actor_user_id','o.event_type',
            'o.created_at','o.occurred_at','o.old_odometer_m','o.new_odometer_m','o.reason','o.vehicle_version')
            ->where('o.vehicle_id','=',$id);
        if ($before > 0) $query->where('o.id','<',$before);
        $items = $query->orderBy('o.id','DESC')->limit(self::PAGE+1)->rows();
        $next = count($items) > self::PAGE ? (int)$items[self::PAGE-1]['id'] : null;
        $canManage = in_array($access['role'],['owner','manager'],true);
        $items = array_map(static function (array $row) use ($canManage,$actor): array {
            unset($row['id']);
            if (!$canManage && (int)$row['actor_user_id'] !== $actor) unset($row['reason']);
            return $row;
        },array_slice($items,0,self::PAGE));
        $current = $this->journalAccess($actor,$uid);
        if ($current['role'] !== $access['role'] || (int)$current['vehicle']['version'] !== (int)$vehicle['version']) {
            throw new DomainException('История одометра изменилась; обновите данные',409);
        }
        return ['items'=>$items,'next_cursor'=>$next,'time_zone'=>$vehicle['time_zone']];
    }

    public function changeOdometer(int $actor, string $uid, array $input): array
    {
        $action = $input['action'] ?? null;
        $version = $input['expected_version'] ?? null;
        $command = $input['command_id'] ?? null;
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if (!in_array($action,['correct_refuel','correct_maintenance','replace_odometer'],true)
            || !is_int($version) || $version < 1 || !is_string($command)
            || $reason === '' || !mb_check_encoding($reason,'UTF-8') || mb_strlen($reason)>240
            || preg_match('/[\x00-\x1F\x7F]/',$reason)) {
            throw new InvalidArgumentException('Укажите действие, текущую версию и причину изменения');
        }
        $replace = $action === 'replace_odometer';
        $entryUid = $replace ? null : JournalInput::uid($input['entry_uid'] ?? null);
        $new = JournalInput::milli($input['odometer_km'] ?? null);
        $old = $replace ? JournalInput::milli($input['old_odometer_km'] ?? null) : null;
        return $this->withJournalWrite($actor,$uid,function (array $access) use (
            $actor,$uid,$input,$action,$command,$reason,$version,$replace,$entryUid,$new,$old
        ): array {
            $vehicle = $access['vehicle'];
            $id = (int)$vehicle['id'];
            $manager = in_array($access['role'],['owner','manager'],true);
            if ($replace && !$manager) throw new DomainException('Замена доступна владельцу или управляющему',403);
            if ((bool)$vehicle['archived']) throw new DomainException('Архивная машина доступна только для чтения',409);
            $entry = null;
            $journal = $action === 'correct_refuel' ? 'refuel' : 'maintenance';
            if (!$replace) {
                $entry = $this->odometerSamples($id,$journal,'j.*')->where('j.uid','=',$entryUid)->firstRow()
                    ?? throw new DomainException('Запись автомобильного журнала не найдена',404);
                if (!self::canCorrectOdometer($actor,$access['role'],$entry['actor_user_id'])) {
                    throw new DomainException('Можно исправить только собственную запись',403);
                }
            }
            $receipt = $this->commands->acquire($this->db,'user:'.$actor,$command,'auto',$action,'vehicle',$uid,
                $this->commands->requestHash($input));
            if (!$receipt['owner']) return $this->commands->storedResponse($receipt['record']);
            if ((int)$vehicle['version'] !== $version) throw new DomainException('Версия карточки изменилась; обновите данные',409);
            if ($replace) {
                $at = JournalInput::time($input['at'] ?? null,$vehicle['time_zone']);
                if ($at > gmdate('Y-m-d H:i:s') || $old < $this->latestKnownOdometer($id)) {
                    throw new DomainException('Проверьте время замены и последнее показание старого счётчика',409);
                }
                foreach (['refuel','maintenance'] as $source) {
                    if ($this->odometerSamples($id,$source,'j.id')->where('j.occurred_at','>=',$at)->firstRow() !== null) {
                        throw new DomainException('Замена должна быть позже уже записанных показаний',409);
                    }
                }
                if ($this->odometerReplacements($id)->where('o.occurred_at','>=',$at)->firstRow() !== null) {
                    throw new DomainException('Уже есть замена счётчика на это время или позже',409);
                }
                $event = 'replaced';
            } else {
                $at = $entry['occurred_at'];
                if ($at > gmdate('Y-m-d H:i:s')) throw new InvalidArgumentException('Нельзя исправить будущее показание');
                $old = (int)$entry['odometer_m'];
                if ($old === $new) throw new InvalidArgumentException('Новое показание должно отличаться от прежнего');
                if ($journal === 'maintenance' && $entry['due_odometer_m'] !== null && $new >= (int)$entry['due_odometer_m']) {
                    throw new InvalidArgumentException('Показание должно быть меньше заданного в записи срока обслуживания');
                }
                $this->requireConsistentOdometer($id,$at,$new,$journal,$entryUid);
                $data = $this->named($entry);
                $data['odometer_m'] = $new;
                $this->write(($journal === 'refuel' ? new Refuel($data) : new MaintenanceEntry($data))->update());
                $event = $journal === 'refuel' ? 'refuel_corrected' : 'maintenance_corrected';
            }
            $vehicle['version'] = $version+1;
            $this->write((new Vehicle($vehicle))->update());
            $this->write((new OdometerEvent(['vehicle_id'=>$id,'actor_user_id'=>$actor,'vehicle_version'=>$version+1,
                'event_type'=>$event,'entry_uid'=>$entryUid,'occurred_at'=>$at,'old_odometer_m'=>$old,
                'new_odometer_m'=>$new,'reason'=>$reason,
                'created_at'=>(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u')]))->insert());
            $result = ['uid'=>$uid,'version'=>$version+1,'replayed'=>false];
            $this->commands->complete($this->db,(int)$receipt['record']['id'],$receipt['token'],
                MutationCommandStore::STATUS_APPLIED,$result,$version+1);
            return $result;
        });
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

    private static function isVehicleUid(mixed $uid): bool
    {
        return is_string($uid) && preg_match('/^[0-9a-f]{32}$/D', $uid) === 1;
    }

    private function uid(string $uid): string
    {
        if (!self::isVehicleUid($uid)) throw $this->notFound();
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
