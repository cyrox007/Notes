<?php

declare(strict_types=1);

namespace Core;

use FilesystemIterator;
use RuntimeException;

/**
 * Определяет контракт БД конкретного состава пакета.
 *
 * Таблицы и схемы платформы остаются здесь, а продуктовые сущности
 * объявляются только через module.json. Состояние enabled/disabled намеренно
 * не учитывается: установленный, но отключённый модуль сохраняет данные и
 * продолжает получать миграции.
 */
final class DatabaseOwnership
{
    private const SEARCH_METADATA_MIGRATION = '20261205_workspace_search_metadata.sql';
    private const AUTOMATION_RULES_MIGRATION = '20261213_automation_rules.sql';
    private const AUTOMATION_OPERATIONS_MIGRATION = '20261213_automation_operations.sql';
    private const AUTOMATION_EXECUTION_MIGRATION = '20261214_automation_execution_guard.sql';
    private const AUTOMATION_SCENARIO_MIGRATION = '20261214_automation_calendar_tasks.sql';
    private const AUTOMATION_REASONS_MIGRATION = '20261214_automation_operation_reasons.sql';
    private const SEARCH_STATE_MIGRATION = '20261208_workspace_search_generation_state.sql';
    private const SEARCH_NOTES_MIGRATION = '20261215_workspace_search_notes_draft.sql';
    private const SEARCH_NOTES_PUBLICATION_MIGRATION = '20261216_workspace_search_notes_publication.sql';
    private const SEARCH_TASKS_MIGRATION = '20261216_workspace_search_tasks_draft.sql';
    private const SEARCH_TASKS_PUBLICATION_MIGRATION = '20261217_workspace_search_tasks_publication.sql';
    private const SEARCH_FILES_MIGRATION = '20261217_workspace_search_files_draft.sql';

    /** @var list<string> */
    private const CORE_TABLES = [
        'users',
        'system_settings',
        'roles',
        'permissions',
        'role_permissions',
        'user_roles',
        'role_module_policies',
        'module_lifecycle',
        'user_action_log',
    ];

    /** @var list<string> */
    private const CORE_SCHEMAS = [
        'database/core_identity_schema.sql',
        'database/access_control_schema.sql',
        'database/audit_schema.sql',
        'database/core_settings_schema.sql',
        'database/module_lifecycle_schema.sql',
    ];

    /**
     * Исторические байты миграций неизменяемы. Миграция storage/settings
     * остаётся платформенной, хотя также создаёт старую таблицу квоты Files:
     * system_settings нужна ещё до проверки лицензии. В свежей схеме такого
     * смешанного владения уже нет.
     *
     * @var list<string>
     */
    private const CORE_MIGRATIONS = [
        'database/migrations/20260913_user_contract_v2.sql',
        'database/migrations/20260913_system_settings_storage_quota.sql',
        'database/migrations/20260915_rbac_foundation.sql',
        'database/migrations/20260915_role_module_policies.sql',
        'database/migrations/20260915_module_lifecycle.sql',
        'database/migrations/20260915_installation_license.sql',
        'database/migrations/20260920_user_action_log.sql',
        'database/migrations/20260921_totp_two_factor.sql',
        'database/migrations/20260930_module_entitlements.sql',
        'database/migrations/20261002_user_lifecycle.sql',
        'database/migrations/20261010_user_status_bridge.sql',
    ];

    /**
     * Платформенные миграции, появившиеся после последнего стабильного пакета.
     * Ветка разработки ещё может содержать старый Version::VERSION_CODE, поэтому
     * принадлежность определяется каноническим manifest самого исследуемого
     * пакета, а не версией запущенного updater.
     *
     * @var list<string>
     */
    private const CORE_PACKAGE_MANIFEST_MIGRATIONS = [
        '20261010_notifications_foundation.sql',
        '20261012_notifications_http_fallback.sql',
        '20261020_notifications_max_channel.sql',
        '20261020_notifications_push_subscriptions.sql',
        '20261021_notification_action_tokens.sql',
        '20261023_notification_receipt_attestations.sql',
        '20261201_notification_sms_quota.sql',
        '20261017_mutation_commands.sql',
        '20261108_auth_session_epoch.sql',
        '20261201_users_active_directory_index.sql',
        self::SEARCH_METADATA_MIGRATION,
        self::SEARCH_STATE_MIGRATION,
        self::AUTOMATION_RULES_MIGRATION,
        self::AUTOMATION_OPERATIONS_MIGRATION,
        self::AUTOMATION_EXECUTION_MIGRATION,
        self::AUTOMATION_SCENARIO_MIGRATION,
        self::AUTOMATION_REASONS_MIGRATION,
        self::SEARCH_NOTES_MIGRATION,
        self::SEARCH_NOTES_PUBLICATION_MIGRATION,
        self::SEARCH_TASKS_MIGRATION,
        self::SEARCH_TASKS_PUBLICATION_MIGRATION,
        self::SEARCH_FILES_MIGRATION,
    ];

