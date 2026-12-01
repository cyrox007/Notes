<?php

declare(strict_types=1);

$root = __DIR__;
foreach ([
    'services/DefectPriorityPolicy.php',
    'services/DefectHistoryService.php',
    'services/DefectHeavyRequestLimit.php',
    'services/DefectReferenceService.php',
    'services/DefectReferenceLifecycleService.php',
    'services/DefectReferenceImportService.php',
    'services/DefectRegistrationService.php',
    'services/DefectRegistryService.php',
    'services/DefectServiceAssignmentService.php',
    'services/DefectAdministrationService.php',
    'services/DefectReportService.php',
    'services/DefectReportJobQueue.php',
    'controllers/DefectsPageController.php',
    'controllers/DefectsApiController.php',
    'DefectsCapability.php',
    'DefectsRuntimeProvider.php',
] as $file) {
    $path = $root . '/' . $file;
    if (!is_file($path) || is_link($path)) {
        throw new RuntimeException('Не найден или небезопасен файл модуля Дефекты: ' . $file);
    }
    require_once $path;
}

return new \Modules\Defects\DefectsRuntimeProvider();
