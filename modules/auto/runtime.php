<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/WorkspaceSearchProvider.php';
require_once dirname(__DIR__, 2) . '/core/AutoAutomationSourceProvider.php';
require_once __DIR__ . '/models/Vehicle.php';
require_once __DIR__ . '/models/VehicleAssignment.php';
require_once __DIR__ . '/models/VehicleEvent.php';
require_once __DIR__ . '/models/OdometerEvent.php';
require_once __DIR__ . '/models/FuelSystem.php';
require_once __DIR__ . '/models/FuelForecast.php';
require_once __DIR__ . '/models/FuelPreference.php';
require_once __DIR__ . '/models/Refuel.php';
require_once __DIR__ . '/models/MaintenanceEntry.php';
require_once __DIR__ . '/models/MaintenanceLink.php';
require_once __DIR__ . '/models/RefuelLink.php';
require_once __DIR__ . '/models/MaintenanceReminder.php';
require_once __DIR__ . '/services/JournalInput.php';
require_once __DIR__ . '/services/FuelCycle.php';
require_once __DIR__ . '/services/FuelJournalService.php';
require_once __DIR__ . '/services/MaintenanceJournalService.php';
require_once __DIR__ . '/services/JournalLinkService.php';
require_once __DIR__ . '/services/MaintenanceReminderService.php';
require_once __DIR__ . '/services/VehicleService.php';
require_once __DIR__ . '/services/VehicleReportService.php';
require_once __DIR__ . '/services/VehicleTransferService.php';
require_once __DIR__ . '/controllers/VehicleController.php';
require_once __DIR__ . '/AutoRuntimeProvider.php';
return new \Modules\Auto\AutoRuntimeProvider();
