<?php

declare(strict_types=1);

namespace App\Services;

use Core\ModuleRegistry;
use Core\ModuleRuntimeLoader;
use DomainException;
use InvalidArgumentException;

/**
 * Каталог установленных модулей; изменение состояния требует разрешения лицензии.
 */
final class ModuleManagementService
{
    /** @var array<string,string> */
    private const MODULE_LABELS = [
        'admin' => 'Администрирование',
        'calendar' => 'Календарь',
        'files' => 'Файлы',
        'messenger' => 'Мессенджер',
        'notes' => 'Заметки',
        'profile' => 'Профиль',
        'tasks' => 'Задачи',
    ];

    private const OPTIONAL_ACCESS_DIAGNOSTICS = ['boards' => 'Доски', 'auto' => 'Авто'];

    private PermissionService $permissions;
    private LicenseModuleEntitlementService $entitlements;

    public function __construct(
        private ?ModuleRegistry $registry = null,
        ?PermissionService $permissions = null,
        ?LicenseModuleEntitlementService $entitlements = null,
    ) {
        $this->registry ??= ModuleRegistry::getInstance();
        $this->permissions = $permissions ?? new PermissionService();
        $this->entitlements = $entitlements ?? new LicenseModuleEntitlementService();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function snapshot(int $actorId): array
    {
        $this->requireManager($actorId);

        $rows = [];
        $grants = $this->permissions->permissionsForUser($actorId);
        foreach ($this->registry->all() as $moduleId => $manifest) {
            $decision = $this->entitlements->decision($manifest);
            $lifecycle = $this->registry->lifecycleFor($moduleId);
            $rows[] = [
                'id' => $moduleId,
                'name' => self::MODULE_LABELS[$moduleId] ?? $manifest->name(),
                'version' => $manifest->version(),
                'required' => $manifest->required(),
                'license_feature' => $decision['feature'],
                'license_entitled' => (bool) $decision['entitled'],
                'license_reason' => $decision['reason'],
                'configured_state' => (string) ($lifecycle['configured_state'] ?? ''),
                'effective_state' => (string) ($lifecycle['effective_state'] ?? ''),
                'last_error' => trim((string) ($lifecycle['last_error'] ?? '')),
                'dependencies' => $manifest->dependencies(),
                'access_reason' => $this->accessReason($moduleId, (bool) $decision['entitled'], $lifecycle, $grants),
            ];
        }
        foreach (self::OPTIONAL_ACCESS_DIAGNOSTICS as $moduleId => $label) {
            if (!$this->registry->has($moduleId)) {
                $rows[] = [
                    'id' => $moduleId,
                    'name' => $label,
                    'unregistered' => true,
                    'access_reason' => $this->registry->hasPackagePath($moduleId)
                        ? 'not_registered' : 'missing_package',
                ];
            }
        }

        return $rows;
    }

    /** @return array<string,mixed> */
    public function setEnabled(int $actorId, string $moduleId, bool $enabled): array
    {
        $this->requireManager($actorId);

        $moduleId = strtolower(trim($moduleId));
        if ($moduleId === '' || !$this->registry->has($moduleId)) {
            throw new InvalidArgumentException('Модуль не найден', 404);
        }

        $manifest = $this->registry->get($moduleId);
        $decision = $this->entitlements->decision($manifest);
        if (!$decision['entitled']) {
            // Просмотр каталога не разрешает менять состояние без лицензии,
            // в том числе прямым запросом к управляющему маршруту.
            throw new InvalidArgumentException('Модуль не найден', 404);
        }

        if ($manifest->required() && !$enabled) {
            throw new DomainException('Обязательный системный модуль отключить нельзя', 409);
        }

        return $this->registry->transitionLifecycle(
            $moduleId,
            $enabled ? 'enabled' : 'disabled',
            $enabled ? 'Включено администратором установки' : 'Отключено администратором установки',
        );
    }

    /** @param list<string> $grants */
    private function accessReason(string $moduleId, bool $entitled, array $lifecycle, array $grants): ?string
    {
        if (!isset(self::OPTIONAL_ACCESS_DIAGNOSTICS[$moduleId])) {
            return null;
        }
        if (!$entitled) {
            return 'license_denied';
        }
        if (($lifecycle['configured_state'] ?? null) === 'disabled') {
            return 'disabled';
        }
        if (($lifecycle['effective_state'] ?? null) !== 'enabled') {
            return 'lifecycle_unavailable';
        }
        if (!ModuleRuntimeLoader::isBooted() || !ModuleRuntimeLoader::getInstance()->capabilities()->has('workspace.' . $moduleId)) {
            return 'runtime_unavailable';
        }

        return in_array($moduleId . '.use', $grants, true) ? 'available' : 'permission_denied';
    }

    private function requireManager(int $actorId): void
    {
        $this->permissions->requirePermission($actorId, 'admin.settings.manage');
        if (!$this->permissions->hasRole($actorId, 'superadmin')) {
            throw new DomainException('Управление модулями доступно только суперадминистратору', 403);
        }
    }
}
