<?php

declare(strict_types=1);

namespace Modules\Auto\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Одни правила единиц, денежных сумм и местного времени для автомобильных журналов. */
final class JournalInput
{
    public static function milli(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/^(\d{1,9})(?:[.,](\d{1,3}))?$/D', $value, $m)) {
            throw new InvalidArgumentException('Укажите неотрицательное число с точностью до трёх знаков');
        }
        return (int)$m[1] * 1000 + (int)str_pad($m[2] ?? '', 3, '0');
    }

    public static function cost(mixed $value): ?string
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || !preg_match('/^\d{1,12}(?:[.,]\d{1,4})?$/D', $value)) {
            throw new InvalidArgumentException('Укажите неотрицательную сумму с точностью до четырёх знаков');
        }
        return str_replace(',', '.', $value);
    }

    public static function time(mixed $value, string $zone): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $value)) {
            throw new InvalidArgumentException('Укажите дату и время по часовому поясу машины');
        }
        $local = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone($zone));
        if (!$local || $local->format('Y-m-d\TH:i') !== $value || (int)$local->format('Y') < 1900) {
            throw new InvalidArgumentException('Некорректная дата или время');
        }
        return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function date(mixed $value, string $zone): ?string
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            throw new InvalidArgumentException('Укажите срок по календарной дате');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone($zone));
        if (!$date || $date->format('Y-m-d') !== $value || (int)$date->format('Y') < 1900) {
            throw new InvalidArgumentException('Некорректная дата следующего обслуживания');
        }
        return $value;
    }

    public static function uid(mixed $uid): string
    {
        if (!is_string($uid) || !preg_match('/^[a-f0-9]{32}$/D', $uid)) {
            throw new InvalidArgumentException('Некорректный идентификатор журнала');
        }
        return $uid;
    }
}
