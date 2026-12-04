<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/modules/auto/services/FuelCycle.php';
require_once dirname(__DIR__, 2) . '/modules/auto/services/JournalInput.php';
use Modules\Auto\Services\FuelCycle;
use Modules\Auto\Services\JournalInput;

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
fuelCheck(FuelCycle::latest('cng',[$first,$last])['rate_l_100km'] === null, 'Метан не пользуется формулой LPG');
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
echo "Авто: закрытые циклы, доливки, пробег и точность расхода проверены\n";
