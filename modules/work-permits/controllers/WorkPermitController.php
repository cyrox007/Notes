<?php

declare(strict_types=1);

namespace Modules\WorkPermits\Controllers;

use App\Services\PermissionService;
use Core\Controller;
use Core\DatabaseManager;
use Core\Request;
use Core\UserActionLog;
use DomainException;
use InvalidArgumentException;
use Modules\WorkPermits\WorkPermitsCapability;
use Modules\WorkPermits\Services\WorkPermitDraftService;
use Modules\WorkPermits\Services\WorkPermitDraftEditService;
use Modules\WorkPermits\Services\WorkPermitIssuanceService;
use Modules\WorkPermits\Services\WorkPermitDailyService;
use Modules\WorkPermits\Services\WorkPermitChangeService;
use Modules\WorkPermits\Services\WorkPermitClosureService;
use Modules\WorkPermits\Services\WorkPermitSafetyAuthorizationService;
use Modules\WorkPermits\Services\WorkPermitPdfRenderer;
use Throwable;

/**
 * Тонкая HTTP-граница: доступ и CSRF контролирует ядро,
 * SQL и предметные ограничения принадлежат сервису модуля.
 */
final class WorkPermitController extends Controller
{
    public function index(Request $request): void
    {
        $this->renderSection($request, 'documents');
    }

    public function journal(Request $request): void
    {
        $this->renderSection($request, 'journal');
    }

    public function referencesPage(Request $request): void
    {
        $this->renderSection($request, 'references');
    }

    private function renderSection(Request $request, string $section): void
    {
        $id = (int) $request->session('user_id', 0);
        if (!(new PermissionService())->hasPermission($id, 'work_permits.use')) {
            http_response_code(403);
            echo 'Нет доступа к модулю «Журнал нарядов допусков и распоряжений»';
            return;
        }
        $user = DatabaseManager::getInstance()->fetchOne(
            'SELECT id,uid,username,firstname,lastname,avatar,role,is_active FROM users WHERE id=:id',
            [':id' => $id]
        );
        if ($user === null) {
            http_response_code(404);
            return;
        }
        $canManage = (new PermissionService())->hasPermission($id, 'work_permits.manage');
        if ($section !== 'documents' && !$canManage) {
            http_response_code(403);
            echo 'Нет прав для просмотра этого раздела ЖНДР';
            return;
        }
        $this->render_template('@work-permits/index', [
            'user' => $user,
            'csrf_input' => $this->getCSRFInputTag(),
            'can_manage_references' => $canManage,
            'section' => $section,
        ]);
    }

    public function list(Request $request): void
    {
        $this->handle($request, function (int $actor) use ($request): array {
            return $this->drafts()->listMine(
                $actor,
                $this->number($request->get('limit', 20), 'limit'),
                $this->number($request->get('before_id', 0), 'before_id'),
                (string) $request->get('state', 'active')
            );
        });
    }

    public function show(Request $request, int $id): void
    {
        $this->handle($request, function (int $actor) use ($id): array {
            $document = (new WorkPermitsCapability())->draft($id, $actor);
            if ($document === null) {
                throw new DomainException('Документ не найден или недоступен', 404);
            }
            return ['document' => $document];
        });
    }

    /** Скачивание только собственного наряда или наряда при праве управления. */
    public function pdf(Request $request, int $id): void
    {
        $actor = (int) $request->session('user_id', 0);
        try {
            $document = (new WorkPermitsCapability())->draft($id, $actor);
        } catch (DomainException $error) {
            http_response_code(403);
            return;
        }
        if ($document === null) {
            http_response_code(404);
            return;
        }
        $layout = (string) $request->get('layout', 'report');
        if (!in_array($layout, ['report', 'form'], true)) {
            http_response_code(400);
            return;
        }
        try {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $renderer = new WorkPermitPdfRenderer();
            // Не подменяем существующую учётную копию неподтверждённым бланком.
            $output = (new \App\Services\HeavyRequestLimit(DatabaseManager::getInstance()))->run(
                $actor,
                static fn (): string => $layout === 'form'
                    ? $renderer->renderForm($document)
                    : $renderer->render($document)
            );
        } catch (DomainException $error) {
            if ($error->getCode() === 429) {
                header('Retry-After: 2');
            }
            http_response_code(in_array($error->getCode(), [409, 429], true) ? $error->getCode() : 400);
            header('Content-Type: text/plain; charset=utf-8');
            echo $error->getMessage();
            return;
        } catch (Throwable $error) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Формирование PDF временно недоступно: проверьте локальный шрифт и журнал сервера.';
            error_log('[Наряды/PDF] ' . $error->getMessage());
            return;
        }

