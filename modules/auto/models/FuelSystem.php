<?php

declare(strict_types=1);

namespace Modules\Auto\Models;

use Core\ORM;

final class FuelSystem extends ORM
{
    protected ?string $_tablename = 'auto_fuel_systems';
    public string $uid;
    public int $vehicle_id;
    public string $fuel_type;
    public string $fuel_unit;
    public string $title;
    public string $started_at;
    public ?string $ended_at = null;
    public ?int $actor_user_id;
}
