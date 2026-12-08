<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/core/ModuleManifest.php';
require_once $root . '/core/DatabaseOwnership.php';

use Core\DatabaseOwnership;

function ownershipAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] {$message}\n");
        exit(1);
    }
}

/** @param list<string> $moduleIds */
function ownershipFixture(string $root, array $moduleIds): string
{
    $tmp = sys_get_temp_dir() . '/notes-db-ownership-' . bin2hex(random_bytes(6));
    if (!mkdir($tmp . '/modules', 0777, true) && !is_dir($tmp . '/modules')) {
        throw new RuntimeException('Cannot create ownership fixture');
    }
    foreach ($moduleIds as $id) {
        $target = $tmp . '/modules/' . $id;
        if (!mkdir($target, 0777, true) && !is_dir($target)) {
            throw new RuntimeException('Cannot create module fixture: ' . $id);
        }
        if (!copy($root . '/modules/' . $id . '/module.json', $target . '/module.json')) {
            throw new RuntimeException('Cannot copy module manifest: ' . $id);
        }
    }
    return $tmp;
}

function removeFixture(string $path): void
{
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($path);
}

$canonical = json_decode((string) file_get_contents($root . '/database/migrations/manifest.json'), true, 32, JSON_THROW_ON_ERROR);
ownershipAssert(is_array($canonical['migrations'] ?? null), 'canonical migration manifest is readable');

$full = DatabaseOwnership::fromPackageRoot($root);
ownershipAssert(in_array('users', $full->tables(), true), 'core owns users');
ownershipAssert(in_array('notification_runtime_state', $full->tables(), true), '1.1 owns notification runtime state');
ownershipAssert(in_array('notification_sms_quota', $full->tables(), true)
    && in_array('database/migrations/20261201_notification_sms_quota.sql', $full->migrationFiles(), true),
    '1.3 owns SMS quota and its migration');
ownershipAssert(in_array('mutation_commands', $full->tables(), true), '1.2 owns mutation_commands');
ownershipAssert(in_array('database/notifications_schema.sql', $full->schemaFiles(), true), '1.1 fresh install includes notifications');
ownershipAssert(in_array('database/migrations/20261017_mutation_commands.sql', $full->migrationFiles(), true), '1.2 includes mutation command migration');
$searchIndexSchema = 'database/migrations/20261205_workspace_search_metadata.sql';
ownershipAssert(in_array('workspace_search_metadata', $full->tables(), true)
    && in_array($searchIndexSchema, $full->schemaFiles(), true)
    && in_array($searchIndexSchema, $full->migrationFiles(), true),
    'search metadata uses one canonical definition for install and upgrade');
$searchStateSchema = 'database/migrations/20261208_workspace_search_generation_state.sql';
ownershipAssert(in_array('workspace_search_generation_state', $full->tables(), true)
    && in_array($searchStateSchema, $full->schemaFiles(), true)
    && in_array($searchStateSchema, $full->migrationFiles(), true),
    'search state uses one canonical definition for install and upgrade');
ownershipAssert(in_array('system_settings', $full->tables(), true), 'core owns system_settings');
ownershipAssert(in_array('dialogs', $full->tables(), true), 'Messenger tables are included in full package');
ownershipAssert(in_array('notes', $full->tables(), true), 'Notes tables are included in full package');
ownershipAssert(in_array('user_storage_quotas', $full->tables(), true), 'Files quota is included in full package');
ownershipAssert(in_array('database/core_identity_schema.sql', $full->schemaFiles(), true), 'core identity schema is canonical');
ownershipAssert(in_array('database/audit_schema.sql', $full->schemaFiles(), true), 'core audit schema is canonical');
ownershipAssert(in_array('database/file_storage_quota_schema.sql', $full->schemaFiles(), true), 'Files owns quota fresh schema');
ownershipAssert(
    $full->migrationNamesInCanonicalOrder($canonical['migrations']) === $canonical['migrations'],
    'full packaged composition preserves the canonical migration order'
);