    /**
     * @param array<string,ModuleManifest> $modules
     * @param list<string> $packageCoreMigrations
     */
    private function __construct(
        private readonly array $modules,
        private readonly ?int $packageVersionCode = null,
        private readonly array $packageCoreMigrations = []
    )
    {
    }

    public static function fromPackageRoot(string $root): self
    {
        $packageRoot = realpath(rtrim($root, '/\\'));
        if (!is_string($packageRoot) || !is_dir($packageRoot) || is_link($packageRoot)) {
            throw new RuntimeException('Корень пакета отсутствует или небезопасен для определения владения БД');
        }

        $modulesRoot = realpath($packageRoot . '/modules');
        if (!is_string($modulesRoot) || !is_dir($modulesRoot) || is_link($modulesRoot)) {
            throw new RuntimeException('Каталог modules отсутствует или небезопасен для определения владения БД');
        }

        $modules = [];
        $iterator = new FilesystemIterator($modulesRoot, FilesystemIterator::SKIP_DOTS);
        foreach ($iterator as $entry) {
            if (!$entry->isDir() || $entry->isLink()) {
                continue;
            }
            $id = $entry->getFilename();
            if (preg_match('/^[a-z][a-z0-9_.-]{1,63}$/', $id) !== 1) {
                throw new RuntimeException('Некорректный каталог модуля в контракте владения БД: ' . $id);
            }
            $manifest = ModuleManifest::fromFile($entry->getPathname() . '/module.json', $id);
            $modules[$id] = $manifest;
        }
        ksort($modules, SORT_STRING);

        // Замороженный updater может анализировать более старый исходный пакет.
        // Его собственная Version описывает runtime updater, а не этот пакет.
        $versionPath = $packageRoot . '/core/Version.php';
        $packageVersionCode = null;
        if (is_file($versionPath) && !is_link($versionPath)) {
            $versionSource = file_get_contents($versionPath);
            if (is_string($versionSource)
                && preg_match('/public const VERSION_CODE = ([0-9]+);/', $versionSource, $versionMatch) === 1) {
                $packageVersionCode = (int) $versionMatch[1];
            }
        }

        return new self(
            $modules,
            $packageVersionCode,
            self::packageCoreMigrations($packageRoot)
        );
    }

    /** @return list<string> */
    public function moduleIds(): array
    {
        return array_keys($this->modules);
    }

