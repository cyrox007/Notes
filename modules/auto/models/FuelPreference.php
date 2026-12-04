<?php

declare(strict_types=1);

namespace Modules\Auto\Models;

use Core\ORM;

final class FuelPreference extends ORM
{
    protected ?string $_tablename = 'auto_fuel_preferences';

    public int $vehicle_id;
    public ?int $primary_system_id;
    public ?int $secondary_system_id;
    public int $version;
}
