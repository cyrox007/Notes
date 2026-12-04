<?php

declare(strict_types=1);

namespace Modules\Auto\Services;

/** Расчёт только по одному топливному контуру; вход отсортирован от старых записей к новым. */
final class FuelCycle
{
    /** @param list<array<string,mixed>> $entries @return array<string,mixed> */
    public static function latest(string $fuel, array $entries): array
    {
        if (!in_array($fuel, ['gasoline','lpg','cng'], true)) return self::unknown('Неизвестная топливная система');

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
        $unit = $fuel === 'cng' ? $first['fuel_unit'] : 'l';
        if ($fuel === 'cng' && !in_array($unit,['kg','m3'],true)) {
            return self::unknown('Для метана нужны кг или м³');
        }
        $amountMilli = 0;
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
            if ($entry['fuel_unit'] !== $unit || (int) $entry['quantity_milli'] <= 0) {
                return self::unknown('В цикле несовместимые единицы или количество топлива');
            }
            $amountMilli += (int) $entry['quantity_milli'];
            $currentOdometer = (int) $entry['odometer_m'];
            $interval = $currentOdometer - $previousOdometer;
            $odometerValid = $odometerValid && $interval >= 0;
            $distinctTimestamps = $distinctTimestamps && $previousTime < $entry['occurred_at'];
            $previousTime = $entry['occurred_at'];
            $previousOdometer = $currentOdometer;
            $basis = $entry['distance_basis'];
            $mostlyFuel = $mostlyFuel && in_array($basis, ['fuel_only','known_fuel','mostly_fuel'], true);

            $distance = self::confirmedDistance($fuel,$entry,$interval);
            if ($distance !== null) {
                $fuelMeters += $distance;
                continue;
            }
            $confirmed = false;
        }
        if (!$odometerValid || !$distinctTimestamps) return self::unknown('Уточните порядок или показания одометра');
        $distance = $confirmed ? $fuelMeters : ((int) $last['odometer_m'] - (int) $first['odometer_m']);
        if ($distance <= 0 || (!$confirmed && ($fuel === 'cng' || !$mostlyFuel))) {
            return self::unknown('Недостаточно данных о пробеге на выбранном топливе');
        }

