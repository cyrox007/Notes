<?php

declare(strict_types=1);

namespace Modules\Auto\Models;

use Core\ORM;

final class VehicleEvent extends ORM
{
    protected ?string $_tablename = 'auto_vehicle_events';

    public int $vehicle_id;
    public ?int $actor_user_id;
    public string $event_type;
    public ?int $subject_user_id = null;
    public int $version;
}
