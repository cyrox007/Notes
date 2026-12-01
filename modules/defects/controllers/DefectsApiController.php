<?php

declare(strict_types=1);

namespace Modules\Defects\Controllers;

use App\Services\PermissionService;
use Core\Controller;
use Core\DatabaseManager;
use Core\Request;
use Core\UserActionLog;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use Modules\Defects\DefectsCapability;
use Modules\Defects\Services\DefectReferenceService;
use Modules\Defects\Services\DefectReferenceLifecycleService;
use Modules\Defects\Services\DefectReferenceImportService;
use Modules\Defects\Services\DefectHistoryService;
use Modules\Defects\Services\DefectHeavyRequestLimit;
use Modules\Defects\Services\DefectReportService;
use Modules\Defects\Services\DefectReportJobQueue;
use Modules\Defects\Services\DefectRegistrationService;
use Modules\Defects\Services\DefectRegistryService;
use Modules\Defects\Services\DefectAdministrationService;
use Modules\Defects\Services\DefectServiceAssignmentService;
use Throwable;

/**
 * HTTP-граница: ядро отвечает за Request, Controller, Router, RBAC и CSRF.
 * Контроллер не выполняет SQL и не создаёт собственный механизм ответа.
 */
final class DefectsApiController extends Controller
{
    public function list(Request $request): void
    {
        $this->handle($request, 'defects.use', function () use ($request): array {
            $filters = $this->reportFilters($request);
            $archived = $request->get('archived', '0');
            if ($archived !== '0' && $archived !== '1') {
                throw new InvalidArgumentException('Неверное состояние архива');
            }
            if ($archived === '1') {
                (new PermissionService())->requirePermission((int) $request->session('user_id', 0), 'defects.manage');
            }
            $filters['archived'] = $archived;
            return $this->reports()->search(
                $filters,
                $this->integer($request->get('limit', 40), 'limit'),
                $this->integer($request->get('after_id', 0), 'after_id')
            );
        });
    }

    public function report(Request $request): void
    {
        $this->handle($request, 'defects.use', function () use ($request): array {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            return ['report' => $this->reports()->summary(
                $this->reportFilters($request),
                $this->integer($request->get('after_area_id', 0), 'after_area_id'),
                $this->integer($request->get('area_limit', 50), 'area_limit')
            )];
        }, heavy: true);
    }

    public function enqueueReport(Request $request): void
    {
        $this->handle($request, 'defects.use', function (int $actor) use ($request): array {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            return ['job_id' => DefectReportJobQueue::forInstallation()->enqueue(
                $actor,
                $this->reportFilters($request),
                $this->integer($request->get('after_area_id', 0), 'after_area_id'),
                $this->integer($request->get('area_limit', 50), 'area_limit')
            )];
        }, 202);
    }

    public function reportJob(Request $request, string $id): void
    {
        $this->handle($request, 'defects.use', static function (int $actor) use ($id): array {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            return DefectReportJobQueue::forInstallation()->status($actor, $id);
        });
    }

    /** @return array<string,mixed> */
    private function reportFilters(Request $request): array
    {
        $filters = [];
        foreach (['status', 'priority', 'area_id', 'object_id', 'service_id', 'from', 'to',
                 'registered_from', 'registered_to', 'due_from', 'due_to', 'sort'] as $key) {
            $value = $request->get($key);
            if ($value !== null) {
                $filters[$key] = $value;
            }
        }
        return $filters;
    }

    public function show(Request $request, int $id): void
    {
        $this->handle($request, 'defects.use', function (int $userId) use ($request, $id): array {
            $record = (new DefectsCapability())->detail($id, $userId);
            if ($record === null) {
                throw new DomainException('Дефект не найден', 404);
            }
            return ['defect' => $record];
        });
    }

