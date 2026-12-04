<?php

declare(strict_types=1);

namespace Modules\Auto\Services;

/** Расчёт только по одному топливному контуру; вход отсортирован от старых записей к новым. */
final class FuelCycle
{
    /** @param list<array<string,mixed>> $entries @return array<string,mixed> */
    public static function latest(string $fuel, array $entries): array
    {
        if ($fuel === 'cng') return self::unknown('Метан хранится отдельно, методика расхода не утверждена');
        if (!in_array($fuel, ['gasoline','lpg'], true)) return self::unknown('Неизвестная топливная система');

        $lastFull = null;
        $firstFull = null;
        foreach ($entries as $i => $entry) {
            if (!(bool) $entry['is_full']) continue;
            $firstFull = $lastFull;
            $lastFull = $i;
        }
        if ($firstFull === null || $lastFull === null) return self::unknown('Нужны две заправки до полного');

        $first = $entries[$firstFull];
        $last = $entries[$lastFull];
        $epoch = (int) ($first['odometer_epoch'] ?? 0);
        $amountMl = 0;
        $fuelMeters = 0;
        $confirmed = true;
        $mostlyFuel = true;
        $distinctTimestamps = true;
        $odometerValid = (int) $first['odometer_m'] >= 0;
        $previousOdometer = (int) $first['odometer_m'];
        $previousTime = $first['occurred_at'];
        for ($i=$firstFull+1; $i<=$lastFull; $i++) {
            $entry = $entries[$i];
            if ((int) ($entry['odometer_epoch'] ?? 0) !== $epoch) {
                return self::unknown('В цикле менялся общий одометр; нужны две полные заправки после замены');
            }
            if ($entry['fuel_unit'] !== 'l' || (int) $entry['quantity_milli'] <= 0) {
                return self::unknown('В цикле несовместимые единицы или количество топлива');
            }
            $amountMl += (int) $entry['quantity_milli'];
            $currentOdometer = (int) $entry['odometer_m'];
            $interval = $currentOdometer - $previousOdometer;
            $odometerValid = $odometerValid && $interval >= 0;
            $distinctTimestamps = $distinctTimestamps && $previousTime < $entry['occurred_at'];
            $previousTime = $entry['occurred_at'];
            $previousOdometer = $currentOdometer;
            $basis = $entry['distance_basis'];
            $mostlyFuel = $mostlyFuel && in_array($basis, ['fuel_only','known_fuel','mostly_fuel'], true);

            if ($fuel === 'gasoline' && $basis === 'fuel_only') {
                $fuelMeters += $interval;
                continue;
            }
            if ($basis === 'known_fuel' || ($fuel === 'lpg' && $basis === 'fuel_only')) {
                $distance = $entry['trip_m'] === null ? null : (int) $entry['trip_m'];
                if ($distance !== null && $distance >= 0 && $distance <= $interval
                    && ($fuel !== 'lpg' || (bool) $entry['reset_confirmed'])) {
                    $fuelMeters += $distance;
                    continue;
                }
            }
            $confirmed = false;
        }
        if (!$odometerValid || !$distinctTimestamps) return self::unknown('Уточните порядок или показания одометра');
        $distance = $confirmed ? $fuelMeters : ((int) $last['odometer_m'] - (int) $first['odometer_m']);
        if ($distance <= 0 || (!$confirmed && !$mostlyFuel)) {
            return self::unknown('Недостаточно данных о пробеге на выбранном топливе');
        }

        return [
            'quality'=>$confirmed ? 'measured' : 'estimate',
            'rate_l_100km'=>round($amountMl * 100 / $distance, 2),
            'distance_m'=>$distance,
            'fuel_milli'=>$amountMl,
            'first_uid'=>$first['uid'], 'last_uid'=>$last['uid'],
            'open_cycle'=>count($entries) > $lastFull+1,
            'reason'=>$confirmed ? 'Закрытый цикл с подтверждённым пробегом'
                : 'Оценка по общему одометру; бензиновые и газовые участки могут отличаться',
        ];
    }

    private static function unknown(string $reason): array
    {
        return ['quality'=>'unknown','rate_l_100km'=>null,'reason'=>$reason];
    }
}
