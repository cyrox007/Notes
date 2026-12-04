<?php

declare(strict_types=1);

require_once __DIR__ . '/models/Vehicle.php';
require_once __DIR__ . '/models/VehicleAssignment.php';
require_once __DIR__ . '/models/VehicleEvent.php';
require_once __DIR__ . '/models/FuelSystem.php';
require_once __DIR__ . '/models/Refuel.php';
require_once __DIR__ . '/services/FuelCycle.php';
require_once __DIR__ . '/services/FuelJournalService.php';
require_once __DIR__ . '/services/VehicleService.php';
require_once __DIR__ . '/controllers/VehicleController.php';
require_once __DIR__ . '/AutoRuntimeProvider.php';
return new \Modules\Auto\AutoRuntimeProvider();
