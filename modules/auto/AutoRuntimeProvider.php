<?php

declare(strict_types=1);

namespace Modules\Auto;

use App\Middlewares\ApiCredentialRateLimit;
use App\Middlewares\ApiLoginRequired;
use App\Middlewares\CSRFMiddleware;
use App\Middlewares\LoginRequared;
use Core\DatabaseManager;
use Core\ModuleRuntimeProvider;
use Core\Router;
use Core\WorkspaceSearchProvider;
use Core\AutoAutomationSourceProvider;
use Modules\Auto\Services\MaintenanceReminderService;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\DatabaseNotificationStore;
use Modules\Auto\Controllers\VehicleController;
use Modules\Auto\Services\VehicleService;

final class AutoRuntimeProvider implements ModuleRuntimeProvider, WorkspaceSearchProvider, AutoAutomationSourceProvider
{
    public function moduleId(): string { return 'auto'; }
    public function boot(): void {}
    public function capabilities(): array
    {
        return ['workspace.auto' => $this, self::CAPABILITY_PREFIX . 'auto' => $this];
    }

    public function automationVehicles(DatabaseManager $db, int $actor, string $query, int $offset): array
    {
        return (new VehicleService($db))->automationVehicles($actor,$query,$offset);
    }

    public function assertMaintenanceVehicle(DatabaseManager $db, int $actor, string $vehicleUid): void
    {
        (new VehicleService($db))->automationVehicle($actor, $vehicleUid);
    }

    public function assertMaintenanceSource(DatabaseManager $db, int $actor, string $vehicleUid,
        string $maintenanceUid, string $occurredAt, bool $lock = true): void
    {
        (new MaintenanceReminderService($db, new NotificationService(new DatabaseNotificationStore($db))))
            ->assertPublishedSource($actor, $vehicleUid, $maintenanceUid, $occurredAt, $lock);
    }

    public function searchCandidateIds(int $actor, string $query, int $limit): array
    {
        return (new VehicleService(DatabaseManager::getInstance()))->searchCandidateIds($actor, $query, $limit);
    }

    public function resolveSearchResults(int $actor, array $uids, ?string $searchQuery = null): array
    {
        return (new VehicleService(DatabaseManager::getInstance()))->resolveSearchResults($actor, $uids, $searchQuery);
    }

    public function registerRoutes(Router $router): void
    {
        $router->group('/auto')
            ->add('GET', '/', [VehicleController::class, 'page'], [LoginRequared::class], 'auto_vehicles_page')
            ->endGroup();
        $router->add('GET', '/api/v1/auto/vehicles/{str:uid}', [VehicleController::class, 'readExternal'],
            [ApiCredentialRateLimit::class], 'auto_external_metadata');
        $router->group('/api/auto')
            ->add('GET', '/', [VehicleController::class, 'listing'], [ApiLoginRequired::class], 'auto_vehicles_list')
            ->add('POST', '/import', [VehicleController::class, 'transferImport'],
                [ApiLoginRequired::class, CSRFMiddleware::class], 'auto_vehicle_import')
            ->add('GET', '/{str:uid}/export', [VehicleController::class, 'transferExport'],
                [ApiLoginRequired::class], 'auto_vehicle_export')
            ->add('GET', '/{str:uid}/odometer', [VehicleController::class, 'odometerHistory'],
                [ApiLoginRequired::class], 'auto_odometer_history')
            ->add('GET', '/{str:uid}/fuel', [VehicleController::class, 'fuel'], [ApiLoginRequired::class], 'auto_fuel_list')
            ->add('POST', '/{str:uid}/fuel', [VehicleController::class, 'fuelCommand'],
                [ApiLoginRequired::class, CSRFMiddleware::class], 'auto_fuel_command')
            ->add('GET', '/{str:uid}/fuel/{str:entry}/links', [VehicleController::class, 'refuelLinks'],
                [ApiLoginRequired::class], 'auto_refuel_links')
            ->add('POST', '/{str:uid}/fuel/{str:entry}/links', [VehicleController::class, 'refuelLinkCommand'],
                [ApiLoginRequired::class, CSRFMiddleware::class], 'auto_refuel_link_command')
            ->add('GET', '/{str:uid}/maintenance/{str:entry}/links', [VehicleController::class, 'maintenanceLinks'],
                [ApiLoginRequired::class], 'auto_maintenance_links')
            ->add('POST', '/{str:uid}/maintenance/{str:entry}/links', [VehicleController::class, 'maintenanceLinkCommand'],
                [ApiLoginRequired::class, CSRFMiddleware::class], 'auto_maintenance_link_command')
            ->add('GET', '/{str:uid}/report', [VehicleController::class, 'report'],
                [ApiLoginRequired::class], 'auto_vehicle_report')
            ->add('GET', '/{str:uid}/maintenance', [VehicleController::class, 'maintenance'],
                [ApiLoginRequired::class], 'auto_maintenance_list')
            ->add('POST', '/{str:uid}/maintenance', [VehicleController::class, 'maintenanceCommand'],
                [ApiLoginRequired::class, CSRFMiddleware::class], 'auto_maintenance_command')
            ->add('GET', '/{str:uid}', [VehicleController::class, 'show'], [ApiLoginRequired::class], 'auto_vehicle_show')
            ->add('POST', '/{str:uid}', [VehicleController::class, 'command'],
                [ApiLoginRequired::class, CSRFMiddleware::class], 'auto_vehicle_command')
            ->endGroup();
    }
}
