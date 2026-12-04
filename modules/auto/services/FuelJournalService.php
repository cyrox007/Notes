<?php

declare(strict_types=1);

namespace Modules\Auto\Services;

use Core\DatabaseManager;
use Core\MutationCommandStore;
use Core\ORM;
use DomainException;
use InvalidArgumentException;
use Modules\Auto\Models\FuelForecast;
use Modules\Auto\Models\FuelPreference;
use Modules\Auto\Models\FuelSystem;
use Modules\Auto\Models\Refuel;

final class FuelJournalService
{
    public const array UNITS = ['gasoline'=>['l'], 'lpg'=>['l'], 'cng'=>['kg','m3']];
    public const array DISTANCE_BASES = ['fuel_only','known_fuel','mostly_fuel','unknown'];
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
        $nowUtc = gmdate('Y-m-d H:i:s');
        $active = [];
        $items = [];
        foreach ($systems as $row) {
            $available = self::activeAt($row,$nowUtc);
            $items[] = array_intersect_key($row, array_flip(['uid','fuel_type','fuel_unit','title','started_at','ended_at']))
                + ['can_prefer'=>$available,'effective_state'=>$available ? 'active'
                    : ($row['started_at'] > $nowUtc ? 'planned' : 'ended')];
            if ($available) $active[(int)$row['id']] = $row['uid'];
        }
        $preferences = $this->preferenceRow($id);
        $result = ['systems'=>$items,'role'=>$access['role'],'can_view_finance'=>$access['can_view_finance'],
            'archived'=>(bool) $vehicle['archived'],'time_zone'=>$vehicle['time_zone'],'currency_code'=>$vehicle['currency_code'],
            'fuel_preference'=>['primary_uid'=>$active[(int)($preferences['primary_system_id'] ?? 0)] ?? null,
                'secondary_uid'=>$active[(int)($preferences['secondary_system_id'] ?? 0)] ?? null,
                'version'=>(int)($preferences['version'] ?? 0)]];
        if ($systemUid !== null) {
            $system = $this->systems($id)->where('s.uid','=',JournalInput::uid($systemUid))->firstRow()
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
            foreach ($history as &$entry) {
                $entry['can_correct_odometer'] = !$result['archived']
                    && VehicleService::canCorrectOdometer($actor,$access['role'],$entry['actor_user_id']);
            }
            unset($entry);
            $result += ['refuels'=>$history,'next_cursor'=>count($rows)>self::LIMIT
                ? $history[array_key_last($history)]['occurred_at'] : null];
            if ($before === null) {
                $result += $this->forecastView($id,$system,array_slice($columns,0,10));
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
                    : FuelCycle::latest($system['fuel_type'],$this->vehicles->annotateOdometerEpochs($id,$cycleRows));
            }
        }
        // Do not return old financial projection after revocation or a scope change.
        $now = $this->vehicles->journalAccess($actor,$vehicleUid);
        if ($now['role'] !== $access['role'] || $now['can_view_finance'] !== $access['can_view_finance']) {
            throw new DomainException('Права на журнал изменились',403);
        }
        if ((int)$now['vehicle']['version'] !== (int)$vehicle['version']) {
            throw new DomainException('Журнал изменился; обновите данные',409);
        }
        return $result;
    }

    private static function activeAt(array $row,string $time): bool
    {
        return $row['started_at'] <= $time && ($row['ended_at'] === null || $time < $row['ended_at']);
    }

    private function preferenceRow(int $vehicle): ?array
    {
        return ORM::fromTable($this->db,'auto_fuel_preferences','p','p.id','p.primary_system_id','p.secondary_system_id','p.version')
            ->where('p.vehicle_id','=',$vehicle)->firstRow();
    }

    private function setPreference(int $vehicle,array $input): int
    {
        $version = $input['expected_version'] ?? null;
        if (!is_int($version) || $version < 0) throw new InvalidArgumentException('Укажите версию выбора топлива');
        $row = $this->preferenceRow($vehicle);
        if ((int)($row['version'] ?? 0) !== $version) throw new DomainException('Выбор топлива уже изменился; обновите данные',409);
        $primary = self::preferenceUid($input,'primary_uid');
        $secondary = self::preferenceUid($input,'secondary_uid');
        if ($primary !== null && $primary === $secondary) {
            throw new InvalidArgumentException('Основное и дополнительное топливо должны быть разными контурами');
        }
        $at = gmdate('Y-m-d H:i:s');
        $resolve = function (?string $uid) use ($vehicle,$at): ?int {
            if ($uid === null) return null;
            $system = $this->systems($vehicle)->where('s.uid','=',$uid)->firstRow()
                ?? throw new DomainException('Топливный контур этой машины не найден',404);
            if (!self::activeAt($system,$at)) throw new DomainException('Выбрать можно только действующий топливный контур',409);
            return (int)$system['id'];
        };
        $model = new FuelPreference(['vehicle_id'=>$vehicle,'primary_system_id'=>$resolve($primary),
            'secondary_system_id'=>$resolve($secondary),'version'=>$version+1] + ($row === null ? [] : ['id'=>(int)$row['id']]));
        $this->write($row === null ? $model->insert() : $model->update());
        return $version+1;
    }

    private static function preferenceUid(array $input,string $name): ?string
    {
        if (!array_key_exists($name,$input)) throw new InvalidArgumentException('Укажите оба значения выбора топлива');
        return $input[$name] === null || $input[$name] === '' ? null : JournalInput::uid($input[$name]);
    }

    private function forecasts(int $system): ORM
    {
        return ORM::fromTable($this->db,'auto_fuel_forecast','f','f.*')->where('f.fuel_system_id','=',$system);
    }

    private function forecastView(int $vehicle, array $system, array $columns): array
    {
        if ($system['fuel_type'] === 'cng') return ['forecast'=>FuelCycle::forecast('cng',[],0,null)];
        if ($system['ended_at'] !== null) {
            return ['forecast'=>['lower_km'=>null,'upper_km'=>null,'reason'=>'Для закрытого контура прогноз не рассчитывается']];
        }
        $sid = (int)$system['id'];
        $settings = $this->forecasts($sid)->firstRow();
        $capacity = isset($settings['capacity_milli']) ? (int)$settings['capacity_milli'] : null;
        $reference = isset($settings['level_refuel_id']) ? ORM::fromTable($this->db,'auto_refuels','r','r.uid','r.occurred_at')
            ->where('r.fuel_system_id','=',$sid)->where('r.id','=', (int)$settings['level_refuel_id'])->firstRow() : null;
        $rate = isset($settings['rate_low_milli'],$settings['rate_high_milli'])
            ? ['low'=>(int)$settings['rate_low_milli'],'high'=>(int)$settings['rate_high_milli']] : null;
        $level = $reference !== null ? ['uid'=>$reference['uid'],'low'=>(int)$settings['level_low_milli'],
            'high'=>(int)$settings['level_high_milli']] : null;
        $result = ['forecast_settings'=>['version'=>(int)($settings['version'] ?? 0),'capacity_milli'=>$capacity,
            'rate'=>$rate,'level'=>$level,'level_at'=>$reference['occurred_at'] ?? null]];
        $changes = $capacity !== null ? $this->vehicles->latestOdometerSnapshot($vehicle) : ['since'=>null];
        $since = $changes['since'];
        $epoch = $since !== null ? $this->vehicles->odometerEpochAt($vehicle,$since) : 0;
        $rows = [];
        if ($capacity !== null) {
            $ceiling = gmdate('Y-m-d H:i:s');
            $anchors = ORM::fromTable($this->db,'auto_refuels','r','r.occurred_at')
                ->where('r.fuel_system_id','=',$sid)->where('r.is_full','=',1)->where('r.occurred_at','<=',$ceiling);
            if ($since !== null) $anchors->where('r.occurred_at','>=',$since);
            $anchors = $anchors->orderBy('r.occurred_at','DESC')->limit(5)->rows();
            $from = $anchors[array_key_last($anchors)]['occurred_at'] ?? null;
            if ($reference !== null && ($since === null || $reference['occurred_at'] >= $since)
                && ($from === null || $anchors[0]['occurred_at'] < $reference['occurred_at'])) {
                $from ??= $reference['occurred_at'];
            }
            if ($from !== null) {
                $rows = ORM::fromTable($this->db,'auto_refuels','r',...$columns)
                    ->where('r.fuel_system_id','=',$sid)->where('r.occurred_at','>=',$from)->where('r.occurred_at','<=',$ceiling)
                    ->orderBy('r.occurred_at','ASC')->limit(501)->rows();
            }
        }
        $result['forecast'] = count($rows)>500
            ? ['lower_km'=>null,'upper_km'=>null,'reason'=>'Для расчёта слишком много записей в выбранном контуре']
            : FuelCycle::forecast($system['fuel_type'],$this->vehicles->annotateOdometerEpochs($vehicle,$rows),
                $epoch,$capacity,$rate,$level);
        return $result;
    }

    private function configureForecast(int $vehicle, string $systemUid, array $input): int
    {
        $system = $this->systems($vehicle)->where('s.uid','=',$systemUid)->firstRow()
            ?? throw new DomainException('Топливная система не найдена',404);
        if (!in_array($system['fuel_type'],['gasoline','lpg'],true) || $system['ended_at'] !== null) {
            throw new DomainException('Прогноз настраивается только для открытого контура бензина или пропана',409);
        }
        $sid = (int)$system['id'];
        $row = $this->forecasts($sid)->firstRow();
        $version = $input['expected_version'] ?? null;
        if (!is_int($version) || $version < 0) throw new InvalidArgumentException('Укажите версию настроек');
        if ((int)($row['version'] ?? 0) !== $version) throw new DomainException('Настройки запаса хода изменились; обновите данные',409);
        $optional = static fn(string $name): ?int => in_array($input[$name] ?? null,[null,''],true)
            ? null : JournalInput::milli($input[$name]);
        $capacity = $optional('capacity_l');
        $rateLow = $optional('rate_low');
        $rateHigh = $optional('rate_high');
        $levelLow = $optional('level_low_l');
        $levelHigh = $optional('level_high_l');
        $ref = $input['refuel_uid'] ?? '';
        if ($capacity === 0 || ($capacity === null && ($rateLow !== null || $rateHigh !== null
                || $levelLow !== null || $levelHigh !== null || $ref !== ''))
            || (($rateLow !== null || $rateHigh !== null)
                && ($rateLow === null || $rateHigh === null || $rateLow <= 0 || $rateLow >= $rateHigh))
            || (($levelLow !== null || $levelHigh !== null || $ref !== '')
                && ($levelLow === null || $levelHigh === null || $levelLow > $levelHigh || $levelHigh > $capacity || $ref === ''))) {
            throw new InvalidArgumentException('Проверьте полезную ёмкость, диапазон расхода и остаток после выбранной заправки');
        }
        $reference = $ref !== '' ? ORM::fromTable($this->db,'auto_refuels','r','r.id','r.occurred_at')
            ->where('r.fuel_system_id','=',$sid)->where('r.uid','=',JournalInput::uid($ref))->firstRow() : null;
        if ($ref !== '') {
            if ($reference === null) throw new DomainException('Заправка опоры не найдена в этом контуре',404);
            if ($reference['occurred_at'] > gmdate('Y-m-d H:i:s')) {
                throw new InvalidArgumentException('Нельзя оценить остаток по будущей заправке');
            }
            $since = $this->vehicles->latestOdometerSnapshot($vehicle)['since'];
            if ($since !== null && $reference['occurred_at'] < $since) {
                throw new DomainException('Остаток отмечается только для текущего счётчика',409);
            }
        }
        $values = ['fuel_system_id'=>$sid,'capacity_milli'=>$capacity,'rate_low_milli'=>$rateLow,'rate_high_milli'=>$rateHigh,
            'level_refuel_id'=>$reference['id'] ?? null,'level_low_milli'=>$levelLow,'level_high_milli'=>$levelHigh,
            'version'=>$version+1];
        $model = new FuelForecast($row === null ? $values : $values + ['id'=>(int)$row['id']]);
        $this->write($row === null ? $model->insert() : $model->update());
        return $version+1;
    }

    public function change(int $actor, string $vehicleUid, array $input): array
    {
        $action = $input['action'] ?? null;
        $command = $input['command_id'] ?? null;
        if (!in_array($action, ['add_system','retire_system','refuel','set_forecast','set_preferences'], true) || !is_string($command)) {
            throw new InvalidArgumentException('Некорректная команда журнала');
        }
        $entryUid = JournalInput::uid($input['uid'] ?? null);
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
            if ($action === 'set_forecast' || $action === 'set_preferences') {
                if ($action === 'set_preferences' && $entryUid !== $vehicleUid) {
                    throw new InvalidArgumentException('Команда выбора должна относиться к этой машине');
                }
                $version = $action === 'set_forecast' ? $this->configureForecast($id,$entryUid,$input)
                    : $this->setPreference($id,$input);
                $result = ['uid'=>$entryUid,'version'=>$version,'replayed'=>false];
                $this->commands->complete($this->db,(int)$receipt['record']['id'],$receipt['token'],
                    MutationCommandStore::STATUS_APPLIED,$result,$version);
                return $result;
            }
            $time = JournalInput::time($input['at'] ?? null,$vehicle['time_zone']);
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
                $systemUid = $action === 'retire_system' ? $entryUid : JournalInput::uid($input['system_uid'] ?? null);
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
        $amount = JournalInput::milli($input['quantity'] ?? null);
        $distance = JournalInput::milli($input['odometer_km'] ?? null);
        $trip = ($input['trip_km'] ?? '') === '' ? null : JournalInput::milli($input['trip_km']);
        $basis = $input['distance_basis'] ?? 'unknown';
        $full = $input['is_full'] ?? null;
        $reset = $input['reset_confirmed'] ?? false;
        $cost = JournalInput::cost($input['cost'] ?? null);
        if ($amount<1 || !in_array($basis,self::DISTANCE_BASES,true)
            || !is_bool($full) || !is_bool($reset)
            || ($basis === 'known_fuel' && $trip === null)) {
            throw new InvalidArgumentException('Некорректные данные заправки');
        }
        $sid = (int)$system['id'];
        if (ORM::fromTable($this->db,'auto_refuels','r','r.id')->where('r.fuel_system_id','=',$sid)
            ->where('r.occurred_at','=',$time)->firstRow() !== null) {
            throw new DomainException('На это время уже записана заправка в этом контуре',409);
        }
        $this->vehicles->requireConsistentOdometer((int)$vehicle['id'], $time, $distance);
        $this->write((new Refuel(['uid'=>$uid,'fuel_system_id'=>$sid,'actor_user_id'=>$actor,'occurred_at'=>$time,
            'quantity_milli'=>$amount,'fuel_unit'=>$system['fuel_unit'],'cost_amount'=>$cost,
            'currency_code'=>$vehicle['currency_code'],'odometer_m'=>$distance,'trip_m'=>$trip,'distance_basis'=>$basis,
            'is_full'=>(int)$full,'reset_confirmed'=>(int)$reset]))->insert());
    }

    private function write(array $query): void
    {
        $this->db->execute($query['query'],$query['parameters']);
    }
}
