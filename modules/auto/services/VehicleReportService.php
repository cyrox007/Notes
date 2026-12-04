<?php

declare(strict_types=1);

namespace Modules\Auto\Services;

use Core\DatabaseManager;
use Core\ORM;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;

final class VehicleReportService
{
    /** Ограничение на весь отчёт, а не скрытое усечение входных строк. */
    private const int MAX_ROWS = 400;
    private const array FUEL_COLUMNS = [
        'r.uid','s.uid AS system_uid','s.title AS system_title','s.fuel_type','r.fuel_unit',
        'r.quantity_milli','r.occurred_at','r.odometer_m','r.trip_m','r.distance_basis','r.is_full','r.reset_confirmed',
    ];
    private readonly VehicleService $vehicles;

    public function __construct(private readonly DatabaseManager $db)
    {
        $this->vehicles = new VehicleService($db);
    }

    /** Поддерживает включительные локальные даты, выборка ограничена полуоткрытым UTC-интервалом. */
    public function listing(int $actor, string $uid, ?string $from, ?string $to, ?DateTimeImmutable $now = null): array
    {
        $access = $this->vehicles->journalAccess($actor,$uid);
        $vehicle = $access['vehicle'];
        $id = (int)$vehicle['id'];
        $zone = new DateTimeZone($vehicle['time_zone']);
        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone($zone);
        $dayTo = JournalInput::date($to,$vehicle['time_zone']) ?? $now->format('Y-m-d');
        $until = new DateTimeImmutable($dayTo,$zone);
        $dayFrom = JournalInput::date($from,$vehicle['time_zone']) ?? $until->modify('-29 days')->format('Y-m-d');
        $start = new DateTimeImmutable($dayFrom,$zone);
        if ($dayFrom > $dayTo || $dayTo > $now->format('Y-m-d') || $start->diff($until)->days >= 366) {
            throw new InvalidArgumentException('Выберите прошедший период до 366 календарных дней');
        }
        $utc = new DateTimeZone('UTC');
        $lo = $start->setTimezone($utc)->format('Y-m-d H:i:s');
        $hi = $until->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');

        $finance = $access['can_view_finance'];
        $fuelCols = self::FUEL_COLUMNS;
        $workCols = ['m.occurred_at','m.odometer_m','m.kind'];
        if ($finance) {
            $fuelCols = [...$fuelCols,'r.cost_amount','r.currency_code'];
            $workCols = [...$workCols,'m.cost_amount','m.currency_code'];
        }
        $fuel = ORM::fromTable($this->db,'auto_refuels','r',...$fuelCols)
            ->joinTable('auto_fuel_systems','s','r.fuel_system_id','s.id')
            ->where('s.vehicle_id','=',$id)->where('r.occurred_at','>=',$lo)->where('r.occurred_at','<',$hi)
            ->orderBy('r.occurred_at','ASC')->orderBy('r.id','ASC')->limit(self::MAX_ROWS+1)->rows();
        $work = ORM::fromTable($this->db,'auto_maintenance','m',...$workCols)
            ->where('m.vehicle_id','=',$id)->where('m.occurred_at','>=',$lo)->where('m.occurred_at','<',$hi)
            ->orderBy('m.occurred_at','ASC')->orderBy('m.id','ASC')->limit(self::MAX_ROWS+1)->rows();
        if (count($fuel) + count($work) > self::MAX_ROWS) {
            throw new InvalidArgumentException('За период больше 400 записей. Сократите диапазон отчёта.');
        }
        $fuel = $this->vehicles->annotateOdometerEpochs($id,$fuel);
        $work = $this->vehicles->annotateOdometerEpochs($id,$work);
        $current = $this->vehicles->journalAccess($actor,$uid);
        if ($current['role'] !== $access['role'] || $current['can_view_finance'] !== $finance) {
            throw new DomainException('Права на отчёт изменились',403);
        }
        if ((int)$current['vehicle']['version'] !== (int)$vehicle['version']) {
            throw new DomainException('Журнал изменился; подготовьте отчёт заново',409);
        }
        return ['from'=>$dayFrom,'to'=>$dayTo,'today'=>$now->format('Y-m-d'),'time_zone'=>$vehicle['time_zone']]
            + self::summary($fuel,$work,$finance,(string)$vehicle['currency_code']);
    }

    /** @param list<array<string,mixed>> $fuel @param list<array<string,mixed>> $work */
    public static function summary(array $fuel, array $work, bool $finance, string $currency): array
    {
        if (count($fuel) + count($work) > self::MAX_ROWS) {
            throw new InvalidArgumentException('За период больше 400 записей. Сократите диапазон отчёта.');
        }
        $odometer = self::odometer([...$fuel,...$work]);
        $systems = [];
        foreach ($fuel as $row) $systems[(string)$row['system_uid']][] = $row;
        $result = ['odometer'=>$odometer,'fuels'=>[]];
        foreach ($systems as $uid=>$entries) {
            $first = $entries[0];
            $type = (string)$first['fuel_type'];
            $unit = (string)$first['fuel_unit'];
            $amount = 0;
            foreach ($entries as $entry) {
                if ($entry['fuel_unit'] !== $unit) {
                    $amount = null;
                    break;
                }
                $amount += (int)$entry['quantity_milli'];
            }
            $cycle = FuelCycle::latest($type,$entries);
            $system = ['uid'=>$uid,'title'=>$first['system_title'],'fuel_type'=>$type,'fuel_unit'=>$unit,
                'refuels'=>count($entries),'filled_milli'=>$amount,'cycle'=>$cycle];
            if ($finance) {
                $system['expenses'] = self::moneyReport($entries,$currency);
                $system['measured_cycle_cost_per_100km'] = self::cycleCost($entries,$cycle,$currency);
            }
            $result['fuels'][] = $system;
        }
        if ($finance) {
            $maintenance = [];
            foreach ($work as $row) $maintenance[$row['kind']][] = $row;
            $values = self::expenses([...$fuel,...$work],$currency);
            $result['finance'] = [
                'currency'=>$currency,
                'total'=>self::projectMoney($values),
                'fuel'=>self::moneyReport($fuel,$currency),
                'maintenance'=>self::moneyReport($work,$currency),
                'maintenance_by_kind'=>array_map(static fn(array $rows): array => self::moneyReport($rows,$currency),$maintenance),
                // Это учтённые платежи, не полная себестоимость поездок.
                'recorded_cost_per_km'=>self::rate($values,$odometer['distance_m'],1),
            ];
        }
        return $result;
    }

