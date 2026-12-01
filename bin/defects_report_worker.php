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
use App\Services\HeavyJobQueue;
use Modules\Defects\Services\DefectReportService;
use Modules\Defects\Services\DefectReferenceImportService;

$root = CliRuntime::loadEnvironment();
CliRuntime::registerAutoloader($root);
try {
    CliRuntime::admitBackground($root, true);
    $db = DatabaseManager::getInstance();
    $registry = ModuleRegistry::boot($root . '/modules', Version::VERSION,
        new ModuleLifecycleStore($db, new LicenseModuleEntitlementService()));
    $permissions = new PermissionService($db);
    $processed = HeavyJobQueue::forInstallation()->runOne(
        static function (int $actor, string $kind, array $payload) use ($permissions, $registry, $root, $db): array {
            $module = match ($kind) {
                'permit-pdf' => 'work-permits',
                'files-acl' => 'files',
                'report', 'import-preview', 'import-apply' => 'defects',
                default => throw new DomainException('Неизвестный вид задания'),
            };
            if (!$registry->has($module) || !$registry->isRuntimeEnabled($module)) {
                throw new DomainException('Модуль недоступен');
            }
            require_once $root . '/modules/' . $module . '/runtime.php';
            if ($kind === 'permit-pdf') {
                $document = (new \Modules\WorkPermits\WorkPermitsCapability())->draft($payload['id'], $actor);
                if ($document === null || (int) $document['version'] !== $payload['version']) {
                    throw new DomainException('Документ изменился или недоступен');
                }
                $renderer = new \Modules\WorkPermits\Services\WorkPermitPdfRenderer();
                $pdf = $payload['layout'] === 'form'
                    ? $renderer->renderForm($document)
                    : $renderer->render($document);
                return $payload + ['pdf' => base64_encode($pdf)];
            }
            if ($kind === 'files-acl') {
                if (!(new LicenseRuntimePolicy())->canMutate()) {
                    throw new DomainException('Изменение прав сейчас недоступно');
                }
                $access = new \App\Services\Files\FileSpaceAccessService($db);
                (new \App\Services\Files\FileSpaceAdminService($db, $access))->requireAdmin($actor);
                return (new \App\Services\Files\FileSpaceFolderService($db, $access))->setRulesBulk($actor, ...$payload);
            }
            $permissions->requirePermission($actor, 'defects.use');
            $reports = new DefectReportService($db);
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
