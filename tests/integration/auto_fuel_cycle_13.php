<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/modules/auto/services/FuelCycle.php';
require_once dirname(__DIR__, 2) . '/modules/auto/services/JournalInput.php';
use Modules\Auto\Services\FuelCycle;
use Modules\Auto\Services\JournalInput;
require_once dirname(__DIR__, 2) . '/modules/auto/services/VehicleReportService.php';
use Modules\Auto\Services\VehicleReportService;

function fuelCheck(bool $okay, string $test): void
{
    if (!$okay) throw new RuntimeException($test);
}

$record = static function (int $seq, int $odo, int $milli, bool $full, ?int $trip,
    string $basis = 'fuel_only', bool $reset = true, string $unit = 'l'): array {
    return ['uid'=>str_repeat((string) $seq,32),'odometer_m'=>$odo,'quantity_milli'=>$milli,
        'occurred_at'=>'2026-12-0' . $seq . ' 12:00:00','is_full'=>$full,
        'distance_basis'=>$basis,'trip_m'=>$trip,'reset_confirmed'=>$reset,'fuel_unit'=>$unit];
};
$first = $record(1,10000000,40000,true,90000);
$partial = $record(2,10100000,10000,false,100000);
$last = $record(3,10350000,28000,true,250000);
$next = $record(4,10400000,5000,false,50000);
$ok = FuelCycle::latest('lpg', [$first,$partial,$last,$next]);
fuelCheck($ok['quality'] === 'measured' && $ok['rate_l_100km'] === 10.86 && $ok['open_cycle']
    && $ok['fuel_milli'] === 38000 && $ok['distance_m'] === 350000, 'Частичная заправка участвует только в закрытом цикле');
fuelCheck(FuelCycle::latest('lpg', [$first,$partial])['rate_l_100km'] === null, 'Доливка не закрывает цикл');
$replaced = array_replace($last,['odometer_epoch'=>1]);
fuelCheck(FuelCycle::latest('lpg', [$first,$partial,$replaced])['rate_l_100km'] === null,
    'После замены одометра даже растущие цифры не замыкают старый цикл');
$postReplacementFull = array_replace($record(5,10450000,10000,true,100000),['odometer_epoch'=>1]);
fuelCheck(FuelCycle::latest('lpg', [$first,$partial,$replaced,$postReplacementFull])['rate_l_100km'] === 10.0,
    'Новые полные заправки снова образуют измеряемый цикл');
$secondFull = $record(5,10550000,24000,true,200000);
$smallTopUp = $record(6,10600000,4000,false,50000);
$forecastEntries = [$first,$partial,$last,$secondFull,$smallTopUp];
$f = FuelCycle::forecast('lpg',$forecastEntries,0,40000);
fuelCheck($f['source'] === 'measured_cycles' && $f['lower_km'] === 316 && $f['upper_km'] === 356
    && $f['as_of'] === $smallTopUp['occurred_at'] && $f['odometer_from_km'] === 10916,
    'Запас ограничен двумя измеренными расходами и учитывает доливку только после вычета расхода');
$manual = ['low'=>9000,'high'=>12000];
$g = FuelCycle::forecast('lpg',[$secondFull,$smallTopUp],0,40000,$manual);
fuelCheck($g['source'] === 'manual_rate' && $g['lower_km'] === 316 && $g['upper_km'] === 439,
    'Оценка из ручного диапазона помечена отдельно');
$level = ['uid'=>$smallTopUp['uid'],'low'=>10000,'high'=>12000];
$h = FuelCycle::forecast('lpg',[$smallTopUp],0,40000,$manual,$level);
fuelCheck($h['lower_km'] === 83 && $h['upper_km'] === 134,
    'Привязанная к записи ручная оценка остатка может служить начальной точкой');
