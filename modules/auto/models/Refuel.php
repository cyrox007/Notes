<?php

declare(strict_types=1);

namespace Modules\Auto\Models;

use Core\ORM;

final class Refuel extends ORM
{
    protected ?string $_tablename = 'auto_refuels';
    public string $uid;
    public int $fuel_system_id;
    public ?int $actor_user_id;
    public string $occurred_at;
    public int $quantity_milli;
    public string $fuel_unit;
    public ?string $cost_amount;
    public string $currency_code;
    public int $odometer_m;
    public ?int $trip_m;
    public string $distance_basis;
    public int $is_full;
    public int $reset_confirmed;
}