        UserActionLog::emit($actor, 'work_permits.pdf_export', 'work-permits',
            'http', 'success', 200, ['document_id' => $id, 'version' => $document['version']]);
        header('Content-Type: application/pdf');
        $filename = $layout === 'form' ? 'naryad-maket-' : 'naryad-';
        header('Content-Disposition: attachment; filename="' . $filename . $id . '.pdf"');
        header('Content-Length: ' . strlen($output));
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        echo $output;
    }

    public function enqueuePdf(Request $request, int $id): void
    {
        $this->handle($request, function (int $actor) use ($request, $id): array {
            $document = (new WorkPermitsCapability())->draft($id, $actor);
            if ($document === null) {
                throw new DomainException('Документ не найден или недоступен', 404);
            }
            $layout = (string) $request->get('layout', 'report');
            if (!in_array($layout, ['report', 'form'], true)) {
                throw new InvalidArgumentException('Некорректный вид PDF');
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            return ['job_id' => \App\Services\HeavyJobQueue::forInstallation()->enqueueOperation(
                $actor, 'permit-pdf', ['id' => $id, 'layout' => $layout, 'version' => (int) $document['version']]
            )];
        }, 202);
    }

    public function pdfJob(Request $request, int $id, string $jobId): void
    {
        $actor = (int) $request->session('user_id', 0);
        try {
            $document = (new WorkPermitsCapability())->draft($id, $actor);
            if ($document === null) {
                throw new DomainException('Документ не найден или недоступен', 404);
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $job = \App\Services\HeavyJobQueue::forInstallation()->status($actor, $jobId, 'permit-pdf');
            if ($job['state'] !== 'ready' || $request->get('download') !== '1') {
                $this->responseJson(['status' => 'ok', 'state' => $job['state']]);
                return;
            }
            $result = $job['result'];
            if ($result['id'] !== $id || $result['version'] !== (int) $document['version']) {
                throw new DomainException('Документ изменился. Запросите PDF заново.', 409);
            }
            $pdf = base64_decode($result['pdf'], true);
            if ($pdf === false) {
                throw new \RuntimeException('Повреждён результат формирования PDF');
            }
            $filename = $result['layout'] === 'form' ? 'naryad-maket-' : 'naryad-';
            UserActionLog::emit($actor, 'work_permits.pdf_export', 'work-permits', 'http', 'success', 200,
                ['document_id' => $id, 'version' => $document['version']]);
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $filename . $id . '.pdf"');
            header('Cache-Control: private, no-store, max-age=0');
            header('X-Content-Type-Options: nosniff');
            header('Content-Length: ' . strlen($pdf));
            echo $pdf;
        } catch (DomainException $error) {
            http_response_code(in_array($error->getCode(), [403, 404, 409], true) ? $error->getCode() : 403);
            $this->responseJson(['status' => 'error', 'message' => $error->getMessage()]);
        } catch (Throwable $error) {
            http_response_code(500);
            $this->responseJson(['status' => 'error', 'message' => 'Не удалось получить PDF']);
        }
    }

    public function managementList(Request $request): void
    {
        $this->handle($request, function (int $actor) use ($request): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            return $this->drafts()->managementList(
                $this->number($request->get('limit', 20), 'limit'),
                $this->number($request->get('before_id', 0), 'before_id'),
                (string) $request->get('state', 'active')
            );
        });
    }

    public function create(Request $request): void
    {
        $this->handle($request, function (int $actor) use ($request): array {
            $payload = $this->json($request);
            $created = $this->drafts()->create($actor, $payload);
            if (!$created['replayed']) {
                UserActionLog::emit($actor, 'work_permits.draft_created', 'work-permits', 'http',
                    'success', 201, ['document_id' => $created['id'], 'kind' => $payload['kind']]);
            }
            return ['document' => $created];
        }, 201);
    }

    public function copyDraft(Request $request, int $id): void
    {
        $this->handle($request, function (int $actor) use ($request, $id): array {
            $payload = $this->json($request);
            $version = $this->number($payload['version'] ?? null, 'version');
            unset($payload['version']);
            $created = $this->drafts()->copyDraft(
                $id, $version, $actor, (new PermissionService())->hasPermission($actor, 'work_permits.manage'),
                $payload
            );
            if (!$created['replayed']) {
                UserActionLog::emit($actor, 'work_permits.draft_created', 'work-permits', 'http',
                    'success', 201, ['document_id' => $created['id'], 'source_document_id' => $id]);
            }
            return ['document' => $created];
        }, 201);
    }

    public function edit(Request $request, int $id): void
    {
        $this->handle($request, function (int $actor) use ($request, $id): array {
            $changed = (new WorkPermitDraftEditService(DatabaseManager::getInstance()))
                ->save($id, $actor, $this->json($request));
            if (!$changed['replayed']) {
                UserActionLog::emit($actor, 'work_permits.draft_updated', 'work-permits',
                    'http', 'success', 200, [
                        'document_id' => $id, 'version' => $changed['version'],
                    ]);
            }
            return ['document' => $changed];
        });
    }

    /** Только управление модулем: регистрация события выдачи не равна подписи работника. */
    public function issue(Request $request, int $id): void
    {
        $this->handle($request, function (int $actor) use ($request, $id): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            $result = (new WorkPermitIssuanceService(DatabaseManager::getInstance()))
                ->issue($id, $actor, $this->json($request));
            if (!$result['replayed']) {
                UserActionLog::emit($actor, 'work_permits.issued', 'work-permits', 'http',
                    'success', 200, ['document_id' => $id, 'version' => $result['version']]);
            }
            return ['document' => $result];
        });
    }

    public function firstAdmission(Request $request, int $id): void
    {
        $this->handle($request, function (int $actor) use ($request, $id): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            $result = (new WorkPermitIssuanceService(DatabaseManager::getInstance()))
                ->firstAdmission($id, $actor, $this->json($request));
            if (!$result['replayed']) {
                UserActionLog::emit($actor, 'work_permits.first_admission', 'work-permits',
                    'http', 'success', 200, ['document_id' => $id, 'version' => $result['version']]);
            }
            return ['document' => $result];
        });
    }

    /** Фактически полученное разрешение на подготовку рабочего места. */
    public function preparationPermission(Request $request, int $id): void
    {
        $this->safetyRecord($request, $id, 'preparation_permission');
    }

    /** Самостоятельная учётная строка целевого инструктажа получателя. */
    public function targetBriefing(Request $request, int $id): void
    {
        $this->safetyRecord($request, $id, 'target_briefing');
    }

    private function safetyRecord(Request $request, int $id, string $action): void
    {
        $this->handle($request, function (int $actor) use ($request, $id, $action): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            $service = new WorkPermitSafetyAuthorizationService(DatabaseManager::getInstance());
            $input = $this->json($request);
            $result = $action === 'preparation_permission'
                ? $service->preparationPermission($id, $actor, $input)
                : $service->targetBriefing($id, $actor, $input);
            if (!$result['replayed']) {
                UserActionLog::emit($actor, 'work_permits.' . $action, 'work-permits',
                    'http', 'success', 200,
                    ['document_id' => $id, 'version' => $result['version']]);
            }
            return ['document' => $result];
        });
    }

    /** Допуск и остановка работ: отдельное право управления и CSRF. */
    public function workPeriod(Request $request, int $id, string $action): void
    {
        $this->handle($request, function (int $actor) use ($request, $id, $action): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            $service = new WorkPermitDailyService(DatabaseManager::getInstance());
            $input = $this->json($request);
            $result = in_array($action, ['daily_admission', 'resume'], true)
                ? $service->start($id, $actor, $action, $input)
                : $service->finish($id, $actor, $action, $input);
            if (!$result['replayed']) {
                UserActionLog::emit($actor, 'work_permits.' . $action, 'work-permits',
                    'http', 'success', 200, ['document_id' => $id, 'version' => $result['version']]);
            }
            return ['document' => $result];
        });
    }

    /** Изменение состава без изменения выдавшего и производителя работ. */
    public function changeCrew(Request $request, int $id): void
    {
        $this->changeIssuedPermit($request, $id, 'crew_change');
    }

    public function extend(Request $request, int $id): void
    {
        $this->changeIssuedPermit($request, $id, 'extension');
    }

    private function changeIssuedPermit(Request $request, int $id, string $action): void
    {
        $this->handle($request, function (int $actor) use ($request, $id, $action): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            $service = new WorkPermitChangeService(DatabaseManager::getInstance());
            $input = $this->json($request);
            $changed = $action === 'crew_change'
                ? $service->changeCrew($id, $actor, $input)
                : $service->extend($id, $actor, $input);
            if (!$changed['replayed']) {
                UserActionLog::emit($actor, 'work_permits.' . $action, 'work-permits',
                    'http', 'success', 200, ['document_id' => $id, 'version' => $changed['version']]);
            }
            return ['document' => $changed];
        });
    }

    public function complete(Request $request, int $id): void
    {
        $this->closeStage($request, $id, 'complete');
    }

    public function closePermit(Request $request, int $id): void
    {
        $this->closeStage($request, $id, 'close_permit');
    }

    public function closeOrder(Request $request, int $id): void
    {
        $this->closeStage($request, $id, 'close_order');
    }

    /** Оформление событий завершения требует отдельного административного права. */
    private function closeStage(Request $request, int $id, string $action): void
    {
        $this->handle($request, function (int $actor) use ($request, $id, $action): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            $service = new WorkPermitClosureService(DatabaseManager::getInstance());
            $input = $this->json($request);
            $result = match ($action) {
                'complete' => $service->complete($id, $actor, $input),
                'close_permit' => $service->closePermit($id, $actor, $input),
                'close_order' => $service->closeOrder($id, $actor, $input),
            };
            if (!$result['replayed']) {
                UserActionLog::emit($actor, 'work_permits.' . $action, 'work-permits',
                    'http', 'success', 200, [
                        'document_id' => $id, 'version' => $result['version'],
                    ]);
            }
            return ['document' => $result];
        });
    }

    /** Выбор действующих шаблонов: только внутри организации. */
    public function templates(Request $request): void
    {
        $this->handle($request, function (int $actor) use ($request): array {
            $archived = (string) $request->get('archived', '0') === '1';
            if ($archived) {
                (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            }
            return $this->templatesService()->listing(
                $this->number($request->get('organization_id', 0), 'organization_id'),
                (string) $request->get('kind', ''),
                $archived,
                $this->number($request->get('limit', 50), 'limit'),
                $this->number($request->get('before_id', 0), 'before_id')
            );
        });
    }

    public function template(Request $request, int $id): void
    {
        $this->handle($request, function (int $actor) use ($request, $id): array {
            $archived = (string) $request->get('archived', '0') === '1';
            if ($archived) {
                (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            }
            return ['template' => $this->templatesService()->detail(
                $id,
                $this->number($request->get('organization_id', 0), 'organization_id'),
                $archived
            )];
        });
    }

    public function createTemplate(Request $request): void
    {
        $this->handle($request, function (int $actor) use ($request): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            $created = $this->templatesService()->create($actor, $this->json($request));
            UserActionLog::emit($actor, 'work_permits.template_created', 'work-permits',
                'http', 'success', 201, ['template_id' => $created['id']]);
            return ['template' => $created];
        }, 201);
    }

    public function changeTemplate(Request $request, int $id): void
    {
        $this->handle($request, function (int $actor) use ($request, $id): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            $input = $this->json($request);
            $changed = $this->templatesService()->change($actor, $id, $input);
            UserActionLog::emit($actor, 'work_permits.template_changed', 'work-permits',
                'http', 'success', 200, [
                    'template_id' => $id, 'action' => $input['action'] ?? '',
                ]);
            return ['template' => $changed];
        });
    }

    private function templatesService(): \Modules\WorkPermits\Services\WorkPermitTemplateService
    {
        return new \Modules\WorkPermits\Services\WorkPermitTemplateService(DatabaseManager::getInstance());
    }

    /** Ограниченный список для формы; архив виден только управляющему. */
    public function references(Request $request, string $kind): void
    {
        $this->handle($request, function (int $actor) use ($request, $kind): array {
            $archived = (string) $request->get('archived', '0') === '1';
            if ($archived) {
                (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            }
            return $this->referencesService()->listing(
                $kind,
                $this->number($request->get('organization_id', 0), 'organization_id'),
                $archived,
                $this->number($request->get('limit', 50), 'limit'),
                $this->number($request->get('before_id', 0), 'before_id')
            );
        });
    }

    public function previewReferenceImport(Request $request): void
    {
        $this->handle($request, function (int $actor) use ($request): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            $service = new \Modules\WorkPermits\Services\WorkPermitReferenceImportService(DatabaseManager::getInstance());
            return ['preview' => $service->preview(\Core\ReferenceImport::uploadedText($request))];
        });
    }

    public function applyReferenceImport(Request $request): void
    {
        $this->handle($request, function (int $actor) use ($request): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            $hash = $request->rawPost('expected_hash');
            if (!is_string($hash)) {
                throw new InvalidArgumentException('Предварительный просмотр обязателен');
            }
            $service = new \Modules\WorkPermits\Services\WorkPermitReferenceImportService(DatabaseManager::getInstance());
            $result = $service->apply(\Core\ReferenceImport::uploadedText($request), $hash, $actor);
            if ($result['created'] > 0) {
                UserActionLog::emit($actor, 'work_permits.references.imported', 'work-permits',
                    'http', 'success', 200, $result);
            }
            return ['import' => $result];
        });
    }

    public function createReference(Request $request, string $kind): void
    {
        $this->handle($request, function (int $actor) use ($request, $kind): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            $created = $this->referencesService()->create($kind, $this->json($request), $actor);
            UserActionLog::emit($actor, 'work_permits.reference_created', 'work-permits',
                'http', 'success', 201, ['kind' => $kind, 'id' => $created['id']]);
            return ['reference' => $created];
        }, 201);
    }

    public function changeReference(Request $request, string $kind, int $id): void
    {
        $this->handle($request, function (int $actor) use ($request, $kind, $id): array {
            (new PermissionService())->requirePermission($actor, 'work_permits.manage');
            $payload = $this->json($request);
            $action = $payload['action'] ?? null;
            if ($action === 'set_time_zone') {
                if ($kind !== 'organizations') {
                    throw new InvalidArgumentException('Часовой пояс настраивается только у организации');
                }
                $updated = $this->referencesService()->changeTimeZone(
                    $id, $this->number($payload['version'] ?? null, 'version'),
                    $actor, $payload['time_zone'] ?? null
                );
                UserActionLog::emit($actor, 'work_permits.time_zone_changed',
                    'work-permits', 'http', 'success', 200, ['id' => $id]);
                return ['reference' => $updated];
            }
            $name = $action === 'rename' ? ($payload['name'] ?? null) : null;
            if ($action === 'rename' && !is_string($name)) {
                throw new InvalidArgumentException('Название должно быть строкой');
            }
            $archived = match ($action) {
                'archive' => true,
                'restore' => false,
                'rename' => null,
                default => throw new InvalidArgumentException('Неизвестное действие со справочником'),
            };
            $updated = $this->referencesService()->change(
                $kind, $id, $this->number($payload['version'] ?? null, 'version'),
                $actor, $name, $archived
            );
            UserActionLog::emit($actor, 'work_permits.reference_changed', 'work-permits',
                'http', 'success', 200, ['kind' => $kind, 'id' => $id, 'action' => $action]);
            return ['reference' => $updated];
        });
    }

    /** @return array<string,mixed> */
    private function json(Request $request): array
    {
        $payload = $request->rawJson();
        if (!is_array($payload) || array_is_list($payload)) {
            throw new InvalidArgumentException('Ожидается JSON-объект');
        }
        return $payload;
    }

    private function referencesService(): \Modules\WorkPermits\Services\WorkPermitReferenceService
    {
        return new \Modules\WorkPermits\Services\WorkPermitReferenceService(DatabaseManager::getInstance());
    }

    private function drafts(): WorkPermitDraftService
    {
        return new WorkPermitDraftService(DatabaseManager::getInstance());
    }

    private function number(mixed $value, string $name): int
    {
        if (!is_int($value) && (!is_string($value) || preg_match('/^\d{1,15}$/D', $value) !== 1)) {
            throw new InvalidArgumentException('Некорректное число: ' . $name);
        }
        return (int) $value;
    }

    /** @param callable(int):array<string,mixed> $operation */
    private function handle(Request $request, callable $operation, int $status = 200): void
    {
        try {
            $actor = (int) $request->session('user_id', 0);
            (new PermissionService())->requirePermission($actor, 'work_permits.use');
            $this->respond(['status' => 'ok'] + $operation($actor), $status);
        } catch (DomainException $error) {
            if ($error->getCode() === 429) {
                header('Retry-After: 2');
            }
            $code = in_array($error->getCode(), [401, 403, 404, 409, 429], true) ? $error->getCode() : 409;
            $this->respond(['status' => 'error', 'message' => $error->getMessage()], $code);
        } catch (InvalidArgumentException $error) {
            $this->respond(['status' => 'error', 'message' => $error->getMessage()], 422);
        } catch (Throwable $error) {
            error_log('Ошибка журнала нарядов: ' . $error::class);
            $this->respond(['status' => 'error', 'message' => 'Не удалось выполнить операцию с документом.'], 500);
        }
    }

    /** @param array<string,mixed> $payload */
    private function respond(array $payload, int $code): void
    {
        http_response_code($code);
        header('Cache-Control: private, no-store');
        header('Content-Type: application/json; charset=utf-8');
        $this->responseJson($payload);
    }
}