    /** @return list<string> */
    public function tables(): array
    {
        $coreTables = self::CORE_TABLES;
        if (in_array(
            'database/migrations/20261017_mutation_commands.sql',
            $this->packageCoreMigrations,
            true
        )) {
            $coreTables[] = 'mutation_commands';
        }

        if (in_array($this->searchMetadataSchema(), $this->packageCoreMigrations, true)) {
            $coreTables[] = 'workspace_search_metadata';
        }
        if (in_array('database/migrations/' . self::SEARCH_STATE_MIGRATION, $this->packageCoreMigrations, true)) {
            $coreTables[] = 'workspace_search_generation_state';
        }

        if (in_array('database/migrations/' . self::AUTOMATION_RULES_MIGRATION, $this->packageCoreMigrations, true)) {
            $coreTables[] = 'automation_rules';
        }
        if (in_array('database/migrations/' . self::AUTOMATION_OPERATIONS_MIGRATION, $this->packageCoreMigrations, true)) {
            $coreTables[] = 'automation_operations';
        }

        return $this->uniqueOwned(
            [...$coreTables, ...($this->hasNotifications() ? [
                'notification_events',
                'notifications',
                'notification_subscriptions',
                'notification_channel_configs',
                'notification_delivery_jobs',
                'notification_delivery_attempts',
                'notification_runtime_state',
                ... (in_array('database/migrations/20261201_notification_sms_quota.sql', $this->packageCoreMigrations, true)
                    ? ['notification_sms_quota'] : []),
                ... (in_array(
                    'database/migrations/20261020_notifications_push_subscriptions.sql',
                    $this->packageCoreMigrations,
                    true
                ) ? ['notification_push_subscriptions'] : []),
                ... (in_array('database/migrations/20261023_notification_receipt_attestations.sql', $this->packageCoreMigrations, true)
                    ? ['notification_receipt_attestations'] : []),
                ... (in_array('database/migrations/20261021_notification_action_tokens.sql', $this->packageCoreMigrations, true)
                    ? ['notification_action_tokens'] : []),
            ] : [])],
            'table',
            static fn (ModuleManifest $m): array => $m->databaseTables()
        );
    }

    /** @return list<string> */
    public function schemaFiles(): array
    {
        $searchMetadataSchema = $this->searchMetadataSchema();
        $searchStateSchema = 'database/migrations/' . self::SEARCH_STATE_MIGRATION;
        return $this->uniqueOwned([
            ...self::CORE_SCHEMAS,
            ...($this->hasNotifications() ? ['database/notifications_schema.sql'] : []),
            ...(in_array($searchMetadataSchema, $this->packageCoreMigrations, true) ? [$searchMetadataSchema] : []),
            ...(in_array($searchStateSchema, $this->packageCoreMigrations, true) ? [$searchStateSchema] : []),
            ...(in_array('database/migrations/' . self::AUTOMATION_RULES_MIGRATION, $this->packageCoreMigrations, true)
                ? ['database/migrations/' . self::AUTOMATION_RULES_MIGRATION] : []),
            ...(in_array('database/migrations/' . self::AUTOMATION_OPERATIONS_MIGRATION, $this->packageCoreMigrations, true)
                ? ['database/migrations/' . self::AUTOMATION_OPERATIONS_MIGRATION] : []),
            ...(in_array('database/migrations/' . self::AUTOMATION_EXECUTION_MIGRATION, $this->packageCoreMigrations, true)
                ? ['database/migrations/' . self::AUTOMATION_EXECUTION_MIGRATION] : []),
            ...(in_array('database/migrations/' . self::AUTOMATION_SCENARIO_MIGRATION, $this->packageCoreMigrations, true)
                ? ['database/migrations/' . self::AUTOMATION_SCENARIO_MIGRATION] : []),
            ...(in_array('database/migrations/' . self::AUTOMATION_REASONS_MIGRATION, $this->packageCoreMigrations, true)
                ? ['database/migrations/' . self::AUTOMATION_REASONS_MIGRATION] : []),
            ...(in_array('database/migrations/' . self::SEARCH_NOTES_MIGRATION, $this->packageCoreMigrations, true)
                ? ['database/migrations/' . self::SEARCH_NOTES_MIGRATION] : []),
            ...(in_array('database/migrations/' . self::SEARCH_NOTES_PUBLICATION_MIGRATION, $this->packageCoreMigrations, true)
                ? ['database/migrations/' . self::SEARCH_NOTES_PUBLICATION_MIGRATION] : []),
            ...(in_array('database/migrations/' . self::SEARCH_TASKS_MIGRATION, $this->packageCoreMigrations, true)
                ? ['database/migrations/' . self::SEARCH_TASKS_MIGRATION] : []),
            ...(in_array('database/migrations/' . self::SEARCH_TASKS_PUBLICATION_MIGRATION, $this->packageCoreMigrations, true)
                ? ['database/migrations/' . self::SEARCH_TASKS_PUBLICATION_MIGRATION] : []),
            ...(in_array('database/migrations/' . self::SEARCH_FILES_MIGRATION, $this->packageCoreMigrations, true)
                ? ['database/migrations/' . self::SEARCH_FILES_MIGRATION] : []),
        ], 'schema', static fn (ModuleManifest $m): array => $m->databaseSchemas());
    }