foreach ([
    FuelCycle::forecast('cng',$forecastEntries,0,40000,$manual),
    FuelCycle::forecast('lpg',$forecastEntries,0,null,$manual),
    FuelCycle::forecast('lpg',[$secondFull,$smallTopUp],0,40000),
    FuelCycle::forecast('lpg',$forecastEntries,1,40000,$manual),
    FuelCycle::forecast('lpg',[$secondFull,array_replace($smallTopUp,['reset_confirmed'=>false])],0,40000,$manual),
    FuelCycle::forecast('lpg',[$secondFull,array_replace($smallTopUp,['quantity_milli'=>10000])],0,40000,$manual),
    FuelCycle::forecast('lpg',[$secondFull],0,999999999999,['low'=>1,'high'=>2]),
] as $unavailable) {
    fuelCheck($unavailable['lower_km'] === null && $unavailable['upper_km'] === null && $unavailable['reason'] !== '',
        'При нехватке или несовместимости данных не выдаёт чисел');
}
$mix = array_replace($partial,['distance_basis'=>'mostly_fuel','trip_m'=>null,'reset_confirmed'=>false]);
fuelCheck(FuelCycle::latest('lpg', [$first,$mix,$last])['quality'] === 'estimate', 'Смешанный пробег используется только как оценка');
$unknown = array_replace($partial,['distance_basis'=>'unknown','trip_m'=>null]);
fuelCheck(FuelCycle::latest('lpg', [$first,$unknown,$last])['rate_l_100km'] === null, 'Неизвестный пробег не порождает расход');
$noReset = array_replace($partial,['reset_confirmed'=>false]);
fuelCheck(FuelCycle::latest('lpg', [$first,$noReset,$last])['quality'] !== 'measured', 'Без сброса расход не измерен');
$gasoline = FuelCycle::latest('gasoline',[$first,$record(2,10500000,45000,true,null)]);
fuelCheck($gasoline['quality'] === 'measured' && $gasoline['rate_l_100km'] === 9.0, 'Бензиновая машина считает по общему одометру');
$gasMix = FuelCycle::latest('gasoline',[$first,$record(2,10500000,15000,true,150000,'known_fuel')]);
fuelCheck($gasMix['rate_l_100km'] === 10.0, 'При известных бензиновых километрах не делить на общий пробег');
fuelCheck(FuelCycle::latest('cng',[$first,$last])['quality'] === 'unknown', 'Литры не считаются метаном');
foreach (['kg','m3'] as $unit) {
    $cngFirst = array_replace($first,['fuel_unit'=>$unit]);
    $cngPartial = array_replace($partial,['fuel_unit'=>$unit,'distance_basis'=>'known_fuel','trip_m'=>80000]);
    $cngLast = array_replace($last,['fuel_unit'=>$unit,'trip_m'=>null,'reset_confirmed'=>false]);
    $measured = FuelCycle::latest('cng',[$cngFirst,$cngPartial,$cngLast]);
    fuelCheck($measured['quality'] === 'measured' && $measured['rate_per_100km'] === 11.52
        && $measured['rate_unit'] === $unit && $measured['rate_l_100km'] === null
        && $measured['distance_m'] === 330000 && $measured['fuel_milli'] === 38000,
        'Метан: известные километры, доливка и исходная единица без пересчёта');
    foreach ([
        array_replace($cngPartial,['fuel_unit'=>$unit === 'kg' ? 'm3' : 'kg']),
        array_replace($cngPartial,['distance_basis'=>'mostly_fuel']),
        array_replace($cngPartial,['trip_m'=>null]),
        array_replace($cngPartial,['trip_m'=>150000]),
    ] as $bad) {
        $unmeasured = FuelCycle::latest('cng',[$cngFirst,$bad,$cngLast]);
        fuelCheck($unmeasured['quality'] === 'unknown' && ($unmeasured['rate_per_100km'] ?? null) === null,
            'Метан: смешанные единицы или неизвестное расстояние не дают расход');
    }
    fuelCheck(FuelCycle::latest('cng',[$cngFirst,$cngPartial])['quality'] === 'unknown',
        'Метан: доливка не закрывает цикл');
}
$bad = array_replace($last,['fuel_unit'=>'kg']);
fuelCheck(FuelCycle::latest('lpg',[$first,$bad])['rate_l_100km'] === null, 'Смешанные единицы не суммируются');
fuelCheck(JournalInput::milli('450,025') === 450025 && JournalInput::cost('1200,5') === '1200.5',
    'Общие парсеры сохраняют единицы и десятичную сумму без округления');
fuelCheck(JournalInput::date('2028-02-29', 'Europe/Moscow') === '2028-02-29'
    && JournalInput::time('2026-12-01T10:00', 'Europe/Moscow') === '2026-12-01 07:00:00',
    'Календарный срок и время машины не смешиваются');
