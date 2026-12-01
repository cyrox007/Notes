<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/CliRuntime.php';

use App\Services\LicenseModuleEntitlementService;
use App\Services\PermissionService;
use Core\CliRuntime;
use Core\DatabaseManager;
use Core\ModuleLifecycleStore;
use Core\ModuleRegistry;
use Core\Version;
use Modules\Defects\Services\DefectReportJobQueue;
use Modules\Defects\Services\DefectReportService;

$root = CliRuntime::loadEnvironment();
CliRuntime::registerAutoloader($root);
try {
    CliRuntime::admitBackground($root, true);
    $db = DatabaseManager::getInstance();
    $registry = ModuleRegistry::boot($root . '/modules', Version::VERSION,
        new ModuleLifecycleStore($db, new LicenseModuleEntitlementService()));
    if (!$registry->has('defects') || !$registry->isRuntimeEnabled('defects')) {
        CliRuntime::writeJson(['status' => 'skipped', 'reason' => 'defects_disabled']);
        exit(0);
    }
    require_once $root . '/modules/defects/runtime.php';
    $permissions = new PermissionService($db);
    $reports = new DefectReportService($db);
    $processed = DefectReportJobQueue::forInstallation()->runOne(
        static function (int $actor, array $filters, int $after, int $limit) use ($permissions, $reports): array {
            $permissions->requirePermission($actor, 'defects.use');
            return $reports->summary($filters, $after, $limit);
        }
    );
    CliRuntime::writeJson(['status' => 'ok', 'processed' => (int) $processed]);
} catch (Throwable $error) {
    CliRuntime::fail($error, true, 'defects_report_worker_failed');
}
