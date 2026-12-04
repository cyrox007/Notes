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
use JsonException;
use Modules\Auto\Models\FuelSystem;
use Modules\Auto\Models\MaintenanceEntry;
use Modules\Auto\Models\MaintenanceReminder;
use Modules\Auto\Models\OdometerEvent;
use Modules\Auto\Models\Refuel;
use Modules\Auto\Models\Vehicle;

final class VehicleTransferService
{
    private const string FORMAT = 'notes.auto.vehicle';
    public const int MAX_BYTES = 500000;
    private const int MAX_ROWS = 1000;
    private const int MAX_SYSTEMS = 100;
    private const int MAX_METERS = 999999999999;
    private const array VEHICLE = ['title','usage_mode','time_zone','currency_code','archived'];
    private const array SYSTEM = ['ref','title','fuel_type','fuel_unit','started_at','ended_at'];
    private const array REFUEL = ['ref','occurred_at','quantity_milli','fuel_unit','cost_amount','currency_code',
        'odometer_m','trip_m','distance_basis','is_full','reset_confirmed'];
    private const int MAX_ODOMETER_EVENTS = 500;
    private const array ODOMETER = ['event_type','entry_ref','occurred_at','old_odometer_m','new_odometer_m','reason','created_at'];
    private const array MAINTENANCE = ['occurred_at','kind','title','odometer_m','due_on','due_odometer_m','cost_amount','currency_code'];

    private readonly VehicleService $vehicles;
    private readonly PermissionService $permissions;
    private readonly MutationCommandStore $commands;

    public function __construct(private readonly DatabaseManager $db)
    {
        $this->vehicles = new VehicleService($db);
        $this->permissions = new PermissionService($db);
        $this->commands = new MutationCommandStore();
    }