foreach ([fn () => JournalInput::date('2027-02-29', 'UTC'), fn () => JournalInput::cost('-1'),
    fn () => JournalInput::milli('1,0001')] as $invalid) {
    $rejected = false;
    try { $invalid(); } catch (InvalidArgumentException $expected) { $rejected = true; }
    fuelCheck($rejected, 'Несуществующая дата, отрицательная сумма или лишняя точность отклоняются');
}
$reportEntries = array_map(static fn(array $entry): array => $entry + [
    'system_uid'=>'fuel-a','system_title'=>'Газ','fuel_type'=>'lpg','cost_amount'=>'100.0000','currency_code'=>'RUB',
], [$first,$partial,$last]);
$workRow = ['kind'=>'repair','occurred_at'=>'2026-12-02 12:00:00','odometer_m'=>10100000,
    'cost_amount'=>'50.5000','currency_code'=>'RUB'];
$r = VehicleReportService::summary($reportEntries,[$workRow],true,'RUB');
fuelCheck($r['odometer']['distance_m'] === 350000 && $r['finance']['total']['known_total'] === '350.5000'
    && $r['finance']['recorded_cost_per_km'] === '1.00'
    && $r['fuels'][0]['measured_cycle_cost_per_100km'] === '57.14',
    'Стоимость первого чека не входит в измеренный цикл; общие расходы считаются один раз');
$gasolineEntries = array_map(static fn(array $entry): array => $entry + [
    'system_uid'=>'fuel-gasoline','system_title'=>'Бензин','fuel_type'=>'gasoline','currency_code'=>'RUB',
], [
    $record(5,9900000,20000,true,null),
    $record(6,10400000,12000,true,150000,'known_fuel'),
]);
$gasolineEntries[0] = array_replace($gasolineEntries[0],['occurred_at'=>'2026-12-01 09:00:00','cost_amount'=>'500.0000']);
$gasolineEntries[1] = array_replace($gasolineEntries[1],['occurred_at'=>'2026-12-03 15:00:00','cost_amount'=>'900.0000']);
$both = VehicleReportService::summary([
    $gasolineEntries[0], ...$reportEntries, $gasolineEntries[1],
], [$workRow], true, 'RUB');
$byFuel = array_column($both['fuels'],null,'fuel_type');
fuelCheck(count($both['fuels']) === 2
    && $byFuel['gasoline']['cycle']['rate_l_100km'] === 8.0
    && $byFuel['gasoline']['measured_cycle_cost_per_100km'] === '600.00'
    && $byFuel['lpg']['cycle']['rate_l_100km'] === 10.86
    && $byFuel['lpg']['measured_cycle_cost_per_100km'] === '57.14',
    'Бензин и LPG рассчитываются на своём пробеге; первый чек не входит в стоимость закрытого цикла');
fuelCheck($both['odometer']['distance_m'] === 500000
    && $both['finance']['total']['known_total'] === '1750.5000'
    && $both['finance']['recorded_cost_per_km'] === '3.50',
    'На общем одометре складываются только денежные расходы, включая обслуживание');

$entriesNoCost = $reportEntries;
$entriesNoCost[1]['cost_amount'] = null;
$m = VehicleReportService::summary($entriesNoCost,[$workRow],true,'RUB');
fuelCheck($m['finance']['total']['missing'] === 1 && $m['finance']['total']['known_total'] === '250.5000'
    && $m['finance']['recorded_cost_per_km'] === null && $m['fuels'][0]['measured_cycle_cost_per_100km'] === null,
    'Неизвестный платёж не превращается в ноль и не даёт точную цену километра');
$entriesMixed = $reportEntries;
$entriesMixed[1]['distance_basis'] = 'mostly_fuel';
$cng = array_replace($reportEntries[0],['system_uid'=>'fuel-b','fuel_type'=>'cng',
    'fuel_unit'=>'kg','quantity_milli'=>1000]);