    public function history(Request $request, int $id): void
    {
        $this->handle($request, 'defects.use', function (int $userId) use ($request, $id): array {
            $record = (new DefectsCapability())->detail($id, $userId);
            if ($record === null) {
                throw new DomainException('Дефект не найден', 404);
            }
            return ['history' => $this->historyService()->list(
                'defect', $id,
                $this->integer($request->get('limit', 40), 'limit'),
                $this->integer($request->get('after_id', 0), 'after_id')
            )];
        });
    }

    public function referenceHistory(Request $request, string $kind, int $id): void
    {
        $this->handle($request, 'defects.manage', function () use ($request, $kind, $id): array {
            $type = match ($kind) {
                'areas' => 'area',
                'categories' => 'category',
                'objects' => 'object',
                'services' => 'service',
                default => throw new InvalidArgumentException('Неизвестный справочник'),
            };
            return ['history' => $this->historyService()->list(
                $type, $id,
                $this->integer($request->get('limit', 40), 'limit'),
                $this->integer($request->get('after_id', 0), 'after_id')
            )];
        });
    }

    public function references(Request $request): void
    {
        $this->handle($request, 'defects.use', function () use ($request): array {
            $references = $this->referencesService();
            $limit = $this->integer($request->get('limit', 100), 'limit');
            $cursor = $this->integer($request->get('after_id', 0), 'after_id');
            $kind = (string) $request->get('kind', 'areas');
            return ['items' => match ($kind) {
                'areas' => $references->areas($limit, $cursor),
                'categories' => $references->categories($this->integer($request->get('parent_id'), 'parent_id'), $limit, $cursor),
                'objects' => $references->objects($this->integer($request->get('parent_id'), 'parent_id'), $limit, $cursor),
                'services' => $references->services($limit, $cursor),
                default => throw new InvalidArgumentException('Неизвестный справочник'),
            }];
        });
    }

    public function createReference(Request $request): void
    {
        $this->handle($request, 'defects.manage', function (int $userId) use ($request): array {
            $data = $this->payload($request);
            $service = $this->referencesService();
            $name = $this->requiredString($data, 'name');
            $id = match ($data['kind'] ?? null) {
                'areas' => $service->createArea($name, $userId),
                'categories' => $service->createCategory($this->integer($data['parent_id'] ?? null, 'parent_id'), $name, $userId),
                'objects' => $service->createObject($this->integer($data['parent_id'] ?? null, 'parent_id'), $name, $userId),
                'services' => $service->createService($name, $userId),
                default => throw new InvalidArgumentException('Неизвестный справочник'),
            };
            $this->audit($userId, 'defects.reference.created', ['reference_id' => $id, 'kind' => $data['kind']]);
            return ['reference_id' => $id];
        }, 201);
    }

    public function manageReferences(Request $request): void
    {
        $this->handle($request, 'defects.manage', function () use ($request): array {
            $archived = $request->get('archived', '0');
            if (!in_array($archived, ['0', '1'], true)) {
                throw new InvalidArgumentException('Неверное состояние архива');
            }
            return ['references' => $this->referenceLifecycle()->list(
                (string) $request->get('kind', 'areas'),
                $this->integer($request->get('limit', 40), 'limit'),
                $this->integer($request->get('after_id', 0), 'after_id'),
                $archived === '1'
            )];
        });
    }

    public function renameReference(Request $request, string $kind, int $id): void
    {
        $this->mutateReference($request, $kind, $id, 'rename');
    }

    public function archiveReference(Request $request, string $kind, int $id): void
    {
        $this->mutateReference($request, $kind, $id, 'archive');
    }

    public function restoreReference(Request $request, string $kind, int $id): void
    {
        $this->mutateReference($request, $kind, $id, 'restore');
    }

