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
use Modules\Auto\Models\FuelSystem;
use Modules\Auto\Models\Refuel;

final class FuelJournalService
{
    private const array UNITS = ['gasoline'=>['l'], 'lpg'=>['l'], 'cng'=>['kg','m3']];
    private const array SYSTEM_COLUMNS = [
        's.id','s.uid','s.vehicle_id','s.fuel_type','s.fuel_unit','s.title','s.started_at','s.ended_at','s.actor_user_id',
    ];
    private const int LIMIT = 50;
    private readonly VehicleService $vehicles;
    private readonly MutationCommandStore $commands;

    public function __construct(private readonly DatabaseManager $db)
    {
        $this->vehicles = new VehicleService($db);
        $this->commands = new MutationCommandStore();
    }

    private function systems(int $vehicle): ORM
    {
        return ORM::fromTable($this->db, 'auto_fuel_systems','s',...self::SYSTEM_COLUMNS)
            ->where('s.vehicle_id', '=', $vehicle);
    }

    public function listing(int $actor, string $vehicleUid, ?string $systemUid, ?string $before = null): array
    {
        $access = $this->vehicles->journalAccess($actor, $vehicleUid);
        $vehicle = $access['vehicle'];
        $id = (int) $vehicle['id'];
        $systems = $this->systems($id)->orderBy('s.id','DESC')->limit(100)->rows();
        $items = array_map(static fn (array $row): array => array_intersect_key($row, array_flip(
            ['uid','fuel_type','fuel_unit','title','started_at','ended_at']
        )), $systems);
        $result = ['systems'=>$items,'role'=>$access['role'],'can_view_finance'=>$access['can_view_finance'],
            'archived'=>(bool) $vehicle['archived'],'time_zone'=>$vehicle['time_zone'],'currency_code'=>$vehicle['currency_code']];
        if ($systemUid !== null) {
            $system = $this->systems($id)->where('s.uid','=',$this->uid($systemUid))->firstRow()
                ?? throw new DomainException('Топливная система не найдена',404);
            $columns = ['r.uid','r.occurred_at','r.actor_user_id','r.quantity_milli','r.fuel_unit','r.odometer_m',
                'r.trip_m','r.distance_basis','r.is_full','r.reset_confirmed'];
            if ($access['can_view_finance']) $columns = [...$columns,'r.cost_amount','r.currency_code'];
            $query = ORM::fromTable($this->db,'auto_refuels','r',...$columns)
                ->where('r.fuel_system_id','=',(int)$system['id']);
            if ($before !== null) {
                if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$before)) {
                    throw new InvalidArgumentException('Некорректная страница заправок');
                }
                $query->where('r.occurred_at','<',$before);
            }
            $rows = $query->orderBy('r.occurred_at','DESC')->limit(self::LIMIT+1)->rows();
            $history = array_map(static fn (array $row): array => array_filter($row,is_string(...),ARRAY_FILTER_USE_KEY),
                array_slice($rows,0,self::LIMIT));
            $result += ['refuels'=>$history,'next_cursor'=>count($rows)>self::LIMIT
                ? $history[array_key_last($history)]['occurred_at'] : null];
            if ($before === null) {
                // Latest two full anchors determine the exact candidate window; do not call a truncated cycle measured.
                $anchors = ORM::fromTable($this->db,'auto_refuels','r','r.occurred_at')
                    ->where('r.fuel_system_id','=',(int)$system['id'])->where('r.is_full','=',1)
                    ->orderBy('r.occurred_at','DESC')->limit(2)->rows();
                $cycleRows = [];
                if (count($anchors) === 2) {
                    $cycleRows = ORM::fromTable($this->db,'auto_refuels','r',...array_slice($columns,0,10))
                        ->where('r.fuel_system_id','=',(int)$system['id'])
                        ->where('r.occurred_at','>=',$anchors[1]['occurred_at'])
                        ->orderBy('r.occurred_at','ASC')->limit(502)->rows();
                }
                $result['cycle'] = count($cycleRows) > 500
                    ? ['quality'=>'unknown','rate_l_100km'=>null,'reason'=>'Цикл превышает лимит расчёта']
                    : FuelCycle::latest($system['fuel_type'],$cycleRows);
            }
        }
        // Do not return old financial projection after revocation or a scope change.
        $now = $this->vehicles->journalAccess($actor,$vehicleUid);
        if ($now['role'] !== $access['role'] || $now['can_view_finance'] !== $access['can_view_finance']) {
            throw new DomainException('Права на журнал изменились',403);
        }
        return $result;
    }

    public function change(int $actor, string $vehicleUid, array $input): array
    {
        $action = $input['action'] ?? null;
        $command = $input['command_id'] ?? null;
        if (!in_array($action, ['add_system','retire_system','refuel'], true) || !is_string($command)) {
            throw new InvalidArgumentException('Некорректная команда журнала');
        }
        $entryUid = $this->uid($input['uid'] ?? null);
        return $this->vehicles->withJournalWrite($actor,$vehicleUid,function(array $access) use (
            $actor,$vehicleUid,$input,$action,$command,$entryUid
        ): array {
            $vehicle = $access['vehicle'];
            $id = (int) $vehicle['id'];
            if ($action !== 'refuel' && !in_array($access['role'],['owner','manager'],true)) {
                throw new DomainException('Настройка топлива доступна владельцу или управляющему',403);
            }
            if ((bool)$vehicle['archived']) throw new DomainException('Архивная машина доступна только для чтения',409);
            $receipt = $this->commands->acquire($this->db,'user:'.$actor,$command,'auto',$action,'vehicle',$vehicleUid,
                $this->commands->requestHash($input));
            if (!$receipt['owner']) return $this->commands->storedResponse($receipt['record']);
            $time = $this->time($input['at'] ?? null,$vehicle['time_zone']);
            if ($action === 'add_system') {
                $type = $input['fuel_type'] ?? null;
                $unit = $input['fuel_unit'] ?? null;
                $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
                if (!is_string($type) || !in_array($unit,self::UNITS[$type] ?? [],true) || $title === ''
                    || !mb_check_encoding($title,'UTF-8') || mb_strlen($title)>80
                    || preg_match('/[\x00-\x1F\x7F]/',$title)) {
                    throw new InvalidArgumentException('Укажите название, тип топлива и допустимую единицу');
                }
                if (count($this->systems($id)->limit(100)->rows()) >= 100) {
                    throw new DomainException('Достигнут предел топливных систем',409);
                }
                $this->write((new FuelSystem(['uid'=>$entryUid,'vehicle_id'=>$id,'fuel_type'=>$type,'fuel_unit'=>$unit,
                    'title'=>$title,'started_at'=>$time,'actor_user_id'=>$actor]))->insert());
            } else {
                $systemUid = $action === 'retire_system' ? $entryUid : $this->uid($input['system_uid'] ?? null);
                $system = $this->systems($id)->where('s.uid','=',$systemUid)->firstRow()
                    ?? throw new DomainException('Топливная система не найдена',404);
                $sid = (int) $system['id'];
                if ($action === 'retire_system') {
                    if ($system['ended_at'] !== null || $time <= $system['started_at']
                        || ORM::fromTable($this->db,'auto_refuels','r','r.id')->where('r.fuel_system_id','=',$sid)
                            ->where('r.occurred_at','>=',$time)->firstRow() !== null) {
                        throw new DomainException('Дата снятия не может пересечь сохранённые заправки',409);
                    }
                    $system['ended_at'] = $time;
                    $this->write((new FuelSystem(array_filter($system,is_string(...),ARRAY_FILTER_USE_KEY)))->update());
                } else {
                    $this->record($actor,$vehicle,$system,$time,$entryUid,$input);
                }
            }
            $result = ['uid'=>$entryUid,'replayed'=>false];
            $this->commands->complete($this->db,(int)$receipt['record']['id'],$receipt['token'],
                MutationCommandStore::STATUS_APPLIED,$result,null);
            return $result;
        });
    }

    private function record(int $actor,array $vehicle,array $system,string $time,string $uid,array $input): void
    {
        if ($time < $system['started_at'] || ($system['ended_at'] !== null && $time >= $system['ended_at'])) {
            throw new DomainException('Дата заправки вне периода использования этой системы',409);
        }
        if ($time > gmdate('Y-m-d H:i:s',time()+300)) {
            throw new InvalidArgumentException('Заправку нельзя записать в будущем');
        }
        $amount = $this->milli($input['quantity'] ?? null);
        $distance = $this->milli($input['odometer_km'] ?? null);
        $trip = ($input['trip_km'] ?? '') === '' ? null : $this->milli($input['trip_km']);
        $basis = $input['distance_basis'] ?? 'unknown';
        $full = $input['is_full'] ?? null;
        $reset = $input['reset_confirmed'] ?? false;
        $cost = ($input['cost'] ?? '') === '' ? null : $input['cost'];
        if ($amount<1 || !in_array($basis,['fuel_only','known_fuel','mostly_fuel','unknown'],true)
            || !is_bool($full) || !is_bool($reset) || ($cost !== null
                && (!is_string($cost) || !preg_match('/^\d{1,12}(?:[.,]\d{1,4})?$/D',$cost)))
            || ($basis === 'known_fuel' && $trip === null)) {
            throw new InvalidArgumentException('Некорректные данные заправки');
        }
        $sid = (int)$system['id'];
        if (ORM::fromTable($this->db,'auto_refuels','r','r.id')->where('r.fuel_system_id','=',$sid)
            ->where('r.occurred_at','=',$time)->firstRow() !== null) {
            throw new DomainException('На это время уже записана заправка в этом контуре',409);
        }
        foreach ([['<=','>'],['>=','<']] as [$at,$distanceOperator]) {
            $conflict = ORM::fromTable($this->db,'auto_refuels','r','r.id')
                ->joinTable('auto_fuel_systems','s','r.fuel_system_id','s.id')
                ->where('s.vehicle_id','=',(int)$vehicle['id'])->where('r.occurred_at',$at,$time)
                ->where('r.odometer_m',$distanceOperator,$distance)->firstRow();
            if ($conflict !== null) throw new DomainException('Общий одометр конфликтует с журналом машины',409);
        }
        $this->write((new Refuel(['uid'=>$uid,'fuel_system_id'=>$sid,'actor_user_id'=>$actor,'occurred_at'=>$time,
            'quantity_milli'=>$amount,'fuel_unit'=>$system['fuel_unit'],'cost_amount'=>$cost === null ? null : str_replace(',','.',$cost),
            'currency_code'=>$vehicle['currency_code'],'odometer_m'=>$distance,'trip_m'=>$trip,'distance_basis'=>$basis,
            'is_full'=>(int)$full,'reset_confirmed'=>(int)$reset]))->insert());
    }

    private function milli(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/^(\d{1,9})(?:[.,](\d{1,3}))?$/D',$value,$m)) {
            throw new InvalidArgumentException('Укажите неотрицательное число с точностью до трёх знаков');
        }
        return (int)$m[1]*1000+(int)str_pad($m[2] ?? '',3,'0');
    }

    private function time(mixed $value,string $zone): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D',$value)) {
            throw new InvalidArgumentException('Укажите дату и время по часовому поясу машины');
        }
        $local = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,new DateTimeZone($zone));
        if (!$local || $local->format('Y-m-d\TH:i') !== $value || (int)$local->format('Y') < 1900) {
            throw new InvalidArgumentException('Некорректная дата или время');
        }
        return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function uid(mixed $uid): string
    {
        if (!is_string($uid) || !preg_match('/^[a-f0-9]{32}$/D',$uid)) {
            throw new InvalidArgumentException('Некорректный идентификатор журнала');
        }
        return $uid;
    }

    private function write(array $query): void
    {
        $this->db->execute($query['query'],$query['parameters']);
    }
}