$restricted = VehicleReportService::summary([...$entriesMixed,$cng],[$workRow],false,'RUB');
fuelCheck(!isset($restricted['finance']) && !isset($restricted['fuels'][0]['expenses'])
    && $restricted['fuels'][0]['cycle']['quality'] === 'estimate' && $restricted['fuels'][1]['cycle']['rate_l_100km'] === null
    && $restricted['fuels'][1]['fuel_unit'] === 'kg' && $restricted['fuels'][1]['filled_milli'] === 1000,
    'Объёмы CNG отдельны, оценка не становится измерением и не раскрывает стоимость');
$onlyWork = VehicleReportService::summary([],[$workRow],true,'RUB');
fuelCheck($onlyWork['odometer']['distance_m'] === null && $onlyWork['finance']['recorded_cost_per_km'] === null,
    'Одного показания одометра недостаточно');
$inconsistent = VehicleReportService::summary($reportEntries,[array_replace($workRow,['odometer_m'=>10100001])],true,'RUB');
fuelCheck(!$inconsistent['odometer']['consistent'] && $inconsistent['finance']['recorded_cost_per_km'] === null,
    'Разный одометр одной минуты исключает коэффициент');
$spanningReplacement = $reportEntries;
$spanningReplacement[2]['odometer_epoch'] = 1;
$spanningReplacement[2]['odometer_m'] = 100000;
$across = VehicleReportService::summary($spanningReplacement,[$workRow],true,'RUB');
fuelCheck($across['odometer']['consistent'] && $across['odometer']['odometer_replaced']
    && $across['odometer']['distance_m'] === null && $across['finance']['recorded_cost_per_km'] === null
    && $across['finance']['total']['known_total'] === '350.5000',
    'Замена одометра не даёт общего пробега и цены за км, но не убирает денежные итоги');
$mismatch = VehicleReportService::summary($reportEntries,[array_replace($workRow,['currency_code'=>'USD'])],true,'RUB');
fuelCheck($mismatch['finance']['total']['known_total'] === '300.0000' && $mismatch['finance']['total']['missing'] === 1,
    'Неподдержанную валюту не складываем');
require_once dirname(__DIR__, 2) . '/modules/auto/services/FuelJournalService.php';
require_once dirname(__DIR__, 2) . '/modules/auto/services/MaintenanceJournalService.php';
require_once dirname(__DIR__, 2) . '/modules/auto/services/VehicleService.php';
require_once dirname(__DIR__, 2) . '/modules/auto/services/VehicleTransferService.php';
$bundle = ['format'=>'notes.auto.vehicle','version'=>1,
    'vehicle'=>['title'=>'Машина','usage_mode'=>'personal','time_zone'=>'Europe/Moscow','currency_code'=>'RUB','archived'=>false],
    'systems'=>[['ref'=>1,'title'=>'Пропан','fuel_type'=>'lpg','fuel_unit'=>'l',
        'started_at'=>'2020-01-01 10:00:00','ended_at'=>null]],
    'refuels'=>[['ref'=>1,'occurred_at'=>'2020-01-02 12:00:00','quantity_milli'=>100000,'fuel_unit'=>'l',
        'cost_amount'=>'1000.0100','currency_code'=>'RUB','odometer_m'=>100000,'trip_m'=>10000,
        'distance_basis'=>'known_fuel','is_full'=>true,'reset_confirmed'=>true]],
    'maintenance'=>[['occurred_at'=>'2020-01-03 12:00:00','kind'=>'lpg_service','title'=>'Фильтр','odometer_m'=>110000,
        'due_on'=>'2020-05-01','due_odometer_m'=>500000,'cost_amount'=>null,'currency_code'=>'RUB']]];