    /** Владелец получает снимок без учетных записей, разрешений или ссылок на другие модули. */
    public function export(int $actor, string $uid): array
    {
        return $this->vehicles->withJournalWrite($actor,$uid,function (array $access): array {
            if ($access['role'] !== 'owner' || !$access['can_view_finance']) throw new DomainException('Экспорт доступен владельцу',403);
            $vehicle = $access['vehicle'];
            $id = (int)$vehicle['id'];
            $config = array_intersect_key($vehicle,array_flip(self::VEHICLE));
            $config['archived'] = (bool)$config['archived'];
            $systems = ORM::fromTable($this->db,'auto_fuel_systems','s','s.id','s.title','s.fuel_type','s.fuel_unit',
                's.started_at','s.ended_at')->where('s.vehicle_id','=',$id)->orderBy('s.id','ASC')->limit(self::MAX_SYSTEMS+1)->rows();
            $refs = [];
            $configuration = [];
            foreach ($systems as $index=>$row) {
                $ref = $index+1;
                $refs[(int)$row['id']] = $ref;
                $configuration[] = ['ref'=>$ref] + array_intersect_key($row,array_flip(self::SYSTEM));
            }

            $fuel = ORM::fromTable($this->db,'auto_refuels','r','r.fuel_system_id','r.uid',
                ...array_map(static fn(string $f): string => 'r.' . $f,array_diff(self::REFUEL,['ref'])))
                ->joinTable('auto_fuel_systems','s','r.fuel_system_id','s.id')
                ->where('s.vehicle_id','=',$id)->orderBy('r.occurred_at','ASC')->orderBy('r.id','ASC')->limit(self::MAX_ROWS+1)->rows();
            $work = ORM::fromTable($this->db,'auto_maintenance','m','m.uid',...array_map(static fn(string $f): string => 'm.' . $f,self::MAINTENANCE))
                ->where('m.vehicle_id','=',$id)->orderBy('m.occurred_at','ASC')->orderBy('m.id','ASC')->limit(self::MAX_ROWS+1)->rows();
            self::limits(count($configuration),count($fuel),count($work));

            $refuels = array_map(static function (array $row) use ($refs): array {
                $entry = ['ref'=>$refs[(int)$row['fuel_system_id']]] + array_intersect_key($row,array_flip(self::REFUEL));
                foreach (['quantity_milli','odometer_m','is_full','reset_confirmed'] as $name) $entry[$name] = (int)$entry[$name];
                $entry['is_full'] = (bool)$entry['is_full'];
                $entry['reset_confirmed'] = (bool)$entry['reset_confirmed'];
                $entry['trip_m'] = $entry['trip_m'] === null ? null : (int)$entry['trip_m'];
                $entry['cost_amount'] = $entry['cost_amount'] === null ? null : (string)$entry['cost_amount'];
                return $entry;
            },$fuel);
            $maintenance = array_map(static function (array $row): array {
                $entry = array_intersect_key($row,array_flip(self::MAINTENANCE));
                $entry['odometer_m'] = (int)$entry['odometer_m'];
                $entry['due_odometer_m'] = $entry['due_odometer_m'] === null ? null : (int)$entry['due_odometer_m'];
                $entry['cost_amount'] = $entry['cost_amount'] === null ? null : (string)$entry['cost_amount'];
                return $entry;
            },$work);
            $bundle = ['format'=>self::FORMAT,'version'=>1,'vehicle'=>$config,'systems'=>$configuration,
                'refuels'=>$refuels,'maintenance'=>$maintenance];
            $events = $this->exportOdometer($id,$fuel,$work);
            if ($events !== []) {
                $bundle['version'] = 2;
                $bundle['odometer_events'] = $events;
            }
            if (strlen(json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > self::MAX_BYTES) {
                throw new InvalidArgumentException('Размер отчёта превышает лимит переноса');
            }
            return $bundle;
        });
    }

    private function exportOdometer(int $vehicle, array $fuel, array $work): array
    {
        $columns = array_diff(self::ODOMETER,['entry_ref']);
        $events = ORM::fromTable($this->db,'auto_odometer_events','o','o.entry_uid',
            ...array_map(static fn(string $f): string => 'o.' . $f,$columns))
            ->where('o.vehicle_id','=',$vehicle)->orderBy('o.id','ASC')->limit(self::MAX_ODOMETER_EVENTS+1)->rows();
        if (count($events) > self::MAX_ODOMETER_EVENTS) {
            throw new InvalidArgumentException('Журнал содержит больше 500 изменений одометра');
        }
        $refs = ['refuel_corrected'=>[],'maintenance_corrected'=>[]];
        foreach ($fuel as $i=>$row) $refs['refuel_corrected'][$row['uid']] = $i+1;
        foreach ($work as $i=>$row) $refs['maintenance_corrected'][$row['uid']] = $i+1;
        return array_map(static function (array $row) use ($refs): array {
            $type = $row['event_type'];
            $ref = $type === 'replaced' ? null : ($refs[$type][$row['entry_uid']] ?? null);
            if ($type !== 'replaced' && $ref === null) {
                throw new DomainException('Не найдена запись для переноса истории одометра',409);
            }
            return ['event_type'=>$type,'entry_ref'=>$ref,'occurred_at'=>$row['occurred_at'],
                'old_odometer_m'=>(int)$row['old_odometer_m'],'new_odometer_m'=>(int)$row['new_odometer_m'],
                'reason'=>$row['reason'],'created_at'=>(new DateTimeImmutable($row['created_at'],new DateTimeZone('UTC')))
                    ->format('Y-m-d H:i:s.u')];
        },$events);
    }

    public function preview(int $actor, string $contents): array
    {
        $this->permissions->requirePermission($actor,'auto.use');
        $data = self::parse($contents);
        return ['sha256'=>hash('sha256',$contents),'title'=>$data['vehicle']['title'],
            'systems'=>count($data['systems']),'refuels'=>count($data['refuels']),'maintenance'=>count($data['maintenance'])];
    }

    public function import(int $actor, string $contents, string $expectedHash): array
    {
        $this->permissions->requirePermission($actor,'auto.use');
        if (strlen($contents) > self::MAX_BYTES || !preg_match('/^[a-f0-9]{64}$/D',$expectedHash)
            || !hash_equals(hash('sha256',$contents),$expectedHash)) {
            throw new InvalidArgumentException('После проверки файл изменился или превышает лимит');
        }
        $data = self::parse($contents);
        return (new AccountStateTransaction($this->db))->run([$actor],function () use ($actor,$data,$expectedHash): array {
            $this->permissions->requirePermission($actor,'auto.use');
            // Одинаковый файл от того же владельца не создаёт вторую машину.
            $receipt = $this->commands->acquire($this->db,'user:' . $actor,'auto-transfer-' . $expectedHash,
                'auto','import_vehicle','vehicle_transfer',$expectedHash,$expectedHash);
            if (!$receipt['owner']) {
                $response = $this->commands->storedResponse($receipt['record']);
                $access = $this->vehicles->journalAccess($actor,(string)$response['uid']);
                if ($access['role'] !== 'owner') throw new DomainException('Импортированная машина недоступна',404);
                return $response;
            }
            $uid = self::newUid();
            $vehicle = $data['vehicle'];
            $vehicleId = $this->vehicles->insertOwnedVehicle($actor,$uid,$vehicle['title'],$vehicle['usage_mode'],
                $vehicle['time_zone'],$vehicle['currency_code'],$vehicle['archived']);
            $systemIds = [];
            foreach ($data['systems'] as $system) {
                $ref = $system['ref'];
                unset($system['ref']);
                $this->write((new FuelSystem($system + ['uid'=>self::newUid(),'vehicle_id'=>$vehicleId,'actor_user_id'=>null]))->insert());
                $systemIds[$ref] = (int)$this->db->lastInsertId();
            }
            $uids = ['refuel_corrected'=>[],'maintenance_corrected'=>[]];
            foreach ($data['refuels'] as $i=>$row) {
                $systemId = $systemIds[$row['ref']];
                unset($row['ref']);
                $row['is_full'] = (int)$row['is_full'];
                $row['reset_confirmed'] = (int)$row['reset_confirmed'];
                $entryUid = $uids['refuel_corrected'][$i+1] = self::newUid();
                $this->write((new Refuel($row + ['uid'=>$entryUid,'fuel_system_id'=>$systemId,'actor_user_id'=>null]))->insert());
            }
            $maintenanceIds = [];
            foreach ($data['maintenance'] as $i=>$row) {
                $entryUid = $uids['maintenance_corrected'][$i+1] = self::newUid();
                $this->write((new MaintenanceEntry($row + ['uid'=>$entryUid,'vehicle_id'=>$vehicleId,'actor_user_id'=>null]))->insert());
                $maintenanceIds[$i] = (int)$this->db->lastInsertId();
            }
            $version = 1;
            foreach ($data['odometer_events'] ?? [] as $event) {
                $ref = $event['entry_ref'];
                unset($event['entry_ref']);
                $this->write((new OdometerEvent($event + ['vehicle_id'=>$vehicleId,'actor_user_id'=>null,
                    'entry_uid'=>$ref === null ? null : $uids[$event['event_type']][$ref],'vehicle_version'=>++$version]))->insert());
            }
            if ($version > 1) {
                $row = $this->vehicles->journalAccess($actor,$uid)['vehicle'];
                $row['version'] = $version;
                $this->write((new Vehicle($row))->update());
            }
            $today = new DateTimeImmutable('today',new DateTimeZone($vehicle['time_zone']));
            $currentOdometer = $this->vehicles->latestOdometerSnapshot($vehicleId);
            foreach ($data['maintenance'] as $i=>$row) {
                // Не публикуем старые напоминания пачкой после импорта, но сохраняем ещё не наступившие сроки.
                $dated = $row['due_on'] !== null && $row['due_on'] <= $today->format('Y-m-d');
                $activeDistance = $row['due_odometer_m'] !== null
                    && ($currentOdometer['since'] === null || $row['occurred_at'] >= $currentOdometer['since']);
                $passed = $activeDistance && $row['due_odometer_m'] <= $currentOdometer['odometer_m'];
                if (!$dated && !$passed && ($row['due_on'] !== null || $activeDistance)) {
                    $this->write((new MaintenanceReminder(['maintenance_id'=>$maintenanceIds[$i]]))->insert());
                }
            }
            $result = ['uid'=>$uid,'replayed'=>false];
            $this->commands->complete($this->db,(int)$receipt['record']['id'],$receipt['token'],
                MutationCommandStore::STATUS_APPLIED,$result,$version);
            return $result;
        });
    }

    public static function parse(string $contents): array
    {
        if ($contents === '' || strlen($contents) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Выберите JSON-файл не более 500 КБ');
        }
        try {
            $data = json_decode($contents,true,16,JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Файл не является корректным JSON');
        }
        $version = $data['version'] ?? null;
        if (($data['format'] ?? null) !== self::FORMAT || !in_array($version,[1,2],true)) {
            throw new InvalidArgumentException('Неизвестная версия файла Авто');
        }
        $fields = ['format','version','vehicle','systems','refuels','maintenance'];
        self::fields($data,$version === 2 ? [...$fields,'odometer_events'] : $fields);
        foreach (array_slice($fields,3) as $list) {
            if (!is_array($data[$list]) || !array_is_list($data[$list])) throw new InvalidArgumentException('Некорректный список');
        }
        self::limits(count($data['systems']),count($data['refuels']),count($data['maintenance']));
        $v = $data['vehicle'];
        self::fields($v,self::VEHICLE);
        VehicleService::validateSettings($v['usage_mode'],$v['time_zone'],$v['currency_code']);
        self::label($v['title'],120);
        if (!is_bool($v['archived'])) throw new InvalidArgumentException('Некорректное состояние машины');
        $zone = new DateTimeZone($v['time_zone']);
        $systems = [];
        foreach ($data['systems'] as $index=>$system) {
            self::fields($system,self::SYSTEM);
            $ref = $system['ref'];
            if ($ref !== $index+1 || !is_string($system['fuel_type'])
                || !in_array($system['fuel_unit'],FuelJournalService::UNITS[$system['fuel_type']] ?? [],true)) {
                throw new InvalidArgumentException('Некорректный топливный контур');
            }
            self::label($system['title'],80);
            self::utc($system['started_at'],false);
            if ($system['ended_at'] !== null && self::utc($system['ended_at'],false) <= $system['started_at']) {
                throw new InvalidArgumentException('Некорректный срок использования топлива');
            }
            $systems[$ref] = $system;
        }
        $points = [];
        $seen = [];
        foreach ($data['refuels'] as $row) {
            self::fields($row,self::REFUEL);
            $ref = $row['ref'];
            $system = is_int($ref) ? ($systems[$ref] ?? null) : null;
            $when = self::utc($row['occurred_at']);
            if ($system === null || $row['fuel_unit'] !== $system['fuel_unit'] || $when < $system['started_at']
                || ($system['ended_at'] !== null && $when >= $system['ended_at']) || isset($seen[$ref][$when])
                || !in_array($row['distance_basis'],FuelJournalService::DISTANCE_BASES,true)
                || ($row['distance_basis'] === 'known_fuel' && $row['trip_m'] === null)
                || !is_bool($row['is_full']) || !is_bool($row['reset_confirmed'])) {
                throw new InvalidArgumentException('Некорректная или повторная запись заправки');
            }
            self::measure($row['quantity_milli'],1);
            self::measure($row['odometer_m']);
            if ($row['trip_m'] !== null) self::measure($row['trip_m']);
            self::cost($row);
            $points[] = [$when,$row['odometer_m']];
            $seen[$ref][$when] = true;
        }
        foreach ($data['maintenance'] as $row) {
            self::fields($row,self::MAINTENANCE);
            $when = self::utc($row['occurred_at']);
            $localDate = (new DateTimeImmutable($when,new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
            self::label($row['title'],160);
            self::measure($row['odometer_m']);
            if (!in_array($row['kind'],MaintenanceJournalService::KINDS,true)
                || ($row['due_on'] !== null && (JournalInput::date($row['due_on'],$v['time_zone']) ?? '') <= $localDate)) {
                throw new InvalidArgumentException('Некорректная запись обслуживания');
            }
            if ($row['due_odometer_m'] !== null) self::measure($row['due_odometer_m'],$row['odometer_m']+1);
            self::cost($row);
            $points[] = [$when,$row['odometer_m']];
        }
        $replacements = self::validateOdometerEvents($data);
        sort($points);
        $next = 0;
        $prevTime = null;
        $before = 0;
        foreach ($points as [$time,$after]) {
            $boundary = $replacements[$next] ?? null;
            while ($boundary !== null && $time >= $boundary['occurred_at']) {
                if ($before > $boundary['old_odometer_m']) {
                    throw new InvalidArgumentException('Показание больше последнего значения прежнего счётчика');
                }
                $prevTime = $boundary['occurred_at'];
                $before = $boundary['new_odometer_m'];
                $boundary = $replacements[++$next] ?? null;
            }
            if ($before > $after || ($prevTime === $time && $before !== $after)) {
                throw new InvalidArgumentException('В импортируемой истории противоречивый общий одометр');
            }
            [$prevTime,$before] = [$time,$after];
        }
        while ($boundary = $replacements[$next++] ?? null) {
            if ($before > $boundary['old_odometer_m']) {
                throw new InvalidArgumentException('Показание больше последнего значения прежнего счётчика');
            }
            $before = $boundary['new_odometer_m'];
        }
        return $data;
    }

    private static function validateOdometerEvents(array $data): array
    {
        if ($data['version'] === 1) return [];
        $events = $data['odometer_events'];
        if (!is_array($events) || !array_is_list($events) || $events === [] || count($events) > self::MAX_ODOMETER_EVENTS) {
            throw new InvalidArgumentException('Некорректный список изменений одометра');
        }
        $changes = [];
        $lastValues = [];
        $targetLists = ['refuel_corrected'=>'refuels','maintenance_corrected'=>'maintenance'];
        $lastReplacement = '';
        foreach ($events as $event) {
            self::fields($event,self::ODOMETER);
            self::measure($event['old_odometer_m']);
            self::measure($event['new_odometer_m']);
            self::label($event['reason'],240);
            $time = self::utc($event['occurred_at']);
            $created = $event['created_at'];
            if (!is_string($created) || !preg_match('/^(.{19})\.\d{6}$/D',$created,$m)
                || self::utc($m[1]) < $time) throw new InvalidArgumentException('Некорректная дата исправления одометра');
            $type = $event['event_type'];
            $ref = $event['entry_ref'];
            if ($type === 'replaced') {
                if ($ref !== null || $time <= $lastReplacement) throw new InvalidArgumentException('Некорректный порядок замен счётчика');
                $lastReplacement = $time;
                $changes[] = $event;
                continue;
            }
            $list = is_string($type) ? ($targetLists[$type] ?? null) : null;
            $target = $list !== null && is_int($ref) && $ref > 0 ? ($data[$list][$ref-1] ?? null) : null;
            if ($target === null || $target['occurred_at'] !== $time
                || $event['old_odometer_m'] === $event['new_odometer_m']
                || (isset($lastValues[$list][$ref]) && $lastValues[$list][$ref] !== $event['old_odometer_m'])) {
                throw new InvalidArgumentException('Некорректная история исправлений одометра');
            }
            $lastValues[$list][$ref] = $event['new_odometer_m'];
        }
        foreach ($lastValues as $list=>$entries) {
            foreach ($entries as $ref=>$last) {
                if ($data[$list][$ref-1]['odometer_m'] !== $last) {
                    throw new InvalidArgumentException('Последнее исправление не совпадает с показанием в записи');
                }
            }
        }
        return $changes;
    }

    private static function fields(mixed $row,array $fields): void
    {
        if (!is_array($row) || array_is_list($row) || count($row) !== count($fields)
            || array_diff(array_keys($row),$fields) !== []) {
            throw new InvalidArgumentException('Лишние или отсутствующие поля в файле Авто');
        }
    }

    private static function limits(int $systems,int $fuel,int $work): void
    {
        if ($systems > self::MAX_SYSTEMS || $fuel + $work > self::MAX_ROWS) {
            throw new InvalidArgumentException('Один перенос: до 100 контуров и 1000 записей заправок и ТО суммарно');
        }
    }

    private static function measure(mixed $value,int $min = 0): void
    {
        if (!is_int($value) || $value < $min || $value > self::MAX_METERS) {
            throw new InvalidArgumentException('Показание одометра или количество вне допустимого диапазона');
        }
    }

    private static function label(mixed $value,int $max): void
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $max || preg_match('/[\x00-\x1F\x7F]/',$value)) {
            throw new InvalidArgumentException('Некорректное название в файле Авто');
        }
    }

    private static function cost(array $row): void
    {
        if (!is_string($row['currency_code']) || !preg_match('/^[A-Z]{3}$/D',$row['currency_code'])
            || ($row['cost_amount'] !== null && (!is_string($row['cost_amount']) || $row['cost_amount'] === ''
                || str_contains($row['cost_amount'],',')))) {
            throw new InvalidArgumentException('Некорректная сумма или валюта в файле Авто');
        }
        JournalInput::cost($row['cost_amount']);
    }

    private static function utc(mixed $value,bool $past = true): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$value)) {
            throw new InvalidArgumentException('Некорректное время в файле Авто');
        }
        $when = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value,new DateTimeZone('UTC'));
        if (!$when || $when->format('Y-m-d H:i:s') !== $value || (int)$when->format('Y') < 1900
            || ($past && $when->getTimestamp() > time()+300)) {
            throw new InvalidArgumentException('Некорректное время в файле Авто');
        }
        return $value;
    }

    private static function newUid(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function write(array $query): void
    {
        $this->db->execute($query['query'],$query['parameters']);
    }
}
