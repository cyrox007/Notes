<?php

declare(strict_types=1);

namespace Modules\Auto\Models;

use Core\ORM;

final class MaintenanceReminder extends ORM
{
    protected ?string $_tablename = 'auto_maintenance_reminders';
    public int $maintenance_id;
    public ?string $sent_at = null;
}
