<?php

declare(strict_types=1);

namespace Modules\Auto\Models;

use Core\ORM;

final class MaintenanceLink extends ORM
{
    protected ?string $_tablename = 'auto_maintenance_links';
    public int $maintenance_id;
    public string $link_kind;
    public string $target_uid;
    public ?int $actor_user_id;
}