    private function mutateReference(Request $request, string $kind, int $id, string $action): void
    {
        $this->handle($request, 'defects.manage', function (int $userId) use ($request, $kind, $id, $action): array {
            $data = $this->payload($request);
            $version = $this->integer($data['version'] ?? null, 'version');
            $service = $this->referenceLifecycle();
            $result = match ($action) {
                'rename' => $service->rename($kind, $id, $version, $userId, $this->requiredString($data, 'name')),
                'archive' => $service->archive($kind, $id, $version, $userId),
                'restore' => $service->restore($kind, $id, $version, $userId),
                default => throw new InvalidArgumentException('Неизвестное действие'),
            };
            if ($result['changed']) {
                $this->audit($userId, 'defects.reference.' . $action, [
                    'reference_id' => $id,
                    'kind' => $kind,
                    'version' => $result['version'],
                ]);
            }
            return ['reference' => $result];
        });
    }

    public function previewImport(Request $request): void
    {
        $this->handle($request, 'defects.manage', function () use ($request): array {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            return ['preview' => $this->importService()->preview($this->uploadedText($request))];
        }, heavy: true);
    }

    public function applyImport(Request $request): void
    {
        $this->handle($request, 'defects.manage', function (int $userId) use ($request): array {
            $hash = $request->rawPost('expected_hash');
            if (!is_string($hash)) {
                throw new InvalidArgumentException('Предварительный просмотр обязателен');
            }

            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $result = $this->importService()->apply($this->uploadedText($request), $hash, $userId);
            if ($result['created'] > 0) {
                $this->audit($userId, 'defects.references.imported', $result);
            }
            return ['import' => $result];
        }, heavy: true);
    }

    public function enqueueImport(Request $request, string $action): void
    {
        $this->handle($request, 'defects.manage', function (int $actor) use ($request, $action): array {
            $hash = $request->rawPost('expected_hash');
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            return ['job_id' => DefectReportJobQueue::forInstallation()->enqueueImport(
                $actor, 'import-' . $action, $this->uploadedText($request), is_string($hash) ? $hash : null
            )];
        }, 202);
    }

    public function importJob(Request $request, string $id): void
    {
        $this->handle($request, 'defects.manage', static function (int $actor) use ($id): array {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            return DefectReportJobQueue::forInstallation()->status($actor, $id, import: true);
        });
    }

    private function uploadedText(Request $request): string
    {
        $file = $request->file('file');
        if (!is_array($file)) {
            throw new InvalidArgumentException('Файл справочников не загружен');
        }
        $path = $file['tmp_name'] ?? null;
        if (!is_string($path) || !is_uploaded_file($path) || is_link($path)) {
            throw new InvalidArgumentException('Недопустимый загруженный файл');
        }
        $size = filesize($path);
        if (!is_int($size) || $size < 1 || $size > 524288) {
            throw new InvalidArgumentException('Файл должен быть не больше 512 КиБ');
        }
        $data = file_get_contents($path);
        if (!is_string($data)) {
            throw new InvalidArgumentException('Не удалось прочитать файл');
        }
        return $data;
    }

    private function importService(): DefectReferenceImportService
    {
        return new DefectReferenceImportService(DatabaseManager::getInstance());
    }

    public function create(Request $request): void
    {
        $this->handle($request, 'defects.use', function (int $userId) use ($request): array {
            $data = $this->payload($request);
            $services = $data['service_ids'] ?? null;
            if (!is_array($services) || !array_is_list($services)) {
                throw new InvalidArgumentException('Укажите список ответственных служб');
            }

            $serviceIds = array_map(fn (mixed $id): int => $this->integer($id, 'service_ids'), $services);
            $result = (new DefectRegistrationService(DatabaseManager::getInstance()))->register(
                $this->integer($data['object_id'] ?? null, 'object_id'),
                $this->requiredString($data, 'description'),
                $this->requiredString($data, 'priority'),
                $this->discoveredAt($this->requiredString($data, 'discovered_at')),
                $userId,
                $this->requiredString($data, 'registered_by_name'),
                $serviceIds,
                $this->requiredString($data, 'command_id')
            );
            if (!$result['replayed']) {
                $this->audit($userId, 'defects.created', ['defect_id' => $result['id']]);
            }
            return ['defect' => $result];
        }, 201);
    }

