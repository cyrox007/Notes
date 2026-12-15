<?php

declare(strict_types=1);

namespace Core;

/** Предметная граница наступившего ТО личного автомобиля. */
interface AutoAutomationSourceProvider
{
    public function automationVehicles(DatabaseManager $db, int $actor, string $query, int $offset): array;

    public function assertMaintenanceVehicle(DatabaseManager $db, int $actor, string $vehicleUid): void;

    public function assertMaintenanceSource(DatabaseManager $db, int $actor, string $vehicleUid,
        string $maintenanceUid, string $occurredAt, bool $lock = true): void;
}
