<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/CliRuntime.php';

use App\Services\LicenseModuleEntitlementService;
use App\Services\PermissionService;
use App\Services\LicenseRuntimePolicy;
use Core\CliRuntime;
use Core\DatabaseManager;
use Core\ModuleLifecycleStore;
use Core\ModuleRegistry;
use Core\Version;
use Core\UserActionLog;
use Modules\Defects\Services\DefectReportJobQueue;
use Modules\Defects\Services\DefectReportService;
use Modules\Defects\Services\DefectReferenceImportService;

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
        static function (int $actor, string $kind, array $payload) use ($permissions, $reports, $db): array {
            $permissions->requirePermission($actor, 'defects.use');
            if ($kind === 'report') {
                return $reports->summary($payload['filters'], $payload['after'], $payload['limit']);
            }
            $permissions->requirePermission($actor, 'defects.manage');
            $contents = base64_decode($payload['contents'], true);
            if ($contents === false) {
                throw new RuntimeException('Повреждён файл справочников');
            }
            $import = new DefectReferenceImportService($db);
            if ($kind === 'import-preview') {
                return ['preview' => $import->preview($contents)];
            }
            if ($kind !== 'import-apply' || !(new LicenseRuntimePolicy())->canMutate()) {
                throw new DomainException('Импорт сейчас недоступен');
            }
            $result = $import->apply($contents, $payload['hash'], $actor);
            if ($result['created'] > 0) {
                UserActionLog::emit($actor, 'defects.references.imported', 'defects', 'cli', 'success', 200, $result);
            }
            return ['import' => $result];
        }
    );
    CliRuntime::writeJson(['status' => 'ok', 'processed' => (int) $processed]);
} catch (Throwable $error) {
    CliRuntime::fail($error, true, 'defects_report_worker_failed');
}