    public function updateServices(Request $request, int $id): void
    {
        $this->handle($request, 'defects.manage', function (int $userId) use ($request, $id): array {
            $data = $this->payload($request);
            $items = $data['assignments'] ?? null;
            if (!is_array($items) || !array_is_list($items)) {
                throw new InvalidArgumentException('Укажите список служб и исполнителей');
            }

            $assignments = [];
            foreach ($items as $item) {
                if (!is_array($item) || array_is_list($item)) {
                    throw new InvalidArgumentException('Неверный элемент списка служб');
                }
                $name = $item['executor_name'] ?? null;
                if ($name !== null && !is_string($name)) {
                    throw new InvalidArgumentException('Неверное ФИО исполнителя');
                }
                $assignments[] = [
                    'service_id' => $this->integer($item['service_id'] ?? null, 'service_id'),
                    'executor_name' => $name,
                ];
            }

            $result = (new DefectServiceAssignmentService(DatabaseManager::getInstance()))->replace(
                $id,
                $this->integer($data['version'] ?? null, 'version'),
                $userId,
                $assignments,
                $this->requiredString($data, 'command_id')
            );
            if (!$result['replayed']) {
                $this->audit($userId, 'defects.services.updated', [
                    'defect_id' => $id, 'version' => $result['version'],
                ]);
            }
            return ['defect' => $result];
        });
    }

    public function correct(Request $request, int $id): void
    {
        $this->adminChange($request, $id, 'corrected');
    }

    public function archive(Request $request, int $id): void
    {
        $this->adminChange($request, $id, 'archived');
    }

    public function restore(Request $request, int $id): void
    {
        $this->adminChange($request, $id, 'restored');
    }

    public function reopen(Request $request, int $id): void
    {
        $this->adminChange($request, $id, 'reopened');
    }

    private function adminChange(Request $request, int $id, string $action): void
    {
        $this->handle($request, 'defects.manage', function (int $userId) use ($request, $id, $action): array {
            $data = $this->payload($request);
            $version = $this->integer($data['version'] ?? null, 'version');
            $reason = $this->requiredString($data, 'reason');
            $commandId = $this->requiredString($data, 'command_id');
            $service = new DefectAdministrationService(DatabaseManager::getInstance());
            if ($action === 'corrected') {
                $fields = $data['fields'] ?? null;
                if (!is_array($fields) || array_is_list($fields)) {
                    throw new InvalidArgumentException('Укажите поля для исправления');
                }
                $result = $service->correct($id, $version, $userId, $fields, $reason, $commandId);
            } else {
                $result = match ($action) {
                    'archived' => $service->archive($id, $version, $userId, $reason, $commandId),
                    'reopened' => $service->reopen($id, $version, $userId, $reason, $commandId),
                    default => $service->restore($id, $version, $userId, $reason, $commandId),
                };
            }
            if ($result['changed']) {
                $this->audit($userId, 'defects.' . $action, [
                    'defect_id' => $id, 'version' => $result['version'],
                ]);
            }
            return ['defect' => $result];
        });
    }

    public function close(Request $request, int $id): void
    {
        $this->handle($request, 'defects.use', function (int $userId) use ($request, $id): array {
            $data = $this->payload($request);
            $result = $this->registry()->close(
                $id,
                $this->integer($data['version'] ?? null, 'version'),
                $userId,
                $this->requiredString($data, 'completed_work'),
                $this->requiredString($data, 'command_id'),
                $this->requiredString($data, 'completed_by_name'),
                $this->requiredString($data, 'closed_at'),
                isset($data['close_comment']) && is_string($data['close_comment']) ? $data['close_comment'] : ''
            );
            if (!$result['replayed']) {
                $this->audit($userId, 'defects.closed', ['defect_id' => $result['id']]);
            }
            return ['defect' => $result];
        });
    }

