<?php

declare(strict_types=1);

namespace Core;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class ModuleManifest
{
    public const SCHEMA_VERSION = 1;
    public const AUTOMATION_KINDS = ['events', 'conditions', 'actions'];

    /** @var list<string> */
    public const REQUIRED_SYSTEM_MODULES = ['admin'];

    /** @param list<string> $dependencies */
    /** @param list<string> $capabilities */
    /** @param list<string> $storageNamespaces */
    /** @param list<string> $databaseTables */
    /** @param list<string> $databaseSchemas */
    /** @param list<string> $databaseMigrations */
    private function __construct(
        private readonly string $id,
        private readonly string $name,
        private readonly string $version,
        private readonly string $coreMin,
        private readonly string $coreMaxExclusive,
        private readonly array $dependencies,
        private readonly array $capabilities,
        private readonly array $automation,
        private readonly bool $bundled,
        private readonly bool $defaultEnabled,
        private readonly bool $required,
        private readonly ?string $licenseFeature,
        private readonly string $runtimeMode,
        private readonly ?string $runtimeEntrypoint,
        private readonly array $storageNamespaces,
        private readonly array $databaseTables,
        private readonly array $databaseSchemas,
        private readonly array $databaseMigrations,
        private readonly ?string $backgroundAccountGuard,
        private readonly ?string $backgroundRetentionCleanup,
        private readonly string $manifestPath,
        private readonly string $integrityHash,
    ) {
    }

    public static function fromFile(string $manifestPath, string $expectedModuleId): self
    {
        if (!is_file($manifestPath) || is_link($manifestPath)) {
            throw new RuntimeException("Module manifest is missing or not a regular file: {$manifestPath}");
        }

        $raw = file_get_contents($manifestPath);
        if ($raw === false) {
            throw new RuntimeException("Cannot read module manifest: {$manifestPath}");
        }

        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("Invalid module manifest JSON: {$manifestPath}", 0, $e);
        }

        if (!is_array($data)) {
            throw new RuntimeException("Module manifest root must be an object: {$manifestPath}");
        }

        if (($data['schema'] ?? null) !== self::SCHEMA_VERSION) {
            throw new RuntimeException("Unsupported module manifest schema: {$manifestPath}");
        }

        $id = self::requireIdentifier($data, 'id');
        if ($id !== $expectedModuleId) {
            throw new RuntimeException("Module id '{$id}' must match directory '{$expectedModuleId}'");
        }

        $name = self::requireString($data, 'name', 1, 120);
        $version = self::requireVersion($data, 'version');

        $core = $data['core'] ?? null;
        if (!is_array($core)) {
            throw new RuntimeException("Module {$id} must define core compatibility");
        }
        $coreMin = self::requireVersion($core, 'min');
        $coreMaxExclusive = self::requireVersion($core, 'max_exclusive');
        if (version_compare($coreMin, $coreMaxExclusive, '>=')) {
            throw new RuntimeException("Module {$id} has an invalid core version range");
        }

        $dependencies = self::identifierList($data['dependencies'] ?? [], "{$id}.dependencies");
        if (in_array($id, $dependencies, true)) {
            throw new RuntimeException("Module {$id} cannot depend on itself");
        }

        $capabilities = self::identifierList($data['capabilities'] ?? [], "{$id}.capabilities");
        if ($capabilities === []) {
            throw new RuntimeException("Module {$id} must declare at least one capability");
        }

        $package = $data['package'] ?? null;
        if (!is_array($package)) {
            throw new RuntimeException("Module {$id} must define package metadata");
        }
        $bundled = self::requireBool($package, 'bundled');
        $defaultEnabled = self::requireBool($package, 'default_enabled');
        $requiredByCore = in_array($id, self::REQUIRED_SYSTEM_MODULES, true);
        $required = array_key_exists('required', $package)
            ? self::requireBool($package, 'required')
            : $requiredByCore;
        if ($required !== $requiredByCore) {
            throw new RuntimeException(
                "Модуль {$id}: package.required противоречит политике обязательных модулей Core"
            );
        }