        $rate = round($amountMilli * 100 / $distance, 2);
        return [
            'quality'=>$confirmed ? 'measured' : 'estimate',
            'rate_l_100km'=>$unit === 'l' ? $rate : null,
            'rate_per_100km'=>$rate,'rate_unit'=>$unit,
            'distance_m'=>$distance,
            'fuel_milli'=>$amountMilli,
            'first_uid'=>$first['uid'], 'last_uid'=>$last['uid'],
            'open_cycle'=>count($entries) > $lastFull+1,
            'reason'=>$confirmed ? 'Закрытый цикл с подтверждённым пробегом'
                : 'Оценка по общему одометру; бензиновые и газовые участки могут отличаться',
        ];
    }

    /** Оценка на момент последней записи, а не телеметрия текущего остатка. */
    public static function forecast(string $fuel, array $entries, int $epoch, ?int $capacityMl,
        ?array $manualRate = null, ?array $manualLevel = null): array
    {
        if (!in_array($fuel,['gasoline','lpg'],true)) return self::noForecast('Для метана прогноз не рассчитывается');
        if ($capacityMl === null || $capacityMl <= 0) return self::noForecast('Укажите полезную ёмкость бака или баллона');
        $entries = array_values(array_filter($entries,static fn(array $e): bool => (int)($e['odometer_epoch'] ?? 0) === $epoch));
        $previousFull = $anchor = null;
        $rates = [];
        $low = $high = null;
        foreach ($entries as $i=>$entry) {
            if ((bool)$entry['is_full']) {
                if ($previousFull !== null) {
                    $cycle = self::latest($fuel,array_slice($entries,$previousFull,$i-$previousFull+1));
                    if ($cycle['quality'] === 'measured') $rates[] = $cycle['fuel_milli'] * 100 / $cycle['distance_m'];
                }
                $previousFull = $anchor = $i;
                $low = $high = $capacityMl;
            }
            if ($manualLevel !== null && $entry['uid'] === $manualLevel['uid']
                && $manualLevel['low'] >= 0 && $manualLevel['low'] <= $manualLevel['high'] && $manualLevel['high'] <= $capacityMl) {
                $anchor = $i;
                [$low,$high] = [$manualLevel['low'],$manualLevel['high']];
            }
        }
        if ($anchor === null) return self::noForecast('Нужна полная заправка или ручная оценка остатка на текущем счётчике');
        $rates = array_slice($rates,-4);
        $source = 'measured_cycles';
        if (count($rates) >= 2 && min($rates) < max($rates)) {
            [$rateLow,$rateHigh] = [min($rates),max($rates)];
        } elseif ($manualRate !== null && $manualRate['low'] > 0 && $manualRate['high'] > $manualRate['low']) {
            [$rateLow,$rateHigh] = [$manualRate['low']/1000,$manualRate['high']/1000];
            $source = 'manual_rate';
        } else {
            return self::noForecast('Нужны разные измеренные расходы закрытых циклов или ручной диапазон расхода');
        }
        $prev = $entries[$anchor];
        for ($i=$anchor+1;$i<count($entries);++$i) {
            $entry = $entries[$i];
            $interval = (int)$entry['odometer_m'] - (int)$prev['odometer_m'];
            $onFuel = self::confirmedDistance($fuel,$entry,$interval);
            if ($onFuel === null || $prev['occurred_at'] >= $entry['occurred_at']
                || $entry['fuel_unit'] !== 'l' || (int)$entry['quantity_milli'] < 1) {
                return self::noForecast('После опорной записи не подтверждён пробег на выбранном топливе или сброс счётчика');
            }
            if ($onFuel*$rateLow/100 > $high+0.001) {
                return self::noForecast('Записанный пробег не согласуется с указанным остатком и расходом');
            }
            $low = max(0,$low-$onFuel*$rateHigh/100) + (int)$entry['quantity_milli'];
            $high = max(0,$high-$onFuel*$rateLow/100) + (int)$entry['quantity_milli'];
            if ($low > $capacityMl+0.001) return self::noForecast('Доливка не согласуется с полезной ёмкостью');
            $low = min($capacityMl,$low);
            $high = min($capacityMl,$high);
            $prev = $entry;
        }
        $upper = $high / ($rateLow*10);
        if (!is_finite($upper) || $upper > 10000) {
            return self::noForecast('Проверьте полезную ёмкость и расход: оценка выходит за пределы расчёта');
        }
        $minKm = (int)floor($low / ($rateHigh*10));
        $maxKm = (int)ceil($upper);
        $odometer = (int)$prev['odometer_m']/1000;
        return ['lower_km'=>$minKm,'upper_km'=>$maxKm,'odometer_from_km'=>(int)floor($odometer+$minKm),
            'odometer_to_km'=>(int)ceil($odometer+$maxKm),'as_of'=>$prev['occurred_at'],'source'=>$source,
            'reason'=>'Оценка на момент записи при дальнейшей езде на этом топливе; не гарантия фактического остатка'];
    }

    private static function confirmedDistance(string $fuel, array $entry, int $interval): ?int
    {
        if ($interval < 0) return null;
        $basis = $entry['distance_basis'];
        if (in_array($fuel,['gasoline','cng'],true) && $basis === 'fuel_only') return $interval;
        if ($basis !== 'known_fuel' && !($fuel === 'lpg' && $basis === 'fuel_only')) return null;
        if ($entry['trip_m'] === null || ($fuel === 'lpg' && !(bool)$entry['reset_confirmed'])) return null;
        $distance = (int)$entry['trip_m'];
        return $distance >= 0 && $distance <= $interval ? $distance : null;
    }

    private static function noForecast(string $reason): array
    {
        return ['lower_km'=>null,'upper_km'=>null,'reason'=>$reason];
    }

    private static function unknown(string $reason): array
    {
        return ['quality'=>'unknown','rate_l_100km'=>null,'reason'=>$reason];
    }
}