    private function searchMetadataSchema(): string
    {
        return 'database/migrations/' . self::SEARCH_METADATA_MIGRATION;
    }

    private function hasNotifications(): bool
    {
        return ($this->packageVersionCode ?? 0) >= 10901;
    }

    /** @return list<string> */
    public function migrationFiles(): array
    {
        $coreMigrations = array_merge(self::CORE_MIGRATIONS, $this->packageCoreMigrations);
        if ($this->packageVersionCode !== null && $this->packageVersionCode <= 10015) {
            $coreMigrations = array_values(array_filter($coreMigrations,
                static fn (string $path): bool => $path !== 'database/migrations/20261010_user_status_bridge.sql'));
        }
        if ($this->packageVersionCode !== null && $this->packageVersionCode <= 10014) {
            $coreMigrations = array_values(array_filter($coreMigrations,
                static fn (string $path): bool => $path !== 'database/migrations/20261002_user_lifecycle.sql'));
        }
        $paths = $this->uniqueOwned($coreMigrations, 'migration', static fn (ModuleManifest $m): array => $m->databaseMigrations());

        // Историческая миграция публикации профиля затрагивает сразу три
        // необязательных модуля и применима только при наличии всех владельцев.
        $crossModule = 'database/migrations/20260914_profile_publication.sql';
        if (!isset($this->modules['notes'], $this->modules['tasks'], $this->modules['files'])) {
            $paths = array_values(array_filter($paths, static fn (string $path): bool => $path !== $crossModule));
        }
        return $paths;
    }

    /** @return list<string> */
    public function migrationNamesInCanonicalOrder(array $canonical): array
    {
        $owned = [];
        foreach ($this->migrationFiles() as $path) {
            $owned[basename($path)] = true;
        }

        $selected = [];
        foreach ($canonical as $name) {
            if (isset($owned[$name])) {
                $selected[] = $name;
                unset($owned[$name]);
            }
        }
        if ($owned !== []) {
            throw new RuntimeException('Владение БД объявляет миграции вне канонического manifest: ' . implode(', ', array_keys($owned)));
        }
        return $selected;
    }

    /**
     * @param list<string> $core
     * @param callable(ModuleManifest):list<string> $reader
     * @return list<string>
     */
    private function uniqueOwned(array $core, string $kind, callable $reader): array
    {
        $result = [];
        $owners = [];
        foreach ($core as $value) {
            $result[] = $value;
            $owners[$value] = 'core';
        }
        foreach ($this->modules as $moduleId => $manifest) {
            foreach ($reader($manifest) as $value) {
                if (isset($owners[$value])) {
                    if ($kind === 'migration'
                        && $value === 'database/migrations/20260913_system_settings_storage_quota.sql'
                        && $moduleId === 'files') {
                        // Неизменяемый мост до 1.0: Core требует system_settings,
                        // а тот же исторический SQL одновременно создаёт квоту Files.
                        continue;
                    }
                    throw new RuntimeException("Database {$kind} '{$value}' has multiple owners: {$owners[$value]}, {$moduleId}");
                }
                $owners[$value] = $moduleId;
                $result[] = $value;
            }
        }
        return $result;
    }

    /** @return list<string> */
    private static function packageCoreMigrations(string $packageRoot): array
    {
        $manifestPath = $packageRoot . '/database/migrations/manifest.json';
        if (!is_file($manifestPath) || is_link($manifestPath)) {
            return [];
        }

        $bytes = file_get_contents($manifestPath);
        if (!is_string($bytes)) {
            throw new RuntimeException('Не удалось прочитать канонический manifest миграций пакета');
        }

        try {
            $manifest = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException('Некорректный канонический manifest миграций пакета', 0, $e);
        }

        $names = is_array($manifest) && is_array($manifest['migrations'] ?? null)
            ? array_values(array_filter($manifest['migrations'], 'is_string'))
            : [];
        $declared = array_fill_keys($names, true);
        $owned = [];
        foreach (self::CORE_PACKAGE_MANIFEST_MIGRATIONS as $name) {
            if (isset($declared[$name])) {
                $owned[] = 'database/migrations/' . $name;
            }
        }
        return $owned;
    }
}