    private static function odometer(array $entries): array
    {
        usort($entries, static fn(array $a,array $b): int => [$a['occurred_at'],(int)$a['odometer_m']]
            <=> [$b['occurred_at'],(int)$b['odometer_m']]);
        $count = count($entries);
        $first = $entries[0] ?? null;
        $last = $count > 0 ? $entries[$count-1] : null;
        $distance = null;
        $consistent = true;
        $changed = false;
        for ($i=1;$i<$count;++$i) {
            $epoch = (int)($entries[$i]['odometer_epoch'] ?? 0);
            $previous = (int)($entries[$i-1]['odometer_epoch'] ?? 0);
            if ($epoch > $previous && $entries[$i]['occurred_at'] > $entries[$i-1]['occurred_at']) {
                $changed = true;
                continue;
            }
            if ($epoch !== $previous || (int)$entries[$i]['odometer_m'] < (int)$entries[$i-1]['odometer_m']
                || ($entries[$i]['occurred_at'] === $entries[$i-1]['occurred_at']
                    && (int)$entries[$i]['odometer_m'] !== (int)$entries[$i-1]['odometer_m'])) {
                $consistent = false;
                break;
            }
        }
        if ($consistent && !$changed && $count >= 2 && $first['occurred_at'] !== $last['occurred_at']) {
            $distance = (int)$last['odometer_m'] - (int)$first['odometer_m'];
        }
        return ['distance_m'=>$distance,'first_at'=>$first['occurred_at'] ?? null,'last_at'=>$last['occurred_at'] ?? null,
            'samples'=>$count,'consistent'=>$consistent,'odometer_replaced'=>$changed];
    }

    private static function moneyReport(array $rows,string $currency): array
    {
        return self::projectMoney(self::expenses($rows,$currency));
    }

    /** Сумма в десятитысячных долях валюты. Лимит строк защищает int от переполнения. */
    private static function expenses(array $rows,string $currency): array
    {
        $total = 0;
        $known = 0;
        foreach ($rows as $row) {
            $amount = $row['cost_amount'] ?? null;
            if (($row['currency_code'] ?? null) !== $currency || $amount === null
                || preg_match('/^(\d{1,12})(?:\.(\d{1,4}))?$/D',(string)$amount,$parts) !== 1) continue;
            $total += (int)$parts[1] * 10000 + (int)str_pad($parts[2] ?? '',4,'0');
            ++$known;
        }
        return ['amount'=>$total,'known'=>$known,'missing'=>count($rows)-$known];
    }

    private static function projectMoney(array $v): array
    {
        $amount = $v['amount'];
        return ['known_total'=>$v['known'] > 0 ? sprintf('%d.%04d',intdiv($amount,10000),$amount % 10000) : null,
            'known'=>$v['known'],'missing'=>$v['missing']];
    }

    private static function rate(array $v,?int $meters,int $km): ?string
    {
        if ($v['known'] === 0 || $v['missing'] > 0 || $meters === null || $meters < 1) return null;
        // Отчётный коэффициент округляется до сотых без float и переполнения
        // при умножении суммы. В сотых: десятитысячные валюты × км × 10 / метры.
        $digits = (string)$v['amount'] . ($km === 100 ? '000' : '0');
        $quotient = '';
        $remainder = 0;
        foreach (str_split($digits) as $digit) {
            $value = $remainder * 10 + (int)$digit;
            $quotient .= intdiv($value,$meters);
            $remainder = $value % $meters;
        }
        if ($remainder * 2 >= $meters) {
            $quotient = '0' . $quotient;
            for ($i=strlen($quotient)-1; $i>=0; --$i) {
                if ($quotient[$i] !== '9') {
                    $quotient[$i] = (string)((int)$quotient[$i]+1);
                    break;
                }
                $quotient[$i] = '0';
            }
        }
        $fixed = str_pad(ltrim($quotient,'0'),3,'0',STR_PAD_LEFT);
        return substr($fixed,0,-2) . '.' . substr($fixed,-2);
    }

    private static function cycleCost(array $rows,array $cycle,string $currency): ?string
    {
        if ($cycle['quality'] !== 'measured') return null;
        $included = [];
        $afterFirst = false;
        foreach ($rows as $row) {
            if ($afterFirst) {
                $included[] = $row;
                if ($row['uid'] === $cycle['last_uid']) break;
            }
            if ($row['uid'] === $cycle['first_uid']) $afterFirst = true;
        }
        return self::rate(self::expenses($included,$currency),$cycle['distance_m'],100);
    }
}
