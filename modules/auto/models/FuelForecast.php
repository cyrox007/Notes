<?php

declare(strict_types=1);

namespace Modules\Auto\Models;

use Core\ORM;

final class FuelForecast extends ORM
{
    protected ?string $_tablename = 'auto_fuel_forecast';

    public int $fuel_system_id;
    public ?int $capacity_milli;
    public ?int $rate_low_milli;
    public ?int $rate_high_milli;
    public ?int $level_refuel_id;
    public ?int $level_low_milli;
    public ?int $level_high_milli;
    public int $version;
}
