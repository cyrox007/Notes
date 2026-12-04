<?php

declare(strict_types=1);

namespace Modules\Auto\Models;

use Core\ORM;

final class MaintenanceEntry extends ORM
{
    protected ?string $_tablename = 'auto_maintenance';
    public string $uid;
    public int $vehicle_id;
    public ?int $actor_user_id;
    public string $kind;
    public string $title;
    public string $occurred_at;
    public int $odometer_m;
    public ?string $due_on;
    public ?int $due_odometer_m;
    public ?string $cost_amount;
    public string $currency_code;
}
