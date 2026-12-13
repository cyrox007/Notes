<?php

declare(strict_types=1);

namespace Modules\WorkPermits;

use App\Middlewares\ApiLoginRequired;
use App\Middlewares\CSRFMiddleware;
use App\Middlewares\LoginRequared;
use Core\ModuleRuntimeProvider;
use Core\Router;
use Modules\WorkPermits\Controllers\WorkPermitController;

final class WorkPermitsRuntimeProvider implements ModuleRuntimeProvider
{
    public function moduleId(): string
    {
        return 'work-permits';
    }

    public function boot(): void
    {
    }

    /** @return array<string,object> */
    public function capabilities(): array
    {
        return ['workspace.work-permits' => new WorkPermitsCapability()];
    }

    public function registerRoutes(Router $router): void
    {
        $router->group('/work-permits')
            ->add('GET', '/', [WorkPermitController::class, 'index'], [LoginRequared::class], 'work_permits')
            ->add('GET', '/documents', [WorkPermitController::class, 'index'], [LoginRequared::class], 'work_permits_documents')
            ->add('GET', '/journal', [WorkPermitController::class, 'journal'], [LoginRequared::class], 'work_permits_journal')
            ->add('GET', '/references', [WorkPermitController::class, 'referencesPage'], [LoginRequared::class], 'work_permits_references_page')
            ->endGroup();

        $router->group('/api/work-permits')
            ->add('GET', '/', [WorkPermitController::class, 'list'], [ApiLoginRequired::class], 'work_permits_list')
            ->add('GET', '/management', [WorkPermitController::class, 'managementList'], [ApiLoginRequired::class], 'work_permits_management')
            ->add('GET', '/{int:id}', [WorkPermitController::class, 'show'], [ApiLoginRequired::class], 'work_permits_show')
            ->add('GET', '/{int:id}/pdf', [WorkPermitController::class, 'pdf'], [ApiLoginRequired::class], 'work_permits_pdf')
            ->add('POST', '/{int:id}/pdf-jobs', [WorkPermitController::class, 'enqueuePdf'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_pdf_enqueue')
            ->add('GET', '/{int:id}/pdf-jobs/{str:jobId}', [WorkPermitController::class, 'pdfJob'], [ApiLoginRequired::class], 'work_permits_pdf_job')
            ->add('POST', '/', [WorkPermitController::class, 'create'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_create')
            ->add('POST', '/{int:id}/edit', [WorkPermitController::class, 'edit'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_edit')
            ->add('POST', '/{int:id}/issue', [WorkPermitController::class, 'issue'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_issue')
            ->add('POST', '/{int:id}/preparation-permission', [WorkPermitController::class, 'preparationPermission'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_preparation_permission')
            ->add('POST', '/{int:id}/target-briefing', [WorkPermitController::class, 'targetBriefing'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_target_briefing')
            ->add('POST', '/{int:id}/first-admission', [WorkPermitController::class, 'firstAdmission'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_first_admission')
            ->add('POST', '/{int:id}/copy-draft', [WorkPermitController::class, 'copyDraft'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_copy_draft')
            ->add('POST', '/{int:id}/work-period/{str:action}', [WorkPermitController::class, 'workPeriod'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_work_period')
            ->add('POST', '/{int:id}/change-crew', [WorkPermitController::class, 'changeCrew'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_change_crew')
            ->add('POST', '/{int:id}/extend', [WorkPermitController::class, 'extend'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_extend')
            ->add('POST', '/{int:id}/complete', [WorkPermitController::class, 'complete'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_complete')
            ->add('POST', '/{int:id}/close-permit', [WorkPermitController::class, 'closePermit'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_close_permit')
            ->add('POST', '/{int:id}/close-order', [WorkPermitController::class, 'closeOrder'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_close_order')
            ->add('GET', '/templates', [WorkPermitController::class, 'templates'], [ApiLoginRequired::class], 'work_permits_templates')
            ->add('GET', '/templates/{int:id}', [WorkPermitController::class, 'template'], [ApiLoginRequired::class], 'work_permits_template')
            ->add('POST', '/templates', [WorkPermitController::class, 'createTemplate'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_template_create')
            ->add('POST', '/templates/{int:id}/change', [WorkPermitController::class, 'changeTemplate'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_template_change')
            ->add('GET', '/references/{str:kind}', [WorkPermitController::class, 'references'], [ApiLoginRequired::class], 'work_permits_references')
            ->add('POST', '/reference-import/preview', [WorkPermitController::class, 'previewReferenceImport'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_reference_import_preview')
            ->add('POST', '/reference-import/apply', [WorkPermitController::class, 'applyReferenceImport'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_reference_import_apply')
            ->add('POST', '/references/{str:kind}', [WorkPermitController::class, 'createReference'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_reference_create')
            ->add('POST', '/references/{str:kind}/{int:id}/change', [WorkPermitController::class, 'changeReference'], [ApiLoginRequired::class, CSRFMiddleware::class], 'work_permits_reference_change')
            ->endGroup();
    }
}