        $license = $data['license'] ?? null;
        if (!is_array($license)) {
            throw new RuntimeException("Module {$id} must define license metadata");
        }
        $licenseFeature = $license['feature'] ?? null;
        if ($licenseFeature !== null) {
            if (!is_string($licenseFeature) || preg_match('/^[a-z][a-z0-9_.-]{1,95}$/', $licenseFeature) !== 1) {
                throw new RuntimeException("Module {$id} has an invalid license feature identifier");
            }
        }

        $runtime = $data['runtime'] ?? null;
        if (!is_array($runtime)) {
            throw new RuntimeException("Module {$id} must define runtime metadata");
        }
        $runtimeMode = $runtime['mode'] ?? null;
        if (!is_string($runtimeMode) || !in_array($runtimeMode, ['legacy', 'isolated'], true)) {
            throw new RuntimeException("Module {$id} runtime mode must be legacy or isolated");
        }
        $runtimeEntrypoint = self::parseRuntimeEntrypoint($runtime, $id, $runtimeMode);
        $automation = self::parseAutomation(
            array_key_exists('automation', $data) ? $data['automation'] : [],
            $id,
        );

        $storageNamespaces = self::identifierList($data['storage_namespaces'] ?? [], "{$id}.storage_namespaces");

        $database = $data['database'] ?? [];
        if (!is_array($database)) {
            throw new RuntimeException("Module {$id} database metadata must be an object");
        }
        $databaseTables = self::identifierList($database['tables'] ?? [], "{$id}.database.tables");
        $databaseSchemas = self::sqlPathList($database['schemas'] ?? [], "{$id}.database.schemas", 'database/');
        $databaseMigrations = self::sqlPathList(
            $database['migrations'] ?? [],
            "{$id}.database.migrations",
            'database/migrations/'
        );

        $background = $data['background'] ?? [];
        if (!is_array($background) || array_is_list($background) && $background !== []) {
            throw new RuntimeException("Модуль {$id}: неверное описание фоновых операций");
        }
        $backgroundAccountGuard = $background['account_purge_guard'] ?? null;
        if ($backgroundAccountGuard !== null) {
            if (!is_string($backgroundAccountGuard)) {
                throw new RuntimeException("Модуль {$id}: неверная политика фоновой очистки");
            }
            if ($backgroundAccountGuard !== 'none') {
                if (
                    !str_starts_with($backgroundAccountGuard, 'background/')
                    || str_contains($backgroundAccountGuard, '..')
                    || str_contains($backgroundAccountGuard, '\\')
                    || preg_match('~^background/[A-Za-z0-9_./-]+\.php$~D', $backgroundAccountGuard) !== 1
                ) {
                    throw new RuntimeException("Модуль {$id}: небезопасный путь фоновой проверки");
                }
            }
        }

        $backgroundRetentionCleanup = $background['retention_cleanup'] ?? null;
        if ($backgroundRetentionCleanup !== null) {
            if (!is_string($backgroundRetentionCleanup)) {
                throw new RuntimeException("Модуль {$id}: неверная фоновая очистка");
            }
            if (
                $backgroundRetentionCleanup !== 'none'
                && (
                    !str_starts_with($backgroundRetentionCleanup, 'background/')
                    || str_contains($backgroundRetentionCleanup, '..')
                    || str_contains($backgroundRetentionCleanup, '\\')
                    || preg_match('~^background/[A-Za-z0-9_./-]+\.php$~D', $backgroundRetentionCleanup) !== 1
                )
            ) {
                throw new RuntimeException("Модуль {$id}: небезопасный путь фоновой очистки");
            }
        }

