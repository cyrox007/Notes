<?php

declare(strict_types=1);

namespace Modules\Auto\Models;

use Core\ORM;

final class VehicleAssignment extends ORM
{
    protected ?string $_tablename = 'auto_vehicle_assignments';

    public int $vehicle_id;
    public ?int $user_id;
    public string $role;
    public int $can_view_finance = 0;
    public ?int $assigned_by;
    public ?string $ended_at = null;
    public ?int $active_marker = 1;
}
