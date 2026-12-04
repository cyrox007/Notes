<?php

declare(strict_types=1);

namespace Modules\Auto\Models;

use Core\ORM;

final class RefuelLink extends ORM
{
    protected ?string $_tablename = 'auto_refuel_links';

    public int $refuel_id;
    public string $target_uid;
    public ?int $actor_user_id;
}