    /** @param callable(int):array<string,mixed> $action */
    private function handle(Request $request, string $permission, callable $action, int $successStatus = 200, bool $heavy = false): void
    {
        try {
            $userId = (int) $request->session('user_id', 0);
            $permissions = new PermissionService();
            // Управление не заменяет базовый доступ к модулю.
            $permissions->requirePermission($userId, 'defects.use');
            if ($permission !== 'defects.use') {
                $permissions->requirePermission($userId, $permission);
            }
            $result = $heavy
                ? (new DefectHeavyRequestLimit(DatabaseManager::getInstance()))->run($userId, fn (): array => $action($userId))
                : $action($userId);
            $this->respond(['status' => 'ok'] + $result, $successStatus);
        } catch (DomainException $error) {
            if ($error->getCode() === 429) {
                header('Retry-After: 2');
                $this->respond(['status' => 'error', 'code' => 'defect_request_busy', 'message' => $error->getMessage()], 429);
                return;
            }
            $status = in_array($error->getCode(), [401, 403, 404, 409], true) ? $error->getCode() : 409;
            $this->respond(['status' => 'error', 'code' => 'defect_conflict', 'message' => $error->getMessage()], $status);
        } catch (InvalidArgumentException $error) {
            $this->respond(['status' => 'error', 'code' => 'invalid_defect_request', 'message' => $error->getMessage()], 422);
        } catch (Throwable $error) {
            error_log('Ошибка модуля Дефекты: ' . $error::class . ': ' . $error->getMessage());
            $this->respond(['status' => 'error', 'code' => 'defect_request_failed', 'message' => 'Не удалось выполнить операцию.'], 500);
        }
    }

    /** @return array<string,mixed> */
    private function payload(Request $request): array
    {
        $data = $request->rawJson();
        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidArgumentException('Тело запроса должно быть JSON-объектом');
        }
        return $data;
    }

    /** @param array<string,mixed> $data */
    private function requiredString(array $data, string $field): string
    {
        $value = $data[$field] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException('Обязательное поле: ' . $field);
        }
        return $value;
    }

    private function integer(mixed $value, string $field): int
    {
        if (!is_int($value) && (!is_string($value) || preg_match('/^\d{1,12}$/D', $value) !== 1)) {
            throw new InvalidArgumentException('Неверное целое значение: ' . $field);
        }
        return (int) $value;
    }

    private function discoveredAt(string $value): DateTimeImmutable
    {
        if (preg_match('/(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            throw new InvalidArgumentException('Дата обнаружения должна содержать часовой пояс');
        }
        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            throw new InvalidArgumentException('Неверная дата обнаружения');
        }
    }

    /** @param array<string,int|string> $context */
    private function audit(int $userId, string $action, array $context): void
    {
        UserActionLog::emit($userId, $action, 'defects', 'http', 'success', 200, $context);
    }

    /** @param array<string,mixed> $body */
    private function respond(array $body, int $status): void
    {
        http_response_code($status);
        header('Cache-Control: private, no-store');
        header('Content-Type: application/json; charset=utf-8');
        $this->responseJson($body);
    }

    private function reports(): DefectReportService
    {
        return new DefectReportService(DatabaseManager::getInstance());
    }

    private function historyService(): DefectHistoryService
    {
        return new DefectHistoryService(DatabaseManager::getInstance());
    }

    private function registry(): DefectRegistryService
    {
        return new DefectRegistryService(DatabaseManager::getInstance());
    }

    private function referenceLifecycle(): DefectReferenceLifecycleService
    {
        return new DefectReferenceLifecycleService(DatabaseManager::getInstance());
    }

    private function referencesService(): DefectReferenceService
    {
        return new DefectReferenceService(DatabaseManager::getInstance());
    }
}
