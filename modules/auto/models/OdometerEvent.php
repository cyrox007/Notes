<?php

declare(strict_types=1);

namespace Modules\Auto\Models;

use Core\ORM;

final class OdometerEvent extends ORM
{
    protected ?string $_tablename = 'auto_odometer_events';

    public int $vehicle_id;
    public ?int $actor_user_id;
    public int $vehicle_version;
    public string $event_type;
    public ?string $entry_uid;
    public string $occurred_at;
    public int $old_odometer_m;
    public int $new_odometer_m;
    public string $reason;
    public string $created_at;
}
