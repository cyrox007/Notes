<?php

declare(strict_types=1);

namespace Core;

require_once __DIR__ . '/SecurityEventLog.php';

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class ModuleLifecycleStore
{
    private ?bool $supportsUnlicensedState = null;
    /** @var list<string> */
    public const CONFIGURED_STATES = [
        'discovered',
        'installed',
        'enabled',
        'disabled',
        'degraded',
        'quarantined',
        'uninstalled',
    ];

    /** @var list<string> */
    public const EFFECTIVE_STATES = [
        'discovered',
        'installed',
        'enabled',
        'disabled',
        'unlicensed',
        'incompatible',
        'degraded',
        'quarantined',
        'uninstalled',
    ];

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ?ModuleEntitlementResolver $entitlements = null,
    ) {
    }

    /**
     * Reconcile persisted lifecycle rows with already validated manifests.
     *
     * Manifest discovery/path/schema/dependency/capability failures are handled by
     * ModuleRegistry before this store is called. A valid but core-incompatible
     * manifest is recorded as effective_state=incompatible without losing its
     * configured state.
     *
     * @param array<string,ModuleManifest> $modules
     * @return array<string,array<string,mixed>>
     */
    public function reconcile(array $modules, string $coreVersion): array
    {
        $rows = $this->rows();

        foreach ($rows as $moduleId => $row) {
            if (!isset($modules[$moduleId]) && (string) $row['configured_state'] !== 'uninstalled') {
                throw new RuntimeException("Registered module is missing from disk: {$moduleId}");
            }
        }

        $added = false;
        foreach ($modules as $moduleId => $manifest) {
            if (!isset($rows[$moduleId])) {
                $configured = $manifest->bundled()
                    ? ($manifest->defaultEnabled() ? 'enabled' : 'disabled')
                    : 'discovered';
                $this->insert($manifest, $configured, $configured);
                $added = true;
            }
        }

        // Перечитываем состав только при фактическом добавлении модуля.
        if ($added) {
            $rows = $this->rows();
        }
        $written = false;
        $effective = [];
        $errors = [];
        $visiting = [];

        $resolve = function (string $moduleId) use (
            &$resolve,
            &$effective,
            &$errors,
            &$visiting,
            $modules,
            $rows,
            $coreVersion
        ): string {
            if (isset($effective[$moduleId])) {
                return $effective[$moduleId];
            }
            if (isset($visiting[$moduleId])) {
                throw new RuntimeException("Module lifecycle dependency cycle detected at {$moduleId}");
            }
            $visiting[$moduleId] = true;

            $manifest = $modules[$moduleId];
            $configured = (string) $rows[$moduleId]['configured_state'];
            $this->assertConfiguredState($configured);

            if (
                $manifest->required()
                && in_array($configured, ['discovered', 'installed', 'disabled', 'uninstalled'], true)
            ) {
                $this->db->execute(
                    'UPDATE module_lifecycle '
                    . 'SET configured_state = :configured_state, state_changed_at = CURRENT_TIMESTAMP '
                    . 'WHERE module_id = :module_id',
                    [':configured_state' => 'enabled', ':module_id' => $moduleId]
                );
                $configured = 'enabled';
                $rows[$moduleId]['configured_state'] = 'enabled';
                $written = true;
            }

            $entitlement = $this->entitlementDecision($manifest);
            if (!$entitlement['entitled']) {
                // Во время обновления новый код может кратко работать поверх
                // схемы 1.0.12 до применения миграции 1.0.13. Старый ENUM ещё
                // не знает unlicensed, поэтому закрыто блокируем модуль через
                // совместимое disabled. После миграции следующий reconcile
                // автоматически зафиксирует каноническое unlicensed.
                $state = $this->supportsUnlicensedEffectiveState()
                    ? 'unlicensed'
                    : 'disabled';
                $errors[$moduleId] = $entitlement['reason'];
            } elseif (!$manifest->isCompatibleWithCore($coreVersion)) {
                $state = 'incompatible';
                $errors[$moduleId] = $this->compatibilityError($manifest, $coreVersion);
            } elseif ($configured === 'enabled') {
                $blockedBy = [];
                foreach ($manifest->dependencies() as $dependency) {
                    $dependencyState = $resolve($dependency);
                    if ($dependencyState !== 'enabled') {
                        $blockedBy[] = $dependency . ':' . $dependencyState;
                    }
                }
                if ($blockedBy !== []) {
                    $state = 'degraded';
                    $errors[$moduleId] = 'Dependency unavailable: ' . implode(', ', $blockedBy);
                } else {
                    $state = 'enabled';
                    $errors[$moduleId] = null;
                }
            } else {
                $state = $configured;
                $errors[$moduleId] = in_array($configured, ['degraded', 'quarantined'], true)
                    ? ($rows[$moduleId]['last_error'] ?? null)
                    : null;
            }

            unset($visiting[$moduleId]);
            $effective[$moduleId] = $state;
            return $state;
        };

        foreach (array_keys($modules) as $moduleId) {
            $resolve($moduleId);
        }

        foreach ($modules as $moduleId => $manifest) {
            $row = $rows[$moduleId];
            $version = $manifest->version();
            $hash = $manifest->integrityHash();
            $error = $errors[$moduleId] ?? null;
            $stateChanged = (string) $row['effective_state'] !== $effective[$moduleId];

            // HTTP-запросы сверяют доступность модулей, но не должны писать
            // в таблицу, когда лицензия, манифест и состояние не изменились.
            if (
                (string) ($row['installed_version'] ?? '') === $version
                && (string) ($row['manifest_hash'] ?? '') === $hash
                && !$stateChanged
                && ($row['last_error'] ?? null) === $error
            ) {
                continue;
            }

            $written = true;
            $this->db->execute(
                'UPDATE module_lifecycle '
                . 'SET installed_version = :installed_version, manifest_hash = :manifest_hash, '
                . 'effective_state = :effective_state, last_error = :last_error, '
                . 'state_changed_at = CASE WHEN :state_changed = 1 THEN CURRENT_TIMESTAMP ELSE state_changed_at END '
                . 'WHERE module_id = :module_id',
                [
                    ':installed_version' => $version,
                    ':manifest_hash' => $hash,
                    ':effective_state' => $effective[$moduleId],
                    ':last_error' => $error,
                    ':state_changed' => $stateChanged ? 1 : 0,
                    ':module_id' => $moduleId,
                ]
            );
        }

        // Никакого долгоживущего кэша: на каждом новом HTTP-запросе первый
        // SELECT всё равно читает актуальные состояния. Но когда запись не
        // потребовалась, третий SELECT этой же операции ничего не добавляет.
        return $written ? $this->rows() : $rows;
    }

    /**
     * Persist an explicit lifecycle transition. Dependency safety is checked
     * against the current reconciled effective state before the write.
     *
     * @param array<string,ModuleManifest> $modules
     * @return array<string,mixed>
     */
    public function transition(
        string $moduleId,
        string $targetState,
        array $modules,
        string $coreVersion,
        ?string $reason = null
    ): array {
        if (!isset($modules[$moduleId])) {
            throw new InvalidArgumentException("Unknown module: {$moduleId}");
        }
        $this->assertConfiguredState($targetState);

        $rows = $this->reconcile($modules, $coreVersion);
        $current = (string) $rows[$moduleId]['configured_state'];
        $manifest = $modules[$moduleId];

        if ($manifest->required() && in_array($targetState, ['disabled', 'uninstalled'], true)) {
            throw new RuntimeException("Обязательный системный модуль нельзя отключить: {$moduleId}");
        }

        if ($targetState === 'enabled') {
            $entitlement = $this->entitlementDecision($manifest);
            if (!$entitlement['entitled']) {
                throw new RuntimeException(
                    $entitlement['reason'] ?? "Модуль не разрешён лицензией: {$moduleId}"
                );
            }
        }

        if ($current === $targetState) {
            return $rows[$moduleId];
        }

        $this->assertTransitionAllowed($current, $targetState);

        if ($targetState === 'enabled') {
            if (!$manifest->isCompatibleWithCore($coreVersion)) {
                throw new RuntimeException("Cannot enable core-incompatible module: {$moduleId}");
            }
            foreach ($manifest->dependencies() as $dependency) {
                if (($rows[$dependency]['effective_state'] ?? null) !== 'enabled') {
                    throw new RuntimeException(
                        "Cannot enable {$moduleId}; dependency {$dependency} is not enabled"
                    );
                }
            }
        }

        if (in_array($targetState, ['disabled', 'quarantined', 'uninstalled'], true)) {
            foreach ($modules as $candidateId => $candidate) {
                if ($candidateId === $moduleId) {
                    continue;
                }
                if (
                    in_array($moduleId, $candidate->dependencies(), true)
                    && ($rows[$candidateId]['effective_state'] ?? null) === 'enabled'
                ) {
                    throw new RuntimeException(
                        "Cannot {$targetState} {$moduleId}; enabled module {$candidateId} depends on it"
                    );
                }
            }
        }

        $this->db->execute(
            'UPDATE module_lifecycle '
            . 'SET configured_state = :configured_state, last_error = :last_error, state_changed_at = CURRENT_TIMESTAMP '
            . 'WHERE module_id = :module_id',
            [
                ':configured_state' => $targetState,
                ':last_error' => in_array($targetState, ['degraded', 'quarantined'], true) ? $reason : null,
                ':module_id' => $moduleId,
            ]
        );

        $rows = $this->reconcile($modules, $coreVersion);
        SecurityEventLog::emit(
            'module.lifecycle_changed',
            in_array($targetState, ['disabled', 'degraded', 'quarantined', 'uninstalled'], true) ? 'warning' : 'info',
            'module_lifecycle',
            'system',
            null,
            [
                'module_id' => $moduleId,
                'from' => $current,
                'to' => $targetState,
                'reason' => $reason,
                'effective_state' => (string) ($rows[$moduleId]['effective_state'] ?? ''),
            ]
        );
        return $rows[$moduleId];
    }

    /** @return array<string,array<string,mixed>> */
    private function rows(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT module_id,installed_version,manifest_hash,configured_state,effective_state,last_error,'
            . 'discovered_at,state_changed_at,updated_at FROM module_lifecycle ORDER BY module_id ASC'
        );

        $indexed = [];
        foreach ($rows as $row) {
            $moduleId = (string) ($row['module_id'] ?? '');
            if (preg_match('/^[a-z][a-z0-9_.-]{1,63}$/', $moduleId) !== 1) {
                throw new RuntimeException('Persisted module lifecycle contains an invalid module id');
            }
            $this->assertConfiguredState((string) ($row['configured_state'] ?? ''));
            $effective = (string) ($row['effective_state'] ?? '');
            if (!in_array($effective, self::EFFECTIVE_STATES, true)) {
                throw new RuntimeException("Invalid persisted effective state for module {$moduleId}");
            }
            if (isset($indexed[$moduleId])) {
                throw new RuntimeException("Duplicate persisted module lifecycle row: {$moduleId}");
            }
            $indexed[$moduleId] = $row;
        }
        return $indexed;
    }

    private function insert(ModuleManifest $manifest, string $configured, string $effective): void
    {
        try {
            $this->db->execute(
                'INSERT INTO module_lifecycle '
                . '(module_id,installed_version,manifest_hash,configured_state,effective_state,last_error) '
                . 'VALUES (:module_id,:installed_version,:manifest_hash,:configured_state,:effective_state,NULL)',
                [
                    ':module_id' => $manifest->id(),
                    ':installed_version' => $manifest->version(),
                    ':manifest_hash' => $manifest->integrityHash(),
                    ':configured_state' => $configured,
                    ':effective_state' => $effective,
                ]
            );
        } catch (\PDOException $error) {
            // Другой HTTP-запрос мог зарегистрировать тот же модуль после SELECT.
            // Не перезаписываем его настройки и не подавляем иные ошибки БД.
            if ((string) ($error->errorInfo[0] ?? $error->getCode()) !== '23000'
                || (int) ($error->errorInfo[1] ?? 0) !== 1062
                || $this->db->fetchValue(
                    'SELECT module_id FROM module_lifecycle WHERE module_id = :module_id',
                    [':module_id' => $manifest->id()]
                ) !== $manifest->id()) {
                throw $error;
            }
        }
    }

    private function assertConfiguredState(string $state): void
    {
        if (!in_array($state, self::CONFIGURED_STATES, true)) {
            throw new RuntimeException("Invalid configured module lifecycle state: {$state}");
        }
    }

    private function assertTransitionAllowed(string $from, string $to): void
    {
        $allowed = [
            'discovered' => ['installed', 'quarantined'],
            'installed' => ['enabled', 'disabled', 'quarantined', 'uninstalled'],
            'enabled' => ['disabled', 'degraded', 'quarantined'],
            'disabled' => ['enabled', 'quarantined', 'uninstalled'],
            'degraded' => ['enabled', 'disabled', 'quarantined'],
            'quarantined' => ['disabled'],
            'uninstalled' => ['installed'],
        ];
        if (!in_array($to, $allowed[$from] ?? [], true)) {
            throw new RuntimeException("Invalid module lifecycle transition: {$from} -> {$to}");
        }
    }

    private function supportsUnlicensedEffectiveState(): bool
    {
        if ($this->supportsUnlicensedState !== null) {
            return $this->supportsUnlicensedState;
        }

        $rows = $this->db->fetchAll(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS "
            . "WHERE TABLE_SCHEMA = DATABASE() "
            . "AND TABLE_NAME = 'module_lifecycle' "
            . "AND COLUMN_NAME = 'effective_state' LIMIT 1"
        );
        $columnType = isset($rows[0]['COLUMN_TYPE'])
            ? strtolower((string) $rows[0]['COLUMN_TYPE'])
            : '';

        return $this->supportsUnlicensedState = str_contains($columnType, "'unlicensed'");
    }

    /** @return array{entitled:bool,feature:?string,reason:?string} */
    private function entitlementDecision(ModuleManifest $manifest): array
    {
        if ($this->entitlements === null) {
            return [
                'entitled' => true,
                'feature' => $manifest->licenseFeature(),
                'reason' => null,
            ];
        }

        try {
            $decision = $this->entitlements->decision($manifest);
            if (!array_key_exists('entitled', $decision)) {
                throw new RuntimeException('Проверка лицензии модуля вернула неполный результат');
            }

            return [
                'entitled' => (bool) $decision['entitled'],
                'feature' => isset($decision['feature']) ? (string) $decision['feature'] : null,
                'reason' => isset($decision['reason']) && trim((string) $decision['reason']) !== ''
                    ? (string) $decision['reason']
                    : null,
            ];
        } catch (Throwable $e) {
            error_log('Проверка лицензионного разрешения модуля завершилась ошибкой: ' . $e->getMessage());
            return [
                'entitled' => false,
                'feature' => $manifest->licenseFeature(),
                'reason' => 'Не удалось безопасно подтвердить право лицензии на модуль',
            ];
        }
    }

    private function compatibilityError(ModuleManifest $manifest, string $coreVersion): string
    {
        try {
            $manifest->assertCompatibleWithCore($coreVersion);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
        return 'Module is incompatible with the running core';
    }
}