        return new self(
            $id,
            $name,
            $version,
            $coreMin,
            $coreMaxExclusive,
            $dependencies,
            $capabilities,
            $automation,
            $bundled,
            $defaultEnabled,
            $required,
            $licenseFeature,
            $runtimeMode,
            $runtimeEntrypoint,
            $storageNamespaces,
            $databaseTables,
            $databaseSchemas,
            $databaseMigrations,
            $backgroundAccountGuard,
            $backgroundRetentionCleanup,
            $manifestPath,
            hash('sha256', $raw),
        );
    }

    public function assertCompatibleWithCore(string $coreVersion): void
    {
        if (version_compare($coreVersion, $this->coreMin, '<')) {
            throw new RuntimeException("Module {$this->id} requires core >= {$this->coreMin}; current {$coreVersion}");
        }
        if (version_compare($coreVersion, $this->coreMaxExclusive, '>=')) {
            throw new RuntimeException("Module {$this->id} requires core < {$this->coreMaxExclusive}; current {$coreVersion}");
        }
    }

    public function isCompatibleWithCore(string $coreVersion): bool
    {
        return version_compare($coreVersion, $this->coreMin, '>=')
            && version_compare($coreVersion, $this->coreMaxExclusive, '<');
    }

    public function id(): string
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function version(): string
    {
        return $this->version;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return $this->dependencies;
    }

    /** @return list<string> */
    public function capabilities(): array
    {
        return $this->capabilities;
    }

    /** @return array<string,array<string,string>> kind => qualified id => required platform permission */
    public function automation(): array
    {
        return $this->automation;
    }

    public function bundled(): bool
    {
        return $this->bundled;
    }

    public function defaultEnabled(): bool
    {
        return $this->defaultEnabled;
    }

    public function required(): bool
    {
        return $this->required;
    }

    public function licenseFeature(): ?string
    {
        return $this->licenseFeature;
    }

    public function runtimeMode(): string
    {
        return $this->runtimeMode;
    }

    public function runtimeEntrypoint(): ?string
    {
        return $this->runtimeEntrypoint;
    }

    /** @return list<string> */
    public function storageNamespaces(): array
    {
        return $this->storageNamespaces;
    }

    /** @return list<string> */
    public function databaseTables(): array
    {
        return $this->databaseTables;
    }

    /** @return list<string> */
    public function databaseSchemas(): array
    {
        return $this->databaseSchemas;
    }

    /** @return list<string> */
    public function databaseMigrations(): array
    {
        return $this->databaseMigrations;
    }

    /**
     * null — политика не объявлена; none — подтверждено отсутствие
     * препятствий для обезличивания, иначе путь модульной проверки.
     */
    public function backgroundAccountGuard(): ?string
    {
        return $this->backgroundAccountGuard;
    }

    /**
     * null — политика не объявлена, none — модуль не содержит
     * данных с истекающим сроком хранения.
     */
    public function backgroundRetentionCleanup(): ?string
    {
        return $this->backgroundRetentionCleanup;
    }

    public function manifestPath(): string
    {
        return $this->manifestPath;
    }

    public function integrityHash(): string
    {
        return $this->integrityHash;
    }

    private static function parseRuntimeEntrypoint(array $runtime, string $moduleId, string $mode): ?string
    {
        $value = $runtime['entrypoint'] ?? null;
        if ($mode === 'legacy') {
            if ($value !== null) {
                throw new RuntimeException("Legacy module {$moduleId} must not declare an isolated runtime entrypoint");
            }
            return null;
        }

        if (!is_string($value)) {
            throw new RuntimeException("Isolated module {$moduleId} must declare runtime.entrypoint");
        }
        $value = trim($value);
        if (
            $value === ''
            || str_starts_with($value, '/')
            || str_contains($value, '..')
            || str_contains($value, '\\')
            || preg_match('/^[A-Za-z0-9_.\/-]+\.php$/D', $value) !== 1
        ) {
            throw new RuntimeException("Isolated module {$moduleId} has an invalid runtime.entrypoint");
        }
        return $value;
    }

    private static function requireIdentifier(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || preg_match('/^[a-z][a-z0-9_.-]{1,63}$/', $value) !== 1) {
            throw new InvalidArgumentException("Invalid identifier field: {$key}");
        }
        return $value;
    }

    private static function requireString(array $data, string $key, int $min, int $max): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException("Missing string field: {$key}");
        }
        $value = trim($value);
        $length = strlen($value);
        if ($length < $min || $length > $max) {
            throw new InvalidArgumentException("Invalid length for field: {$key}");
        }
        return $value;
    }

    private static function requireVersion(array $data, string $key): string
    {
        $value = self::requireString($data, $key, 1, 64);
        if (preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?$/', $value) !== 1) {
            throw new InvalidArgumentException("Invalid semantic version field: {$key}");
        }
        return $value;
    }

    private static function requireBool(array $data, string $key): bool
    {
        $value = $data[$key] ?? null;
        if (!is_bool($value)) {
            throw new InvalidArgumentException("Invalid boolean field: {$key}");
        }
        return $value;
    }

    /** @return array<string,array<string,string>> */
    private static function parseAutomation(mixed $value, string $moduleId): array
    {
        if (!is_array($value) || array_diff(array_keys($value), self::AUTOMATION_KINDS) !== []) {
            throw new InvalidArgumentException("Invalid automation catalog for module {$moduleId}");
        }

        $result = array_fill_keys(self::AUTOMATION_KINDS, []);
        foreach ($value as $kind => $entries) {
            if (!is_array($entries) || !array_is_list($entries) || count($entries) > 32) {
                throw new InvalidArgumentException("Invalid automation entries for {$moduleId}.{$kind}");
            }
            foreach ($entries as $entry) {
                $name = $entry['name'] ?? null;
                $permission = $entry['permission'] ?? null;
                if (!is_array($entry) || count($entry) !== 2
                    || !is_string($name) || preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $name) !== 1
                    || !is_string($permission)
                    || preg_match('/^[a-z][a-z0-9_-]{1,63}\.[a-z][a-z0-9_.-]{0,95}$/D', $permission) !== 1
                    || !str_starts_with($permission, $moduleId . '.')
                ) {
                    throw new InvalidArgumentException("Invalid automation descriptor for {$moduleId}.{$kind}");
                }
                $id = $moduleId . '.' . $name;
                if (isset($result[$kind][$id])) {
                    throw new InvalidArgumentException("Duplicate automation identifier: {$kind}.{$id}");
                }
                $result[$kind][$id] = $permission;
            }
            ksort($result[$kind], SORT_STRING);
        }
        return $result;
    }

    /** @return list<string> */
    private static function identifierList(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException("{$field} must be a list");
        }

        $result = [];
        foreach ($value as $entry) {
            if (!is_string($entry) || preg_match('/^[a-z][a-z0-9_.-]{1,95}$/', $entry) !== 1) {
                throw new InvalidArgumentException("{$field} contains an invalid identifier");
            }
            $result[] = $entry;
        }

        if (count($result) !== count(array_unique($result))) {
            throw new InvalidArgumentException("{$field} contains duplicate identifiers");
        }

        sort($result, SORT_STRING);
        return $result;
    }

    /** @return list<string> */
    private static function sqlPathList(mixed $value, string $field, string $requiredPrefix): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException("{$field} must be a list");
        }

        $result = [];
        foreach ($value as $entry) {
            if (
                !is_string($entry)
                || $entry === ''
                || str_starts_with($entry, '/')
                || str_contains($entry, '..')
                || str_contains($entry, '\\')
                || !str_starts_with($entry, $requiredPrefix)
                || preg_match('/^[A-Za-z0-9_.\/-]+\.sql$/D', $entry) !== 1
            ) {
                throw new InvalidArgumentException("{$field} contains an invalid SQL path");
            }
            $result[] = $entry;
        }

        if (count($result) !== count(array_unique($result))) {
            throw new InvalidArgumentException("{$field} contains duplicate SQL paths");
        }

        return $result;
    }
}