$codec = \Modules\Auto\Services\VehicleTransferService::class;
$raw = json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
fuelCheck($codec::parse($raw) === $bundle,'Перенос сохраняет точную сумму, UTC и связанные единицы');
foreach ([
    static function (array $b): array {$b['vehicle']['owner_user_id']=7;return $b;},
    static function (array $b): array {$b['refuels'][0]['fuel_unit']='kg';return $b;},
    static function (array $b): array {$b['refuels'][]=$b['refuels'][0];return $b;},
    static function (array $b): array {$b['maintenance'][0]['odometer_m']=99000;return $b;},
    static function (array $b): array {$b['systems'][0]['href']='/files/get/7/';return $b;},
    static function (array $b): array {$b['maintenance'][0]['due_on']='2020-01-01';return $b;},
] as $mutate) {
    $rejected=false;
    try {$codec::parse(json_encode($mutate($bundle),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));}
    catch (InvalidArgumentException $expected) {$rejected=true;}
    fuelCheck($rejected,'Файл с чужими правами, связью или противоречивой историей отклоняется');
}
$v2 = array_replace($bundle,['version'=>2,'odometer_events'=>[
    ['event_type'=>'refuel_corrected','entry_ref'=>1,'occurred_at'=>'2020-01-02 12:00:00',
        'old_odometer_m'=>90000,'new_odometer_m'=>100000,'reason'=>'Уточнено по журналу',
        'created_at'=>'2020-01-03 15:00:00.123456'],
    ['event_type'=>'replaced','entry_ref'=>null,'occurred_at'=>'2020-01-03 10:00:00',
        'old_odometer_m'=>102000,'new_odometer_m'=>0,'reason'=>'Новый счётчик',
        'created_at'=>'2020-01-03 15:00:00.234567'],
]]);
$v2['maintenance'][0]['odometer_m'] = 1000;
fuelCheck($codec::parse(json_encode($v2,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) === $v2,
    'Версия 2 переносит исходный след и легитимное снижение после замены');
foreach ([
    static function (array $b): array {$b['odometer_events'][0]['entry_ref']=2;return $b;},
    static function (array $b): array {$b['odometer_events'][0]['new_odometer_m']=99999;return $b;},
    static function (array $b): array {$b['odometer_events'][1]['old_odometer_m']=95000;return $b;},
    static function (array $b): array {$b['odometer_events'][1]['occurred_at']='2020-01-03 12:00:00';return $b;},
    static function (array $b): array {$b['odometer_events'][1]['actor_user_id']=7;return $b;},
] as $mutate) {
    $rejected=false;
    try {$codec::parse(json_encode($mutate($v2),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));}
    catch (InvalidArgumentException $expected) {$rejected=true;}
    fuelCheck($rejected,'Файл не принимает подменённую ссылку, автора, исправление или границу замены');
}
$v3 = array_replace($v2,['version'=>3,'fuel_forecasts'=>[['ref'=>1,'capacity_milli'=>40000,
    'rate_low_milli'=>8000,'rate_high_milli'=>12000,'level_refuel'=>1,'level_low_milli'=>10000,'level_high_milli'=>12000]]]);
fuelCheck($codec::parse(json_encode($v3,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) === $v3,
    'Версия 3 переносит настройки с локальной ссылкой');
foreach ([
    static function (array $b): array {$b['fuel_forecasts'][0]['level_refuel']=2;return $b;},
    static function (array $b): array {$b['fuel_forecasts'][0]['level_high_milli']=41000;return $b;},
    static function (array $b): array {$b['fuel_forecasts'][0]['rate_high_milli']=7000;return $b;},
    static function (array $b): array {$b['fuel_forecasts'][]=$b['fuel_forecasts'][0];return $b;},
] as $mutate) {
    $rejected=false;
    try {$codec::parse(json_encode($mutate($v3),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));}
    catch (InvalidArgumentException $expected) {$rejected=true;}
    fuelCheck($rejected,'Файл не принимает неверный диапазон, повторный контур или чужую опору');
}
$v4 = array_replace($v3,['version'=>4,'fuel_preferences'=>['primary_ref'=>1,'secondary_ref'=>null]]);
fuelCheck($codec::parse(json_encode($v4,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) === $v4,
    'Версия 4 принимает выбор отдельного основного контура');
foreach ([['primary_ref'=>1,'secondary_ref'=>1],['primary_ref'=>1,'secondary_ref'=>2],
    ['primary_ref'=>'1','secondary_ref'=>null],['primary_ref'=>null,'secondary_ref'=>null]] as $badPreference) {
    $rejected=false;
    try {$codec::parse(json_encode(array_replace($v4,['fuel_preferences'=>$badPreference]),JSON_THROW_ON_ERROR));}
    catch (InvalidArgumentException $expected) {$rejected=true;}
    fuelCheck($rejected,'Файл не принимает двойное назначение, чужую ссылку или неправильный формат');
}
echo "Авто: закрытые циклы, доливки, пробег и точность расхода проверены\n";
