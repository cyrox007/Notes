<?php

declare(strict_types=1);

namespace Modules\Auto\Models;

use Core\ORM;

final class Vehicle extends ORM
{
    protected ?string $_tablename = 'auto_vehicles';

    public string $uid;
    public ?int $owner_user_id;
    public string $title;
    public string $usage_mode;
    public string $time_zone;
    public string $currency_code;
    public int $archived = 0;
    public int $version = 1;
}