$coreFixture = ownershipFixture($root, []);
try {
    $coreOnly = DatabaseOwnership::fromPackageRoot($coreFixture);
    ownershipAssert($coreOnly->tables() === [
        'users', 'system_settings', 'roles', 'permissions', 'role_permissions',
        'user_roles', 'role_module_policies', 'module_lifecycle', 'user_action_log',
    ], 'core-only package requires only platform tables');
    ownershipAssert(!in_array('mutation_commands', $coreOnly->tables(), true), 'older package without 1.2 manifest must not require mutation_commands');
    ownershipAssert(!in_array('workspace_search_metadata', $coreOnly->tables(), true)
        && !in_array($searchIndexSchema, $coreOnly->schemaFiles(), true),
        'older packages do not require a future search index');
    ownershipAssert(!in_array('workspace_search_generation_state', $coreOnly->tables(), true)
        && !in_array($searchStateSchema, $coreOnly->schemaFiles(), true),
        'older packages do not require search generation state');
    ownershipAssert(!in_array('dialogs', $coreOnly->tables(), true), 'core-only does not require Messenger tables');
    ownershipAssert(!in_array('user_storage_quotas', $coreOnly->tables(), true), 'core-only does not require Files quota');
    mkdir($coreFixture . '/core');
    file_put_contents($coreFixture . '/core/Version.php', "<?php\nclass FixtureVersion { public const VERSION_CODE = 10014; }\n");
    $legacyCanonical = array_values(array_filter($canonical['migrations'],
        static fn (string $name): bool => $name !== '20261002_user_lifecycle.sql'));
    $legacyNames = DatabaseOwnership::fromPackageRoot($coreFixture)->migrationNamesInCanonicalOrder($legacyCanonical);
    ownershipAssert(!in_array('20261002_user_lifecycle.sql', $legacyNames, true),
        'frozen 1.0.15 updater must not require a future migration in a 1.0.14 package');
    file_put_contents($coreFixture . '/core/Version.php', "<?php\nclass FixtureVersion { public const VERSION_CODE = 10015; }\n");
    $missingRejected = false;
    try {
        DatabaseOwnership::fromPackageRoot($coreFixture)->migrationNamesInCanonicalOrder($legacyCanonical);
    } catch (RuntimeException $error) {
        $missingRejected = str_contains($error->getMessage(), '20261002_user_lifecycle.sql');
    }
    ownershipAssert($missingRejected, '1.0.15 must still reject a missing required migration');
    $version15Canonical = array_values(array_filter($canonical['migrations'],
        static fn (string $name): bool => $name !== '20261010_user_status_bridge.sql'));
    ownershipAssert(!in_array('20261010_user_status_bridge.sql',
        DatabaseOwnership::fromPackageRoot($coreFixture)->migrationNamesInCanonicalOrder($version15Canonical), true),
        '1.0.15 package must not require the 1.0.16 status bridge');
    file_put_contents($coreFixture . '/core/Version.php', "<?php\nclass FixtureVersion { public const VERSION_CODE = 10016; }\n");
    $missingRejected = false;
    try {
        DatabaseOwnership::fromPackageRoot($coreFixture)->migrationNamesInCanonicalOrder($version15Canonical);
    } catch (RuntimeException $error) {
        $missingRejected = str_contains($error->getMessage(), '20261010_user_status_bridge.sql');
    }
    ownershipAssert($missingRejected, '1.0.16 requires the status bridge migration');
} finally {
    removeFixture($coreFixture);
}

$notesFixture = ownershipFixture($root, ['notes']);
try {
    $notesOnly = DatabaseOwnership::fromPackageRoot($notesFixture);
    ownershipAssert(in_array('notes', $notesOnly->tables(), true), 'Notes package owns Notes tables');
    ownershipAssert(!in_array('tasks', $notesOnly->tables(), true), 'Notes package does not require Tasks tables');
    ownershipAssert(!in_array('dialogs', $notesOnly->tables(), true), 'Notes package does not require Messenger tables');
} finally {
    removeFixture($notesFixture);
}

$profileFixture = ownershipFixture($root, ['profile']);
try {
    $profileOnly = DatabaseOwnership::fromPackageRoot($profileFixture);
    ownershipAssert(in_array('user_fields', $profileOnly->tables(), true), 'Profile owns user_fields');
    ownershipAssert(
        !in_array('20260914_profile_publication.sql', $profileOnly->migrationNamesInCanonicalOrder($canonical['migrations']), true),
        'cross-module publication migration is excluded without Notes/Tasks/Files'
    );
} finally {
    removeFixture($profileFixture);
}

echo "Database ownership contract: OK\n";
